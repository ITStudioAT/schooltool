const openPeriodsPath = '/WebUntis/api/rest/view/v1/classreg/open-periods';
const openFilter = 'TOPIC_OR_ABSENCE_OPEN';
const datePattern = /^\d{4}-\d{2}-\d{2}$/;
const responseTimeout = 15_000;

function isOpenPeriodsResponse(response, origin, suffix, method) {
    const url = new URL(response.url());
    return url.origin === origin && url.pathname === openPeriodsPath + suffix
        && response.request().method() === method;
}

function requestScope(response) {
    try {
        return response.request().postDataJSON();
    } catch {
        return null;
    }
}

async function readOpenLessons(page, target) {
    const entry = page.getByRole('link', { name: 'Offene Stunden', exact: true });
    if (!await entry.isVisible()) await page.getByRole('link', { name: 'Klassenbuch', exact: true }).click();

    const [metaResponse, initialResponse] = await Promise.all([
        page.waitForResponse(response => isOpenPeriodsResponse(response, target.origin, '/meta', 'GET'),
            { timeout: responseTimeout }),
        page.waitForResponse(response => isOpenPeriodsResponse(response, target.origin, '', 'POST'),
            { timeout: responseTimeout }),
        entry.click(),
    ]);
    if (!metaResponse.ok() || new URL(page.url()).origin !== target.origin
        || new URL(page.url()).pathname !== '/open-periods') {
        throw new Error('The WebUntis open-periods page is unavailable.');
    }

    const meta = await metaResponse.json();
    const from = meta.schoolYear?.start;
    const schoolyearEnd = meta.schoolYear?.end;
    const initialScope = requestScope(initialResponse);
    const until = initialScope?.dateRange?.end;
    if (!datePattern.test(from ?? '') || !datePattern.test(schoolyearEnd ?? '')
        || !datePattern.test(until ?? '') || until < from || until > schoolyearEnd
        || initialScope?.filter !== openFilter) {
        throw new Error('The WebUntis schoolyear or open-periods filter could not be confirmed.');
    }

    let resultResponse = initialResponse;
    if (initialScope.dateRange.start !== from) {
        const picker = page.locator('.page-header-date-picker [role="dropdown-container-layer"]').filter({ visible: true });
        const choice = picker.getByText('Beginn des Schuljahres', { exact: true }).filter({ visible: true });
        await picker.click({ timeout: responseTimeout });
        [resultResponse] = await Promise.all([
            page.waitForResponse(response => {
                if (!isOpenPeriodsResponse(response, target.origin, '', 'POST')) return false;
                const scope = requestScope(response);
                return scope?.filter === openFilter && scope.dateRange?.start === from && scope.dateRange?.end === until;
            }, { timeout: responseTimeout }),
            choice.click({ timeout: responseTimeout }),
        ]);
    }
    if (!resultResponse.ok()) throw new Error('WebUntis rejected the open-periods query.');

    const { periods, total } = await resultResponse.json();
    if (!Array.isArray(periods) || !Number.isSafeInteger(total) || total < periods.length) {
        throw new Error('The WebUntis open-periods response is incomplete.');
    }
    if (periods.length === 0) return { from, headers: [], rows: [] };

    const table = page.getByRole('table').filter({
        has: page.getByRole('columnheader', { name: 'Datum', exact: true }),
    }).filter({ visible: true });
    const rowKeys = periods.map(entry => entry?.period?.id).map(String);
    if (rowKeys.some(key => !/^\d+$/.test(key)) || new Set(rowKeys).size !== rowKeys.length) {
        throw new Error('The WebUntis open-periods response has invalid lesson identifiers.');
    }
    await table.locator(`tbody tr[data-row-key="${rowKeys[0]}"]`).waitFor({ timeout: responseTimeout });

    return table.evaluate((element, { from, rowKeys }) => {
        const label = cell => String(cell.innerText || cell.textContent || '').replace(/\s+/g, ' ').trim();
        const columns = [...element.querySelectorAll('thead th')].map((cell, index) => ({ index, name: label(cell) }))
            .filter(column => column.name);
        const dataRows = [...element.querySelectorAll('tbody tr[data-row-key]')];
        const expected = new Set(rowKeys);
        if (!columns.length || dataRows.length !== expected.size
            || dataRows.some(row => !expected.delete(row.dataset.rowKey) || columns.at(-1).index >= row.cells.length)) {
            throw new Error('The rendered WebUntis open-periods list is incomplete.');
        }

        return {
            from,
            headers: columns.map(column => column.name),
            rows: dataRows.map(row => columns.map(column => label(row.cells[column.index]))),
        };
    }, { from, rowKeys });
}

module.exports = { readOpenLessons };
