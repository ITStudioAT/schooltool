import { expect, test, type Page } from '@playwright/test'

const viewports = [
    { width: 320, height: 568 },
    { width: 360, height: 640 },
    { width: 390, height: 844 },
    { width: 768, height: 1024 },
    { width: 1280, height: 800 },
    { width: 568, height: 320 },
]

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
            test('Freie Zeiten saves day and individual lesson changes and restores them on reload', async ({ page }) => {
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
                await page.getByRole('button', { name: 'Freie Zeiten', exact: true }).click()
                const dialog = page.getByRole('dialog', { name: 'Freie Zeiten' })
                const firstSaturday = dialog.getByRole('button', { name: 'Samstag, 1. Stunde, 09:00–09:45' })
                const secondSaturday = dialog.getByRole('button', { name: 'Samstag, 2. Stunde, 10:00–10:45' })
                await expect(firstSaturday).toHaveText(/Gesperrt/)
                await dialog.getByRole('button', { name: 'Samstag: ganzen Tag freigeben' }).click()
                await expect(firstSaturday).toHaveText(/Buchbar/)
                await expect(secondSaturday).toHaveText(/Buchbar/)
                await dialog.getByRole('button', { name: 'Samstag: ganzen Tag sperren' }).click()
                await secondSaturday.click()
                await expect(firstSaturday).toHaveAttribute('aria-pressed', 'false')
                await expect(secondSaturday).toHaveAttribute('aria-pressed', 'true')

                const bounds = await dialog.boundingBox()
                expect(bounds?.x).toBeGreaterThanOrEqual(0)
                expect((bounds?.x ?? 0) + (bounds?.width ?? 0)).toBeLessThanOrEqual(viewport.width)
                await dialog.getByRole('button', { name: 'Speichern' }).click()
                await expect(dialog).toBeHidden()
                await page.reload({ waitUntil: 'domcontentloaded' })
                await page.getByRole('button', { name: 'Freie Zeiten', exact: true }).click()
                await expect(firstSaturday).toHaveText(/Gesperrt/)
                await expect(secondSaturday).toHaveText(/Buchbar/)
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
            await page.goto('/?scenario=shared-timetable')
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
