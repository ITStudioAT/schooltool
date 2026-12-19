import { expect, test, type Page } from '@playwright/test'

const viewports = [
    { width: 320, height: 568 },
    { width: 360, height: 640 },
    { width: 390, height: 844 },
    { width: 768, height: 1024 },
    { width: 1280, height: 800 },
    { width: 568, height: 320 },
]

test('opens the SEPP overview and both detail paths in V4 and classic admin layouts', async ({ page }) => {
    test.setTimeout(90_000)
    await page.route('https://**', route => route.abort())
    await page.route('**/api/**', route => route.abort())
    await page.route('**/api/admin/students-timetables/usage?**', route => {
        const params = new URL(route.request().url()).searchParams
        const view = params.get('view')
        const person = { user_id: 7, name: 'Testperson SEPP', total: 2 }
        const action = { context: 'student', action: 'manual_saved', total: 2 }
        if (view === 'summary') {
            const empty = { events: 0, users: 0, entries: 0, logins: 0, manual_saves: 0 }
            const selectedEmptyRange = params.get('from') === '2026-12-01'
            return route.fulfill({ json: { data: {
                teacher: empty,
                student: selectedEmptyRange ? empty : { ...empty, events: 63, users: 34, entries: 40, manual_saves: 2 },
            } } })
        }
        if (params.has('user_id') && params.has('action')) {
            expect(params.get('user_id')).toBe('7')
            expect(params.get('action')).toBe('manual_saved')
            expect(params.get('context')).toBe('student')
            expect(params.get('from')).toBe('2026-12-19')
            expect(params.get('until')).toBe('2026-12-19')
            return route.fulfill({ json: {
                data: ['2026-12-19T10:25:00+00:00', '2026-12-19T10:12:00+00:00'],
                account_name: person.name, page: 1, last_page: 1,
            } })
        }
        const data = params.get('search') === 'Unbekannt' ? []
            : view === 'people' ? [person] : view === 'actions' ? [action] : [{ ...person, ...action }]
        return route.fulfill({ json: { data, page: 1, last_page: 1 } })
    })

    for (const variant of ['', '&classic=1']) {
        await page.setViewportSize(variant ? { width: 1280, height: 800 } : { width: 390, height: 844 })
        await page.goto(`/?scenario=admin-usage${variant}`, { waitUntil: 'domcontentloaded' })
        await expect(page.locator('html')).toHaveAttribute('data-fixture-ready', 'true', { timeout: 30000 })
        await page.getByRole('button', { name: 'Nutzungsstatistik', exact: true }).click()
        await expect(page.getByText('34', { exact: true })).toBeVisible()
        await expect(page.getByText('Testperson SEPP', { exact: false })).toHaveCount(0)
        await page.getByLabel('Von', { exact: true }).fill('2026-12-01')
        await page.getByLabel('Bis', { exact: true }).fill('2026-12-02')
        await page.getByRole('button', { name: 'Anwenden' }).click()
        await expect(page.getByText('Keine Ereignisse im gewählten Zeitraum.')).toBeVisible()
        await page.getByRole('link', { name: 'Gesamter Zeitraum' }).click()
        await expect(page.getByText('34', { exact: true })).toBeVisible()
        await page.getByLabel('Von', { exact: true }).fill('2026-12-19')
        await page.getByLabel('Bis', { exact: true }).fill('2026-12-19')
        await page.getByRole('combobox', { name: 'Ansicht', exact: true }).press('Enter')
        await page.getByRole('option', { name: 'Studierendenansicht' }).click()
        await page.getByRole('button', { name: 'Anwenden' }).click()
        await expect(page.getByRole('heading', { name: 'Lehrpersonenansicht' })).toHaveCount(0)

        await page.getByRole('link', { name: 'Details pro Person' }).click()
        await expect(page.getByRole('columnheader')).toHaveText(['Konto', 'Anzahl', 'Details'])
        await expect(page.getByRole('cell', { name: 'Testperson SEPP (#7)', exact: true })).toBeVisible()
        await page.getByRole('textbox', { name: 'Name oder Kontonummer' }).fill('Testperson')
        await page.getByRole('button', { name: 'Suchen' }).click()
        await page.getByRole('link', { name: /Aktionen für Testperson/ }).click()
        const personAction = page.getByRole('row', { name: /Eigenen manuellen Stundenplan gespeichert/ })
        await expect(page.getByRole('columnheader')).toHaveText(['Ansicht', 'Aktion', 'Anzahl', 'Zeitpunkte'])
        await expect(page.getByRole('heading', { name: 'Testperson SEPP (#7)', exact: true })).toBeVisible()
        await expect(personAction.getByRole('cell', { name: '2', exact: true })).toBeVisible()
        await personAction.getByRole('link', { name: /Zeitpunkte für Testperson/ }).click()
        await expect(page.locator('time')).toHaveCount(2)
        await expect(page.locator('time').first()).toContainText('11:25:00')
        await page.reload({ waitUntil: 'domcontentloaded' })
        await expect(page.locator('time')).toHaveCount(2)
        await page.goBack()
        await expect(personAction).toBeVisible()
        await page.getByRole('link', { name: 'Zur Personenliste' }).click()
        await expect(page.getByRole('textbox', { name: 'Name oder Kontonummer' })).toHaveValue('Testperson')
        await page.getByRole('textbox', { name: 'Name oder Kontonummer' }).fill('Unbekannt')
        await page.getByRole('button', { name: 'Suchen' }).click()
        await expect(page.getByText('Keine passenden Ereignisse vorhanden.')).toBeVisible()
        await page.getByRole('link', { name: 'Zur Übersicht' }).click()

        await page.getByRole('link', { name: 'Details pro Aktion' }).click()
        await expect(page.getByRole('columnheader')).toHaveText(['Ansicht', 'Aktion', 'Anzahl', 'Details'])
        await expect(page.getByRole('cell', { name: 'Eigenen manuellen Stundenplan gespeichert', exact: true })).toBeVisible()
        await expect(page.getByText('Konto #undefined', { exact: true })).toHaveCount(0)
        await page.getByRole('link', { name: /Konten für Eigenen manuellen Stundenplan/ }).click()
        const account = page.getByRole('row', { name: /Testperson SEPP/ })
        await expect(page.getByRole('columnheader')).toHaveText(['Konto', 'Anzahl', 'Zeitpunkte'])
        await expect(account.getByRole('cell', { name: 'Testperson SEPP (#7)', exact: true })).toBeVisible()
        await expect(account.getByRole('cell', { name: '2', exact: true })).toBeVisible()
        await account.getByRole('link', { name: /Zeitpunkte für Testperson/ }).click()
        await expect(page.locator('time')).toHaveCount(2)
        await expect(page.locator('time').first()).toHaveAttribute('datetime', '2026-12-19T10:25:00+00:00')
        await page.getByRole('link', { name: 'Zur Aktion' }).click()
        await expect(account).toBeVisible()
        await page.getByRole('link', { name: 'Zur Aktionsliste' }).click()
        await page.getByRole('link', { name: 'Zur Übersicht' }).click()
        await expect(page.getByText('34', { exact: true })).toBeVisible()
        await expect(page.getByLabel('Von', { exact: true })).toHaveValue('2026-12-19')
    }

    await page.goto('/?scenario=admin-usage&role=studentstimetables_moderator')
    await expect(page.locator('html')).toHaveAttribute('data-fixture-ready', 'true')
    await expect(page.getByText('Nutzungsstatistik')).toHaveCount(0)
    await expect(page.getByText('Testperson SEPP')).toHaveCount(0)
})

async function expectContainedLayout(page: Page): Promise<void> {
    const overflow = await page.evaluate(() => {
        const width = document.documentElement.clientWidth
        const problems = []
        if (document.documentElement.scrollWidth > width + 1) problems.push('document')

        for (const element of document.querySelectorAll('button, h1, h2, h3, h4, .v-card-title, .v-card-actions, .profile-field, .v-otp-input')) {
            const box = element.getBoundingClientRect()
            if (!box.width || !box.height || element.closest('.v-navigation-drawer:not(.v-navigation-drawer--active)')) continue
            if (element.closest('.timetable-v3-results__table-scroll')) continue
            if (element.closest('.entry-tabs .v-slide-group__content')) continue
            if (box.left < -1 || box.right > width + 1) problems.push(`${element.tagName}.${element.className}: ${Math.round(box.left)}..${Math.round(box.right)}`)
        }

        for (const element of document.querySelectorAll('h1, h2, h3, h4, .v-card-title, .v-btn__content, .drawer-user-details, .overview-v2-info-value, .timetable-v3__info-value')) {
            const box = element.getBoundingClientRect()
            if (!box.width || !box.height || element.closest('.v-navigation-drawer:not(.v-navigation-drawer--active)')) continue
            if (element.scrollWidth > element.clientWidth + 1) problems.push(`clipped ${element.tagName}.${element.className}: ${element.scrollWidth}/${element.clientWidth}`)
        }

        return problems
    })
    expect(overflow).toEqual([])
}

for (const viewport of viewports) {
    test.describe(`${viewport.width}x${viewport.height}`, () => {
        test.use({ viewport })

        test.beforeEach(async ({ page }) => {
            await page.route('**/api/**', route => route.abort())
            await page.route('**/sanctum/**', route => route.abort())
        })

        if ([390, 1280].includes(viewport.width)) {
            test('both class selection actions choose the same allowed offers without duplicate saves', async ({ page }, testInfo) => {
                test.setTimeout(60_000)
                await page.route('https://**', route => route.abort())
                let saves = 0
                let noOffers = false
                await page.route('**/api/admin/students-timetables/timetable-v3/student-information?**', route => {
                    const query = new URL(route.request().url()).searchParams
                    expect(query.get('student_code')).toBe('test-2c')
                    expect(query.get('class_selection')).toBe('1')
                    return route.fulfill({ json: { data: noOffers
                        ? { class: '2C', term: 1, modules: [], message: 'Für 2C gibt es keine zugeordneten Angebote in den aktuellen Modulen.' }
                        : { class: '2C', term: 1, message: null, modules: [
                            { module_key: 'current:E2', course_keys: ['e2-class', 'e2-class-alt', 'e2-blocked'] },
                            { module_key: 'current:D2', course_keys: ['d2-shared'] },
                        ] } } })
                })
                await page.route('**/api/admin/students-timetables/timetable-v3-state', route => {
                    const { state } = route.request().postDataJSON()
                    expect(state.moduleSelection.selectedKeys).toEqual(['current:E2', 'current:D2'])
                    expect(state.moduleSelection.selectedCourseKeys).toEqual(['e2-class', 'e2-class-alt', 'd2-shared'])
                    saves += 1
                    return route.fulfill({ json: { data: { state, availability: {
                        grid: {}, settings: { closed_days: [], closed_slots: ['2-10'] }, blocked_course_keys: ['e2-blocked'],
                    } } } })
                })
                await page.goto('/?scenario=admin-class-selection', { waitUntil: 'domcontentloaded' })
                await expect(page.locator('html')).toHaveAttribute('data-fixture-ready', 'true', { timeout: 30000 })
                const cards = page.locator('.timetable-v3__module-group-cards')
                const tile = cards.getByRole('button', { name: 'Ein-Klick Klassenunterricht', exact: true })
                for (const [index, title] of ['Abgeschlossene', 'Negative', 'Fehlende', 'Aktuelle', 'Vorziehen', 'Ein-Klick Klassenunterricht'].entries()) {
                    await expect(cards.getByRole('button').nth(index)).toContainText(title)
                }
                expect(await page.evaluate(() => document.documentElement.scrollWidth)).toBeLessThanOrEqual(viewport.width)

                const action = page.getByRole('button', { name: 'Unterricht der Klasse auswählen' })
                const message = page.getByText('2 Module für 2C im 1. Schulhalbjahr ausgewählt.')
                const advance = cards.getByRole('button', { name: /Vorziehen/ })
                await advance.click()
                await expect(action).toHaveCount(0)
                await tile.press('Enter')
                await expect(message).toBeVisible()
                await expect(advance).toHaveAttribute('aria-pressed', 'true')
                expect(saves).toBe(1)

                await cards.getByRole('button', { name: /Aktuelle/ }).click()
                const group = page.locator('#timetable-v3-module-group-panel')
                await expect(group.getByRole('button', { name: /Englisch/ })).toHaveAttribute('aria-pressed', 'true')
                await expect(group.getByRole('button', { name: /Deutsch/ })).toHaveAttribute('aria-pressed', 'true')
                await cards.screenshot({ path: testInfo.outputPath('sepp-ein-klick-klassenunterricht.png'), animations: 'disabled' })
                await action.click()
                await expect(message).toBeVisible()
                expect(saves).toBe(1)

                await page.reload({ waitUntil: 'domcontentloaded' })
                await action.click()
                await expect(message).toBeVisible()
                expect(saves).toBe(2)
                await tile.press('Space')
                await expect(message).toBeVisible()
                expect(saves).toBe(2)

                noOffers = true
                await tile.click()
                await expect(page.getByText('Für 2C gibt es keine zugeordneten Angebote in den aktuellen Modulen.')).toBeVisible()
                await expect(group.getByRole('button', { name: /Englisch/ })).toHaveAttribute('aria-pressed', 'true')
                expect(saves).toBe(2)

                await page.goto('/?scenario=admin-class-selection&classic', { waitUntil: 'domcontentloaded' })
                await expect(group.getByRole('button', { name: 'Alle auswählen', exact: true })).toBeVisible()
                await expect(action).toHaveCount(0)
                await expect(tile).toHaveCount(0)
            })
        }

        if ([390, 1280].includes(viewport.width)) {
            test('shows and opens Weeks only for Superadmin and TT-Admin', async ({ page }) => {
                test.setTimeout(60_000)
                await page.route('https://**', route => route.abort())
                let weekRequests = 0
                await page.route('**/api/admin/**', async route => {
                    if (!route.request().url().endsWith('/students-timetables/weeks')) {
                        await route.abort()
                        return
                    }
                    weekRequests++
                    await route.fulfill({ json: { data: {
                        schoolyear: '2026/27', schoolyear_id: 1, monday: '2026-09-07', first_week: 'A',
                        earliest_monday: '2026-09-07', latest_monday: '2027-06-28',
                    } } })
                })
                for (const role of ['super_admin', 'studentstimetables_admin']) {
                    await page.goto(`/?scenario=admin-week-menu&role=${role}`, { waitUntil: 'domcontentloaded' })
                    await expect(page.locator('html')).toHaveAttribute('data-fixture-ready', 'true', { timeout: 30000 })
                    await expect(page.getByRole('heading', { name: 'Erste Schulwoche' })).toBeVisible()
                    const navigation = page.getByRole('navigation', { name: 'SEPP-Bereiche' })
                    const tabs = navigation.getByRole('button')
                    await expect(tabs.nth(5)).toHaveText('Lehrer:innen')
                    await expect(tabs.nth(6)).toHaveText('Wochen')
                    await expect(tabs.nth(6)).toHaveAttribute('aria-pressed', 'true')
                    await expectContainedLayout(page)
                }
                expect(weekRequests).toBe(2)
                for (const context of ['role=admin', 'role=studentstimetables_moderator', 'role=studentstimetables_admin&classic']) {
                    await page.goto(`/?scenario=admin-week-menu&${context}`, { waitUntil: 'domcontentloaded' })
                    await expect(page).toHaveURL(/\/admin\/students-timetables\/timetable-v3\/overview$/)
                    await expect(page.getByRole('button', { name: 'Wochen', exact: true })).toHaveCount(0)
                    await expect(page.getByRole('heading', { name: 'Erste Schulwoche' })).toHaveCount(0)
                }
                expect(weekRequests).toBe(2)
            })

            test('updates free-slot offerings after a manual lesson is removed', async ({ page }) => {
                test.setTimeout(60_000)
                await page.route('https://**', route => route.abort())
                let saves = 0
                await page.route('**/api/admin/**', async route => {
                    if (route.request().method() !== 'PUT' || !route.request().url().endsWith('/timetable-v3-state')) {
                        await route.abort()
                        return
                    }
                    saves++
                    const { state } = route.request().postDataJSON()
                    const availability = await page.evaluate(() => JSON.parse(
                        sessionStorage.getItem('sepp-fixture-open-slot-availability') || '{}',
                    ))
                    await route.fulfill({ json: { data: { state, availability } } })
                })
                await page.goto('/?scenario=admin-creation&open-slots&manual', { waitUntil: 'domcontentloaded' })
                const slot = page.getByRole('button', { name: 'Mögliche Unterrichte: Montag, 11. Stunde' })
                const preview = page.getByRole('tooltip')
                await slot.hover()
                await expect(preview.getByText('E2 – Wechselgruppe')).toBeVisible()
                await expect(preview.getByText('Aktuelle', { exact: true })).toBeVisible()
                await expect(preview.getByText(/Schulhalbjahr/)).toHaveCount(0)
                await expect(preview.getByText('M2 – Konflikt am zweiten Termin')).toHaveCount(0)
                expect(saves).toBe(0)

                await page.getByRole('button', { name: 'D1 aus dem manuellen Stundenplan entfernen' }).click()
                await expect(page.getByRole('button', { name: 'Mögliche Unterrichte: Dienstag, 10. Stunde' })).toBeVisible()
                await slot.hover()
                await expect(preview.getByText('M2 – Konflikt am zweiten Termin')).toBeVisible()
                await expect(preview.getByText('E2 – Nur im Sommer')).toBeVisible()
                await expect(preview.getByText(/Schulhalbjahr/)).toHaveCount(0)
                await slot.click()
                const dialog = page.getByRole('dialog', { name: 'Unterricht eintragen' })
                await expect(dialog.getByText('E2 – Nur im Sommer')).toBeVisible()
                await expect(dialog.getByText(/Schulhalbjahr/)).toHaveCount(0)
                await dialog.getByRole('button', { name: 'Abbrechen' }).click()
                expect(saves).toBe(1)
            })
        }

        if (viewport.width === 390) {
            test.describe('touch', () => {
                test.use({ hasTouch: true })

                test('taps an empty slot to select a full teaching block', async ({ page }, testInfo) => {
                    test.setTimeout(60_000)
                    await page.route('https://**', route => route.abort())
                    const writes: string[] = []
                    await page.route('**/api/admin/**', async route => {
                        if (route.request().method() !== 'GET') {
                            writes.push(route.request().method())
                            await route.abort()
                            return
                        }
                        const availability = await page.evaluate(() => JSON.parse(
                            sessionStorage.getItem('sepp-fixture-open-slot-availability') || '{}',
                        ))
                        availability.blocked_course_keys.push('eng-next')
                        await route.fulfill({ json: { data: { state: null, availability } } })
                    })
                    await page.goto('/?scenario=admin-creation&open-slots', { waitUntil: 'domcontentloaded' })
                    await expect(page.locator('html')).toHaveAttribute('data-fixture-ready', 'true', { timeout: 30000 })
                    const slot = page.getByRole('button', { name: 'Mögliche Unterrichte: Montag, 11. Stunde' })
                    await slot.tap()
                    const dialog = page.getByRole('dialog', { name: 'Unterricht eintragen' })
                    await expect(dialog.getByRole('radio')).toHaveCount(3)
                    await expect(dialog.getByText('Englisch · Aktuelle', { exact: true })).toBeVisible()
                    await expect(dialog.getByText(/Schulhalbjahr/)).toHaveCount(0)
                    await expect(dialog.getByText(/1-wöchig/)).toHaveCount(0)
                    await expect(dialog.getByText(/^Montag, 11\.–12\. Stunde · 18:45–20:15 · 2-wöchig · B-Woche/))
                        .toBeVisible()
                    await dialog.getByRole('radio', { name: /E2 – Wechselgruppe/ }).tap()
                    await expect(dialog.getByRole('button', { name: 'Eintragen', exact: true })).toBeEnabled()
                    await dialog.screenshot({ path: testInfo.outputPath('sepp-auswahl-touch.png'), animations: 'disabled' })
                    await dialog.getByRole('button', { name: 'Abbrechen' }).tap()
                    await expect(dialog).toBeHidden()

                    await slot.tap()
                    await dialog.getByRole('radio', { name: /E2 – Wechselgruppe/ }).tap()
                    await dialog.getByRole('button', { name: 'Eintragen', exact: true }).tap()
                    await expect(dialog.getByRole('alert')).toHaveText('Dieses Angebot passt nicht mehr in den Stundenplan.')
                    await expect(dialog.getByRole('radio', { name: /E2 – Wechselgruppe/ })).toHaveCount(0)
                    expect(writes).toEqual([])
                })
            })
        }

        if ([390, 1280].includes(viewport.width)) {
            test('chooses, saves and removes every unit of an open-slot offer', async ({ page }, testInfo) => {
                test.setTimeout(60_000)
                await page.route('https://**', route => route.abort())
                const manual = viewport.width === 390
                const drafts: Array<{ source: string; selectedCourseKeys: string[] }> = []
                let rejectSave = true
                await page.route('**/api/admin/**', async route => {
                    if (!new URL(route.request().url()).pathname.endsWith('/timetable-v3-state')) {
                        await route.abort()
                        return
                    }
                    const availability = await page.evaluate(() => JSON.parse(
                        sessionStorage.getItem('sepp-fixture-open-slot-availability') || '{}',
                    ))
                    if (route.request().method() === 'GET') {
                        const state = await page.evaluate(() => JSON.parse(
                            sessionStorage.getItem('sepp-fixture-open-slot-draft') || 'null',
                        ))
                        await route.fulfill({ json: { data: { state, availability } } })
                        return
                    }
                    const { state } = route.request().postDataJSON()
                    drafts.push(state.manualTimetableDraft)
                    if (rejectSave) {
                        await route.fulfill({ status: 422, json: { errors: { availability: ['Dieser Unterricht ist gesperrt.'] } } })
                        return
                    }
                    await route.fulfill({ json: { data: { state, availability } } })
                })
                await page.goto(`/?scenario=admin-creation&open-slots&slot-entry${manual ? '&manual' : ''}`)
                const slot = page.getByRole('button', { name: 'Mögliche Unterrichte: Montag, 11. Stunde' })
                const dialog = page.getByRole('dialog', { name: 'Unterricht eintragen' })
                const save = dialog.getByRole('button', { name: 'Eintragen', exact: true })
                const offer = dialog.getByRole('radio', { name: /E2 – Wechselgruppe/ })

                await slot.focus()
                await page.keyboard.press('Enter')
                await expect(dialog).toBeVisible()
                const offers = dialog.locator('fieldset label')
                await expect(offers).toHaveCount(manual ? 3 : 1)
                await expect(offers.first()).toHaveCSS('display', 'grid')
                await expect(offers.first().locator('.timetable-v3-offer-dialog__offer-body')).toHaveCSS('display', 'grid')
                const title = await offers.first().locator('strong').boundingBox()
                const category = await offers.first().locator('.timetable-v3-offer-dialog__category').boundingBox()
                const time = await offers.first().locator('.timetable-v3-offer-dialog__meeting').first().boundingBox()
                expect(title!.y + title!.height).toBeLessThanOrEqual(category!.y)
                expect(category!.y + category!.height).toBeLessThanOrEqual(time!.y)
                await expect(save).toBeDisabled()
                await expect(dialog.getByText(/^Montag, 11\.–12\. Stunde · 18:45–20:15 · 2-wöchig · B-Woche/))
                    .toBeVisible()
                await expect(dialog.getByText(/^Montag, 13\. Stunde · 20:15–21:00 · 2-wöchig · A-Woche/))
                    .toBeVisible()
                await expect(dialog.getByText(/^Dienstag, 10\. Stunde · 15:30–16:15/)).toBeVisible()
                await expect(dialog.getByText(/Konflikt am zweiten Termin|Gesperrter Zusatztermin/)).toHaveCount(0)
                await offer.check()
                await expectContainedLayout(page)
                await dialog.screenshot({ path: testInfo.outputPath('sepp-unterricht-eintragen.png'), animations: 'disabled' })
                await dialog.getByRole('button', { name: 'Abbrechen' }).click()
                await expect(dialog).toBeHidden()
                await expect(slot).toBeFocused()
                expect(drafts).toEqual([])

                await slot.click()
                await offer.check()
                await save.dblclick()
                await expect(dialog.getByRole('alert')).toHaveText('Dieser Unterricht ist gesperrt.')
                expect(drafts).toHaveLength(1)
                await expect(offer).toBeChecked()
                rejectSave = false
                await save.click()
                await expect(dialog).toBeHidden()
                const originalKeys = manual ? ['course-0'] : ['geo']
                expect(drafts.at(-1)).toMatchObject({
                    source: manual ? 'blank' : 'automatic',
                    selectedCourseKeys: [...originalKeys, 'eng-first', 'eng-next', 'eng-other-week', 'eng-second'],
                })

                const remove = page.getByRole('button', { name: 'E2 – Wechselgruppe aus dem Entwurf entfernen' })
                await expect(remove).toHaveCount(4)
                const hourToggle = page.getByRole('button', { name: 'Alle Stunden anzeigen' })
                await expect(hourToggle).toHaveAttribute('aria-pressed', 'true')
                await hourToggle.click()
                await expect(hourToggle).toHaveAttribute('aria-pressed', 'false')
                await expect(remove).toHaveCount(4)
                await expect(page.getByRole('article', { name: /A-Gruppe/ })).toBeVisible()
                expect(drafts).toHaveLength(2)
                await hourToggle.click()
                const tableScroll = page.getByLabel('Stundenplantabelle')
                await tableScroll.evaluate(table => { table.scrollLeft = 0 })
                const mondayLesson = page.getByRole('article', { name: /Wechselgruppe.*18:45/ })
                const mondayRemove = mondayLesson.getByRole('button', { name: 'E2 – Wechselgruppe aus dem Entwurf entfernen' })
                expect(await mondayRemove.evaluate(button => {
                    const target = button.getBoundingClientRect()
                    const cell = button.closest('td')!.getBoundingClientRect()
                    return target.left >= cell.left && target.right <= cell.right
                })).toBe(true)
                await mondayRemove.click({ timeout: 8000 })
                await expect(remove).toHaveCount(0)
                const freed = page.getByRole('button', { name: 'Mögliche Unterrichte: Montag, 12. Stunde' })
                await expect(freed).toBeVisible()
                expect(drafts.at(-1)).toMatchObject({ selectedCourseKeys: originalKeys })
                const originalLesson = page.getByRole('article', { name: /A-Gruppe/ })
                await expect(originalLesson).toBeVisible()
                if (!manual) {
                    const weeklyLesson = page.getByRole('article', { name: /GW2.*Montag/ })
                    await expect(weeklyLesson).toContainText('18:45–19:30')
                    await expect(weeklyLesson).not.toContainText('1-wöchig')
                }
            })

            test('toggles the manual V4 grid while keeping booked and free periods usable', async ({ page }) => {
                test.setTimeout(60_000)
                await page.route('https://**', route => route.abort())
                const writes: string[] = []
                await page.route('**/api/admin/**', async route => {
                    if (route.request().method() !== 'GET') writes.push(route.request().method())
                    await route.abort()
                })
                const scenario = '/?scenario=admin-creation&open-slots&manual&manual-hour-toggle'
                await page.goto(scenario, { waitUntil: 'domcontentloaded' })
                await expect(page.locator('html')).toHaveAttribute('data-fixture-ready', 'true', { timeout: 30000 })
                const region = page.getByRole('region', { name: 'Stundenplan', exact: true })
                const rows = region.getByRole('rowgroup').last().getByRole('row')
                const toggle = region.getByRole('button', { name: 'Alle Stunden anzeigen' })
                const freePeriod = region.getByRole('button', { name: 'Mögliche Unterrichte: Montag, 11. Stunde' })

                await expect(toggle).toHaveAttribute('aria-pressed', 'true')
                await expect(rows.first().getByRole('rowheader')).toHaveText(/^1\./)
                await toggle.press('Space')
                await expect(toggle).toHaveAttribute('aria-pressed', 'false')
                await expect(rows.getByRole('rowheader')).toHaveText([/^10\./, /^11\./, /^12\./, /^13\./])
                await expect(region.getByRole('article', { name: /A-Gruppe/ })).toHaveCount(2)
                await freePeriod.click()
                const dialog = page.getByRole('dialog', { name: 'Unterricht eintragen' })
                await expect(dialog.getByRole('radio', { name: /Wechselgruppe/ })).toBeVisible()
                await dialog.getByRole('button', { name: 'Abbrechen' }).click()
                await toggle.click()
                await expect(rows.first().getByRole('rowheader')).toHaveText(/^1\./)
                await expectContainedLayout(page)
                expect(writes).toEqual([])

                await page.goto(`${scenario}&blank-plan`, { waitUntil: 'domcontentloaded' })
                await expect(toggle).toBeDisabled()
                await expect(toggle).toHaveAttribute('aria-pressed', 'true')
                await expect(rows.first().getByRole('rowheader')).toHaveText(/^1\./)
                await expect(freePeriod).toBeVisible()

                await page.goto(`${scenario}&classic`, { waitUntil: 'domcontentloaded' })
                await expect(rows.first().getByRole('rowheader')).toHaveText(/^1\./)
                await expect(toggle).toHaveCount(0)
            })

            test('toggles all school periods without changing or resetting the calculated V4 variant', async ({ page }) => {
                test.setTimeout(60_000)
                await page.route('https://**', route => route.abort())
                const scenario = '/?scenario=admin-creation&open-slots'
                await page.goto(scenario, { waitUntil: 'domcontentloaded' })
                await expect(page.locator('html')).toHaveAttribute('data-fixture-ready', 'true', { timeout: 30000 })
                const timetable = page.getByRole('region', { name: /Stundenplan \d von 2/ })
                const toggle = timetable.getByRole('button', { name: 'Alle Stunden anzeigen' })
                const rows = timetable.getByRole('rowgroup').last().getByRole('row')

                await expect(rows.first().getByRole('rowheader')).toHaveText(/^10\./)
                await expect(toggle).toHaveAttribute('aria-pressed', 'false')
                await toggle.press('Space')
                await expect(rows).toHaveCount(16)
                await expect(rows.first().getByRole('rowheader')).toContainText('08:00–08:45')
                await expect(rows.last().getByRole('rowheader')).toContainText('22:30–23:15')
                await expect(timetable.getByRole('heading', { name: 'Stundenplan 1 von 2' })).toBeVisible()
                await expectContainedLayout(page)

                await timetable.getByRole('button', { name: 'Nächster Stundenplan' }).click()
                await expect(timetable.getByRole('heading', { name: 'Stundenplan 2 von 2' })).toBeVisible()
                await expect(toggle).toHaveAttribute('aria-pressed', 'true')
                await expect(rows).toHaveCount(16)
                await toggle.click()
                await expect(rows.first().getByRole('rowheader')).toHaveText(/^11\./)

                await page.goto(`${scenario}&classic`, { waitUntil: 'domcontentloaded' })
                await expect(page.getByRole('table', { name: 'Stundenplan 1 von 2' })).toBeVisible()
                await expect(toggle).toHaveCount(0)
            })

            test('exports the selected V4 variant without saving it as the manual timetable', async ({ page }) => {
                test.setTimeout(60_000)
                await page.route('https://**', route => route.abort())
                await page.route('**/api/admin/students-timetables/overview/pdf', async route => {
                    await route.fulfill({ contentType: 'application/pdf', body: '%PDF-1.4\n' })
                })
                const writes: string[] = []
                page.on('request', request => {
                    const path = new URL(request.url()).pathname
                    if (path.startsWith('/api/') && !['GET', 'HEAD'].includes(request.method())) writes.push(path)
                })
                await page.goto('/?scenario=admin-creation&open-slots', { waitUntil: 'domcontentloaded' })
                await expect(page.locator('html')).toHaveAttribute('data-fixture-ready', 'true', { timeout: 30000 })
                const result = page.getByRole('region', { name: /Stundenplan \d von 2/ })
                await result.getByRole('button', { name: 'Nächster Stundenplan' }).click()
                await expect(result.getByRole('heading', { name: 'Stundenplan 2 von 2' })).toBeVisible()

                const requestPromise = page.waitForRequest('**/api/admin/students-timetables/overview/pdf')
                const downloadPromise = page.waitForEvent('download')
                await page.getByRole('button', { name: 'Variante als PDF' }).click()
                const payload = (await requestPromise).postDataJSON()
                const hours = payload.semesters[0].weeks[0].hours.map((row: { hour: number }) => row.hour)
                expect(hours).toContain(11)
                expect(hours).not.toContain(10)
                expect((await downloadPromise).suggestedFilename()).toBe('stundenplan-variante.pdf')
                expect(writes).toEqual(['/api/admin/students-timetables/overview/pdf'])
                await expect(result.getByRole('heading', { name: 'Stundenplan 2 von 2' })).toBeVisible()
            })

            test('previews only conflict-free student offerings in empty V4 slots', async ({ page }, testInfo) => {
                test.setTimeout(60_000)
                await page.route('https://**', route => route.abort())
                const requests: string[] = []
                await page.route('**/api/admin/**', async route => {
                    requests.push(route.request().method())
                    await route.abort()
                })
                const scenario = '/?scenario=admin-creation&open-slots'
                await page.goto(scenario, { waitUntil: 'domcontentloaded' })
                await expect(page.locator('html')).toHaveAttribute('data-fixture-ready', 'true', { timeout: 30000 })
                await page.evaluate(async () => { await document.fonts.ready })
                const emptySlot = page.getByRole('button', { name: 'Mögliche Unterrichte: Montag, 11. Stunde' })
                const occupiedSlot = page.getByRole('button', { name: 'Mögliche Unterrichte: Dienstag, 10. Stunde' })
                await expect(occupiedSlot).toHaveCount(0)
                await page.getByRole('table').evaluate(table => table.scrollIntoView({ block: 'start', behavior: 'instant' }))
                await emptySlot.hover()
                const preview = page.getByRole('tooltip')
                await expect(preview).toBeVisible()
                await expect(preview.getByText('GW2 – Montag')).toBeInViewport()
                await expect(preview.getByText('Fehlende', { exact: true })).toBeVisible()
                await expect(preview.getByText(/Schulhalbjahr/)).toHaveCount(0)
                await expect(preview.getByText(/1-wöchig/)).toHaveCount(0)
                await expect(preview.getByText('E2 – Wechselgruppe')).toBeVisible()
                await expect(preview.getByText(/Montag, 11\.–12\. Stunde · 18:45–20:15 · 2-wöchig · B-Woche/))
                    .toBeVisible()
                await expect(preview.getByText(/Montag, 13\. Stunde · 20:15–21:00 · 2-wöchig · A-Woche/))
                    .toBeVisible()
                await expect(preview.getByText(/Dienstag, 10\. Stunde · 15:30–16:15 · 2-wöchig · B-Woche/)).toBeVisible()
                await expect(preview.getByRole('listitem')).toHaveCount(3)
                await expectContainedLayout(page)
                await page.screenshot({ path: testInfo.outputPath('sepp-freie-stunde-vorschau.png'), animations: 'disabled' })
                const laterOffer = preview.getByText('GSK3 – Montag')
                await laterOffer.scrollIntoViewIfNeeded()
                await expect(laterOffer).toBeInViewport()

                await page.keyboard.press('Escape')
                await expect(preview).toBeHidden()
                await page.getByRole('button', { name: 'Mögliche Unterrichte: Donnerstag, 11. Stunde' }).focus()
                await expect(preview.getByText('Keine passenden Unterrichte für diese Stunde.')).toBeVisible()
                const friday = page.getByRole('button', { name: 'Mögliche Unterrichte: Freitag, 11. Stunde' })
                await page.keyboard.press('Escape')
                await friday.hover()
                await expect(preview.getByText('GW2 – Ohne abgesagten Termin')).toBeVisible()
                await expect(preview.getByText('GW2 – Verschobene Uhrzeit')).toHaveCount(0)
                await page.getByRole('button', { name: 'Nächster Stundenplan' }).click()
                await expect(page.getByText('2 von 2', { exact: true })).toBeVisible()
                await page.getByRole('table').evaluate(table => table.scrollIntoView({ block: 'start', behavior: 'instant' }))
                await emptySlot.hover()
                await expect(preview.getByText('M2 – Konflikt am zweiten Termin')).toBeVisible()
                await expect(preview.getByText('Negative', { exact: true })).toBeVisible()
                await expect(preview.getByRole('listitem')).toHaveCount(5)
                await expect(preview.getByText(/Gesperrter Zusatztermin|Nur im Sommer|Schon bestanden|Nicht mehr aktiv/)).toHaveCount(0)
                await friday.hover()
                await expect(preview.getByText('GW2 – Verschobene Uhrzeit')).toBeVisible()
                expect(requests).toEqual([])

                await page.goto(`${scenario}&classic`, { waitUntil: 'domcontentloaded' })
                await expect(page.locator('html')).toHaveAttribute('data-fixture-ready', 'true')
                await expect(page.getByRole('table', { name: 'Stundenplan 1 von 2' })).toBeVisible()
                await expect(emptySlot).toHaveCount(0)
            })
        }

        if ([390, 568, 1280].includes(viewport.width)) {
            test('keeps long free-slot overlays scrollable and inside the window at the bottom of the grid', async ({ page }, testInfo) => {
                test.setTimeout(60_000)
                await page.route('https://**', route => route.abort())
                const manual = viewport.width === 390
                const rightEdge = viewport.width === 568
                const scenario = `/?scenario=admin-creation&open-slots&long-offers${manual ? '&manual' : ''}`
                await page.goto(scenario, { waitUntil: 'domcontentloaded' })
                await expect(page.locator('html')).toHaveAttribute('data-fixture-ready', 'true', { timeout: 30000 })
                if (rightEdge) await page.getByRole('button', { name: 'Alle Stunden anzeigen' }).click()
                const slot = page.getByRole('button', {
                    name: rightEdge ? 'Mögliche Unterrichte: Samstag, 15. Stunde' : 'Mögliche Unterrichte: Montag, 11. Stunde',
                })
                await slot.evaluate(target => target.scrollIntoView({ block: 'end', inline: 'end', behavior: 'instant' }))
                const anchor = await slot.boundingBox()
                expect(anchor!.y + anchor!.height).toBeGreaterThan(viewport.height * 0.75)
                if (rightEdge) expect(anchor!.x + anchor!.width).toBeGreaterThan(viewport.width * 0.75)
                await slot.hover()

                const tooltip = page.getByRole('tooltip')
                const popup = tooltip.locator('.v-overlay__content')
                const listScroll = popup.locator('.timetable-v3-results__open-slot-content')
                await expect(popup).toHaveCSS('overflow-y', 'clip')
                await expect(listScroll).toHaveCSS('overflow-y', 'auto')
                await expect(tooltip.getByRole('listitem')).toHaveCount(rightEdge ? 8 : 11)
                await expect.poll(() => popup.evaluate(element => {
                    const box = element.getBoundingClientRect()
                    const { clientWidth, clientHeight } = document.documentElement
                    return !element.closest('.timetable-v3-results__table-scroll')
                        && box.top >= 0 && box.bottom <= clientHeight + 1
                        && box.left >= 0 && box.right <= clientWidth + 1
                })).toBe(true)
                await expect.poll(() => listScroll.evaluate(element => element.scrollHeight > element.clientHeight)).toBe(true)
                await listScroll.hover()
                await page.mouse.wheel(0, 3000)
                const lastOffer = tooltip.getByRole('listitem').last()
                await expect(lastOffer.getByText('GSK3 – Zusatzangebot 8')).toBeInViewport()
                await expect(lastOffer.getByText(/^Samstag, 15\. Stunde/)).toBeInViewport({ ratio: 1 })
                await popup.screenshot({ path: testInfo.outputPath('sepp-lange-hover-liste.png'), animations: 'disabled' })

                await page.mouse.move(1, 1)
                await expect(tooltip).toBeHidden()
                await slot.click()
                const dialog = page.getByRole('dialog', { name: 'Unterricht eintragen' })
                const content = dialog.locator('.timetable-v3-offer-dialog__content')
                const confirm = dialog.getByRole('button', { name: 'Eintragen', exact: true })
                const cancel = dialog.getByRole('button', { name: 'Abbrechen' })
                await expect(dialog.getByRole('radio')).toHaveCount(rightEdge ? 8 : 11)
                await expect(content).toHaveCSS('overflow-y', 'auto')
                await expect.poll(() => content.evaluate(element => element.scrollHeight > element.clientHeight)).toBe(true)
                await content.hover()
                await page.mouse.wheel(0, 3500)
                await expect(dialog.getByText(/^Samstag, 15\. Stunde/).last()).toBeInViewport({ ratio: 1 })
                const lastRadio = dialog.getByRole('radio', { name: /GSK3 – Zusatzangebot 8/ })
                await lastRadio.focus()
                await expect(lastRadio.locator('xpath=..')).toHaveCSS('outline-width', '2px')
                await page.keyboard.press('Space')
                await expect(lastRadio).toBeChecked()
                for (const action of [cancel, confirm]) {
                    await expect(action).toBeInViewport({ ratio: 1 })
                    expect((await action.boundingBox())!.height).toBeGreaterThanOrEqual(44)
                }
                await expect(confirm).toBeEnabled()
                await dialog.screenshot({ path: testInfo.outputPath('sepp-langer-auswahldialog.png'), animations: 'disabled' })
                await cancel.click()
                await expect(dialog).toBeHidden()
            })
        }

        if ([390, 1280].includes(viewport.width)) {
            test('Freie Zeiten saves day and individual lesson changes and restores them on reload', async ({ page }, testInfo) => {
                test.setTimeout(60_000)
                const errors: string[] = []
                page.on('pageerror', error => errors.push(error.message))
                await page.route('https://**', route => route.abort())
                await page.route('**/api/admin/students-timetables/timetable-v3-state', async route => {
                    const { state, context } = route.request().postDataJSON()
                    expect(context.workspace_id).toBe('66666666-6666-4666-8666-666666666666')
                    const settings = state.weeklyAvailability
                    await page.evaluate(value => sessionStorage.setItem('sepp-fixture-availability', JSON.stringify(value)), settings)
                    await route.fulfill({ json: { data: {
                        state,
                        availability: { settings, grid: {}, blocked_course_keys: [] },
                    } } })
                })
                await page.goto('/?scenario=admin-availability', { waitUntil: 'domcontentloaded' })
                await expect(page.locator('html')).toHaveAttribute('data-fixture-ready', 'true', { timeout: 30000 })
                const trigger = page.getByRole('button', { name: 'Freie Zeiten bearbeiten' })
                const preview = page.getByRole('list', { name: 'Wochenübersicht der buchbaren Stunden' })
                await expect(preview.getByRole('listitem')).toHaveCount(6)
                await expect(preview.getByRole('img')).toHaveCount(90)
                await expect(preview.getByRole('img', { name: 'Samstag, 1. Stunde, 09:00–09:45, Gesperrt' })).toBeVisible()
                await expect(preview.getByRole('img', { name: 'Freitag, 8. Stunde, Keine Stunde' })).toBeVisible()
                await trigger.press('Enter')
                const dialog = page.getByRole('dialog', { name: 'Freie Zeiten' })
                const rows = dialog.getByRole('table').getByRole('row')
                await expect(rows).toHaveCount(16)
                await expect(rows.first().getByRole('columnheader')).toHaveCount(7)
                await expect(dialog.getByRole('button', { name: 'Donnerstag, 8. Stunde, 15:00–15:20, 15:30–15:45' })).toBeVisible()
                await expect(rows.last().getByRole('button', { name: /^Samstag, 15\. Stunde/ })).toBeVisible()
                const firstSaturday = dialog.getByRole('button', { name: 'Samstag, 1. Stunde, 09:00–09:45' })
                const secondSaturday = dialog.getByRole('button', { name: 'Samstag, 2. Stunde, 10:00–10:45' })
                await expect(firstSaturday).toHaveAttribute('aria-pressed', 'false')
                await dialog.getByRole('button', { name: 'Samstag: ganzen Tag freigeben' }).click()
                await expect(firstSaturday).toHaveAttribute('aria-pressed', 'true')
                await expect(secondSaturday).toHaveAttribute('aria-pressed', 'true')
                await dialog.getByRole('button', { name: 'Samstag: ganzen Tag sperren' }).click()
                await secondSaturday.click()
                await expect(firstSaturday).toHaveAttribute('aria-pressed', 'false')
                await expect(secondSaturday).toHaveAttribute('aria-pressed', 'true')

                const bounds = await dialog.boundingBox()
                expect(bounds?.x).toBeGreaterThanOrEqual(0)
                expect((bounds?.x ?? 0) + (bounds?.width ?? 0)).toBeLessThanOrEqual(viewport.width)
                await dialog.screenshot({ path: testInfo.outputPath('sepp-freie-zeiten-dialog.png'), animations: 'disabled' })
                await dialog.getByRole('button', { name: 'Speichern' }).click()
                await expect(dialog).toBeHidden()
                await expect(trigger).toBeFocused()
                await page.reload({ waitUntil: 'domcontentloaded' })
                await expect(page.locator('html')).toHaveAttribute('data-fixture-ready', 'true', { timeout: 30000 })
                await expect(preview.getByRole('img', { name: 'Samstag, 2. Stunde, 10:00–10:45, Buchbar' })).toBeVisible()
                await preview.screenshot({ path: testInfo.outputPath('sepp-freie-zeiten-vorschau.png'), animations: 'disabled' })
                await trigger.click()
                await expect(firstSaturday).toHaveAttribute('aria-pressed', 'false')
                await expect(secondSaturday).toHaveAttribute('aria-pressed', 'true')
                expect(errors).toEqual([])
            })

            test('timetable replacement preview lists removed appointments before confirmation', async ({ page }, testInfo) => {
                test.setTimeout(60_000)
                const errors: string[] = []
                const comparisons: string[] = []
                const confirmations: Record<string, unknown>[] = []
                const dates = [
                    '2026-09-15', '2026-12-01', '2026-12-03', '2026-12-10', '2026-12-15', '2026-12-17',
                    '2026-12-22', '2027-01-07', '2027-01-12', '2027-01-14', '2027-01-19', '2027-01-21',
                    '2027-01-26', '2027-01-28', '2027-02-02', '2027-02-04', '2027-02-09', '2027-02-11',
                ]
                const removedAppointments = dates.map(date => ({
                    course: 'M6 - 4R - SCHM', date, entry_count: 2,
                    starts_at: new Date(`${date}T12:00:00`).getDay() === 2 ? '18:45' : '20:25',
                    ends_at: new Date(`${date}T12:00:00`).getDay() === 2 ? '20:15' : '21:55',
                }))
                page.on('pageerror', error => errors.push(error.message))
                await page.route('**/api/admin/students-timetables/**', async route => {
                    const request = route.request()
                    const url = new URL(request.url())
                    if (url.pathname.endsWith('/42/comparison')) {
                        comparisons.push(url.search)
                        await route.fulfill({ json: { data: {
                            operation: 'replace', can_confirm: true, fingerprint: 'reviewed-semester-1',
                            scope: { key: 'semester1', label: '1. Semester', from: '2026-09-01', until: '2027-02-14' },
                            new_entries: 34, updated_entries: 0, unchanged_entries: 36,
                            removed_entries: 36, removed_appointment_count: 18, removed_appointments: removedAppointments,
                        } } })
                    } else if (url.pathname.endsWith('/42/confirm')) {
                        confirmations.push(request.postDataJSON())
                        await route.fulfill({ json: { message: 'Import gestartet.' } })
                    } else if (url.pathname.endsWith('/imports') || url.pathname.endsWith('/recognitions-csv')) {
                        await route.fulfill({ json: { data: [], preview: null } })
                    } else {
                        await route.abort()
                    }
                })
                await page.goto('/?scenario=admin-import-preview')
                await expect(page.locator('html')).toHaveAttribute('data-fixture-ready', 'true')
                const confirm = page.getByTestId('confirm-timetable-preview')
                await expect(confirm).toBeDisabled()
                await expect(page.getByRole('heading', { name: '2. Übernahme wählen' })).toBeVisible()
                await page.getByRole('radio', { name: /^Plan ersetzen/ }).check()
                await expect(confirm).toBeDisabled()
                expect(comparisons).toEqual([])
                await page.getByTestId('timetable-replacement-scope').click()
                await page.getByRole('option', { name: /1\. Semester/ }).click()
                const removals = page.getByTestId('timetable-removed-appointments')
                await expect(removals).toContainText('18 Termine mit 36 TT-Einträgen würden gestrichen.')
                await expect(removals.locator('tbody tr')).toHaveCount(18)
                const firstRow = removals.locator('tbody tr').first()
                await expect(firstRow).toContainText('M6 - 4R - SCHM')
                await expect(firstRow).toContainText('15.09.2026')
                await expect(firstRow).toContainText('18:45–20:15')
                await expect(removals.locator('tbody tr').last()).toContainText('11.02.2027')
                await expect(removals.locator('tbody tr').last()).toContainText('20:25–21:55')
                await expect(confirm).toBeEnabled()
                await expect(confirm).toHaveText('Plan ersetzen – Änderungen übernehmen')
                expect(comparisons).toEqual(['?operation=replace&scope=semester1'])
                expect(confirmations).toEqual([])
                await page.evaluate(() => document.fonts.ready)
                await expectContainedLayout(page)
                const clippedCells = await removals.locator('tbody td, tbody strong, tbody span').evaluateAll(elements => {
                    const width = document.documentElement.clientWidth
                    return elements.filter(element => {
                        const box = element.getBoundingClientRect()
                        return box.width > 0 && box.height > 0
                            && (box.left < 0 || box.right > width || element.scrollWidth > element.clientWidth + 1)
                    }).map(element => element.textContent)
                })
                expect(clippedCells).toEqual([])
                if (viewport.width === 390) {
                    await expect(firstRow.getByText('2 TT-Einträge', { exact: true })).toBeVisible()
                }
                await page.screenshot({ path: testInfo.outputPath(`import-preview-${viewport.width}.png`), fullPage: true })
                await confirm.click()
                await expect(confirm).toHaveCount(0)
                expect(confirmations).toEqual([{
                    operation: 'replace', scope: 'semester1', fingerprint: 'reviewed-semester-1', mode: 'strict',
                }])
                expect(errors).toEqual([])
            })
        }

        test('teaching semester inputs fit and toggle correctly', async ({ page }) => {
            test.setTimeout(60_000)
            await page.goto('/?scenario=admin-teaching-semesters')
            await expect(page.locator('html')).toHaveAttribute('data-fixture-ready', 'true')
            const settings = page.getByRole('region', { name: 'Semester-Einstellungen' })
            await expect(settings.getByLabel('1. Semester', { exact: true })).toHaveCount(0)
            await settings.getByRole('button', { name: '2 Semester', exact: true }).click()
            await settings.getByLabel('2. Semester', { exact: true }).fill('60')
            await expect(settings.getByLabel('1. Semester', { exact: true })).toHaveValue('40')
            await expect(settings.getByLabel('1. Semester', { exact: true })).toHaveAttribute('readonly', '')
            for (const field of await settings.locator('.semester-percentage').all()) {
                const input = await field.locator('input').boundingBox()
                const suffix = await field.locator('.v-text-field__suffix').boundingBox()
                expect(suffix!.x - (input!.x + input!.width)).toBeGreaterThanOrEqual(0)
                expect(suffix!.x - (input!.x + input!.width)).toBeLessThanOrEqual(8)
            }
            await expect(settings.getByRole('button', { name: 'Speichern', exact: true })).toBeEnabled()
            await expectContainedLayout(page)
            await expect(page.getByRole('button', { name: 'Typewriter bearbeiten', exact: true })).toBeDisabled()
            await settings.getByRole('button', { name: 'Abbrechen', exact: true }).click()
            await expect(page.getByRole('button', { name: 'Typewriter bearbeiten', exact: true })).toBeEnabled()
            await page.getByTitle('Benotungsteil bearbeiten', { exact: true }).first().click()
            const gradingDialog = page.getByRole('dialog').filter({ has: page.getByLabel('Name des Benotungsteils', { exact: true }) })
            await expect(gradingDialog.getByLabel('Gewichtung', { exact: true })).toHaveValue('1')
            await expect(gradingDialog.getByRole('button', { name: 'Optional', exact: true })).toHaveAttribute('aria-pressed', 'true')
            await gradingDialog.getByRole('button', { name: 'Verpflichtend', exact: true }).click()
            await expect(gradingDialog.getByRole('button', { name: 'Verpflichtend', exact: true })).toHaveAttribute('aria-pressed', 'true')
            await expect(gradingDialog).toContainText('Fehlend bedeutet offen')
            await gradingDialog.getByRole('button', { name: 'Optional', exact: true }).click()
            await expect(gradingDialog.getByRole('button', { name: 'Optional', exact: true })).toHaveAttribute('aria-pressed', 'true')
            await gradingDialog.getByLabel('Gewichtung', { exact: true }).fill('6')
            await expect(gradingDialog.getByRole('button', { name: 'Speichern', exact: true })).toBeEnabled()
            await gradingDialog.getByRole('button', { name: 'Fester Prozentanteil', exact: true }).click()
            await expect(gradingDialog.getByLabel('Gewichtung', { exact: true })).toHaveCount(0)
            await gradingDialog.getByLabel('Fester Anteil', { exact: true }).fill('30')
            await expect(gradingDialog.getByRole('button', { name: 'Speichern', exact: true })).toBeEnabled()
            await expectContainedLayout(page)
            await gradingDialog.getByLabel('Fester Anteil', { exact: true }).fill('101')
            await expect(gradingDialog.getByRole('button', { name: 'Speichern', exact: true })).toBeDisabled()
            await gradingDialog.getByRole('button', { name: 'Gewichtung', exact: true }).click()
            await expect(gradingDialog.getByLabel('Gewichtung', { exact: true })).toHaveValue('6')
            await gradingDialog.getByLabel('Gewichtung', { exact: true }).fill('')
            await expect(gradingDialog.getByRole('button', { name: 'Speichern', exact: true })).toBeDisabled()
            await expectContainedLayout(page)
            await gradingDialog.getByRole('button', { name: 'Abbrechen', exact: true }).click()
            for (const name of ['Auftrag', 'Mitarbeit', 'Typewriter', 'Prüfung']) {
                if (name === 'Typewriter') {
                    const values = page.getByRole('button', { name: 'Typewriter bearbeiten', exact: true }).locator('.calculation-entry-value')
                    await expect(values).toHaveCount(3)
                    await expect(values.locator('.calculation-property-name')).toHaveText(['erledigt', 'nicht erledigt', 'erledigt und gefehlt'])
                    await expect(values.locator('.calculation-evaluation')).toHaveText(['+1', '-1', '0'])
                    for (const value of await values.all()) await expect(value).toHaveCSS('font-weight', '400')
                }
                await page.getByRole('button', { name: `${name} bearbeiten`, exact: true }).click()
                const dialog = page.getByRole('dialog', { name: `${name} bearbeiten` })
                await expect(dialog).toBeVisible()
                if (name === 'Typewriter') {
                    await expect(dialog.getByRole('combobox')).toHaveCount(0)
                    const choice = dialog.locator('fieldset').first()
                    await expect(dialog.getByRole('button', { name: /^[-+]?1$|^0$/ })).toHaveCount(0)
                    await choice.getByRole('spinbutton').fill('-1')
                    await expect(choice.getByRole('spinbutton')).toHaveValue('-1')
                    await choice.getByRole('button', { name: 'Nicht berücksichtigen', exact: true }).click()
                    await expect(choice.getByRole('button', { name: 'Nicht berücksichtigen', exact: true })).toHaveClass(/bg-primary/)
                    await expect(choice.getByRole('spinbutton')).toBeEnabled()
                    await choice.getByRole('spinbutton').fill('0')
                    await expect(choice.getByRole('spinbutton')).toHaveValue('0')
                    await expect(choice.getByRole('button', { name: 'Nicht berücksichtigen', exact: true })).toHaveAttribute('aria-pressed', 'false')
                    await expect(choice.getByRole('button', { name: 'Nicht berücksichtigen', exact: true })).not.toHaveClass(/bg-primary/)
                    const absentChoice = dialog.locator('fieldset').last()
                    await absentChoice.getByRole('spinbutton').fill('2')
                    await expect(absentChoice.getByRole('spinbutton')).toHaveValue('2')
                    await absentChoice.getByRole('spinbutton').fill('')
                    await expect(absentChoice.getByRole('spinbutton')).toHaveValue('')
                    await expect(dialog.getByRole('button', { name: 'Speichern', exact: true })).toBeEnabled()
                } else if (name === 'Auftrag') {
                    await dialog.getByRole('button', { name: 'Eingabe hinzufügen', exact: true }).click()
                    await dialog.getByLabel('Mögliche Eingabe', { exact: true }).fill('++++')
                    await dialog.getByRole('spinbutton').fill('4')
                    const row = dialog.locator('.calculation-score-row--free')
                    const positions = await row.locator(':scope > *').evaluateAll(elements => elements.map(element => element.getBoundingClientRect().top))
                    expect(Math.max(...positions) - Math.min(...positions)).toBeLessThan(2)
                    await expect(dialog.getByRole('button', { name: 'Speichern', exact: true })).toBeEnabled()
                    await dialog.getByRole('button', { name: 'Nicht berücksichtigen', exact: true }).click()
                    await expect(dialog.getByRole('button', { name: 'Speichern', exact: true })).toBeEnabled()
                    await row.getByRole('button', { name: 'Eingabe entfernen', exact: true }).click()
                    await expect(dialog.locator('.calculation-score-row--free')).toHaveCount(0)
                    await dialog.getByRole('button', { name: 'Standard +/−', exact: true }).click()
                    await expect(dialog.getByRole('button', { name: 'Standard +/−', exact: true })).toHaveAttribute('aria-pressed', 'true')
                    await expect(dialog.locator('.calculation-standard-preview')).toContainText('Jedes + zählt +1')
                    await dialog.getByRole('button', { name: 'Zusatzzeichen hinzufügen', exact: true }).click()
                    await dialog.getByLabel('Mögliche Eingabe', { exact: true }).fill('F')
                    await expect(dialog.getByRole('button', { name: 'Speichern', exact: true })).toBeDisabled()
                    await dialog.getByRole('button', { name: 'Nicht berücksichtigen', exact: true }).click()
                    await expect(dialog.getByRole('button', { name: 'Speichern', exact: true })).toBeEnabled()
                } else if (name === 'Prüfung') {
                    await dialog.getByRole('button', { name: 'Standard Noten', exact: true }).click()
                    await expect(dialog.getByRole('button', { name: 'Standard Noten', exact: true })).toHaveAttribute('aria-pressed', 'true')
                    await expect(dialog.locator('fieldset')).toHaveCount(0)
                    await dialog.getByRole('button', { name: 'Weitere Zeichen zuordnen', exact: true }).click()
                    await expect(dialog.locator('fieldset')).toHaveCount(1)
                    await expect(dialog.locator('legend')).toHaveText('F')
                    await expect(dialog.getByRole('spinbutton')).toHaveValue('')
                } else {
                    await expect(dialog.locator('input')).toHaveCount(0)
                }
                await page.keyboard.press('Escape')
                await expect(dialog).toBeVisible()
                await page.mouse.click(2, 2)
                await expect(dialog).toBeVisible()
                await dialog.getByRole('button', { name: 'Schließen', exact: true }).click()
                await expect(dialog).not.toBeVisible()
            }
            await page.getByRole('button', { name: 'Zuordnung', exact: true }).click()
            await expect(settings).not.toBeVisible()
            await expect(page.getByRole('button', { name: 'Typewriter bearbeiten', exact: true })).toHaveCount(0)
            await expect(page.getByRole('tablist')).not.toBeVisible()
            await page.getByRole('button', { name: 'Abbrechen', exact: true }).click()
            await expect(settings).toBeVisible()
            await settings.getByRole('button', { name: '2 Semester', exact: true }).click()
            await settings.getByLabel('2. Semester', { exact: true }).fill('')
            await expect(settings.getByRole('button', { name: 'Speichern', exact: true })).toBeDisabled()
            await settings.getByRole('button', { name: '1 Semester', exact: true }).click()
            await expect(settings.getByLabel('2. Semester', { exact: true })).toHaveCount(0)
            await expect(settings.getByRole('button', { name: 'Speichern', exact: true })).toBeEnabled()
            await expectContainedLayout(page)
        })

        for (const scenario of ['student-overview', 'student-create', 'student-results', 'student-adoption', 'student-login', 'student-profile', 'admin-selection', 'admin-modules', 'admin-creation', 'admin-adoption', 'admin-appbar', 'admin-appbar&missing=1']) {
            test(`${scenario} contains long content and controls`, async ({ page }) => {
                const errors: string[] = []
                page.on('pageerror', error => errors.push(error.message))
                await page.goto(`/?scenario=${scenario}`)
                await expect(page.locator('html')).toHaveAttribute('data-fixture-ready', 'true')
                await page.evaluate(() => document.fonts.ready)
                if (['student-overview', 'student-create', 'student-profile', 'admin-selection', 'admin-modules'].includes(scenario)) {
                    await expect(page.getByText(/MustermannmitbesonderslangemDoppelnamen/).first()).toBeVisible()
                }
                if (['student-results', 'admin-creation'].includes(scenario)) {
                    await expect(page.getByRole('heading', { name: 'Stundenplan 1 von 2' })).toBeVisible()
                }
                if (scenario.startsWith('admin-appbar')) {
                    await expect(page.getByAltText('Logo')).toBeVisible()
                    expect(await page.getByAltText('Logo').evaluate((image: HTMLImageElement) => image.naturalWidth)).toBe(600)
                }
                if (['admin-selection', 'admin-modules', 'admin-creation', 'admin-adoption'].includes(scenario)) {
                    const name = page.locator('.timetable-v3__selection-value > span').first()
                    await expect(name).toBeVisible()
                    expect((await name.boundingBox())!.width).toBeGreaterThanOrEqual(120)
                }
                await expectContainedLayout(page)
                expect(errors).toEqual([])
            })
        }

        for (const scenario of ['student-create', 'admin-modules']) {
            for (const dialog of ['module', 'info', 'study']) {
                test(`${scenario} ${dialog} dialog stays usable`, async ({ page }) => {
                    await page.goto(`/?scenario=${scenario}&dialog=${dialog}`)
                    const card = page.locator('.v-dialog .v-card')
                    await expect(card).toBeVisible()
                    if (dialog === 'module') await expect(card.getByRole('checkbox')).toHaveCount(8)
                    await expectContainedLayout(page)
                    const bounds = await card.boundingBox()
                    expect(bounds!.y).toBeGreaterThanOrEqual(-1)
                    expect(bounds!.y + bounds!.height).toBeLessThanOrEqual(viewport.height + 1)
                    const closeButton = card.getByRole('button', { name: /Bestätigen|Schließen/ }).last()
                    await expect(closeButton).toBeInViewport()
                    await closeButton.click()
                    await expect(card).toBeHidden()
                })
            }
        }

        test('student drawer contains long names and email addresses', async ({ page }) => {
            await page.goto('/?scenario=student-profile&dialog=drawer')
            await expect(page.locator('.v-navigation-drawer--active')).toBeVisible()
            await expectContainedLayout(page)
        })

        test('shared timetable scrolls within its container and navigates', async ({ page }) => {
            test.setTimeout(60_000)
            await page.route('https://**', route => route.abort())
            await page.goto('/?scenario=shared-timetable', { waitUntil: 'domcontentloaded' })
            await expect(page.locator('html')).toHaveAttribute('data-fixture-ready', 'true', { timeout: 30000 })
            await expect(page.getByRole('heading', { name: 'Stundenplan 1 von 2' })).toBeVisible()
            await expectContainedLayout(page)
            await page.getByRole('button', { name: 'Nächster Stundenplan' }).click()
            await expect(page.getByRole('heading', { name: 'Stundenplan 2 von 2' })).toBeVisible()
        })

        test('legacy saved timetable retains readable hours and local scrolling', async ({ page }) => {
            await page.goto('/?scenario=student-legacy')
            const grid = page.locator('.student-published-timetable__grid')
            await expect(grid).toBeVisible()
            await expect(page.locator('.student-published-timetable__hour span')).toHaveText('17:50 - 18:35')
            await expect(page.locator('.student-published-timetable__hour span')).toBeVisible()
            if (viewport.width <= 390) {
                const dimensions = await grid.evaluate(element => ({ width: element.clientWidth, scrollWidth: element.scrollWidth }))
                expect(dimensions.scrollWidth).toBeGreaterThan(dimensions.width)
            }
            const dimensions = await page.evaluate(() => ({ width: document.documentElement.clientWidth, scrollWidth: document.documentElement.scrollWidth }))
            expect(dimensions.scrollWidth).toBeLessThanOrEqual(dimensions.width + 1)
        })

        if (viewport.width === 320 || viewport.height === 320) {
            for (const scenario of ['admin-subjects', 'admin-tests-dialog', 'admin-import-dialog']) {
                test(`${scenario} keeps peripheral controls reachable`, async ({ page }) => {
                    await page.goto(`/?scenario=${scenario}`)
                    await expect(page.locator('html')).toHaveAttribute('data-fixture-ready', 'true')
                    await expectContainedLayout(page)
                    if (scenario.endsWith('-dialog')) {
                        const card = page.locator('.v-dialog .v-card')
                        await expect(card).toBeVisible()
                        const closeButton = card.getByRole('button', { name: /Schließen|Abbrechen/ }).last()
                        await expect(closeButton).toBeInViewport()
                        await closeButton.click()
                        await expect(card).toBeHidden()
                    } else {
                        await expect(page.getByRole('button', { name: 'Kompaktstudium', exact: true })).toBeVisible()
                        await page.getByRole('button', { name: 'Kompaktstudium', exact: true }).click()
                        await expectContainedLayout(page)
                    }
                })
            }
        }
    })
}
