const { setTimeout: delay } = require('node:timers/promises');
const { downloadAbsenceReport } = require('./local-webuntis-download.cjs');

const fields = {
    rpt_sd: 'absenceListForm.idstartDate',
    rpt_ed: 'absenceListForm.idendDate',
    klasseOrStudentgroupId: 'absenceListForm.idklasseId',
    studentId: 'absenceListForm.idstudentId',
    absenceReasonId: 'absenceListForm.idabsenceReasonId',
    excuseStatusId: 'absenceListForm.idexcuseStatus',
    sort: 'absenceListForm.idabsenceListOrder',
    filterAbsences: 'filterAbsencesKlasse1',
    withMinorStudentsOnly: 'withMinorStudentsOnly1',
};

function validateAbsenceScope(payload) {
    const isoDate = /^\d{4}-\d{2}-\d{2}$/;
    if (typeof payload?.className !== 'string' || !payload.className.trim() || payload.className.length > 255
        || !isoDate.test(payload.from ?? '') || !isoDate.test(payload.until ?? '') || payload.from > payload.until) {
        throw new Error('Invalid absence scope.');
    }

    return { className: payload.className.trim(), from: payload.from, until: payload.until };
}

function compactDate(value) {
    const date = /^(\d{1,2})\.(\d{1,2})\.(\d{4})$/.exec(value ?? '');
    if (!date) throw new Error('Unexpected WebUntis period.');
    return date[3] + date[2].padStart(2, '0') + date[1].padStart(2, '0');
}

function trackUpdates(page, origin) {
    const pending = new Set();
    let updated = Date.now();
    const onRequest = request => {
        const url = new URL(request.url());
        if (url.origin !== origin || !['document', 'xhr', 'fetch'].includes(request.resourceType())
            || /\/(?:polling|ping)(?:\/|\.|$)/i.test(url.pathname)) return;
        if (url.pathname !== '/WebUntis/embedded.do') {
            try {
                if (new URL(request.frame().url()).pathname !== '/WebUntis/embedded.do') return;
            } catch {
                return;
            }
        }
        pending.add(request);
        updated = Date.now();
    };
    const onFinish = request => {
        if (pending.delete(request)) updated = Date.now();
    };
    page.on('request', onRequest);
    page.on('requestfinished', onFinish);
    page.on('requestfailed', onFinish);

    return {
        async settle() {
            const start = Date.now();
            while (pending.size || Date.now() - Math.max(start, updated) < 300) {
                if (Date.now() - start > 15_000) throw new Error('WebUntis form did not settle.');
                await delay(75);
            }
        },
        close() {
            page.off('request', onRequest);
            page.off('requestfinished', onFinish);
            page.off('requestfailed', onFinish);
        },
    };
}

async function openReport(page, target) {
    const attendance = page.getByRole('link', { name: 'Abwesenheiten', exact: true });
    if (!await attendance.isVisible()) await page.getByRole('link', { name: 'Klassenbuch', exact: true }).click();
    await attendance.click();
    await page.waitForURL(url => url.origin === target.origin && url.pathname === '/absences', { timeout: 15_000 });
    return page.frameLocator('iframe#embedded-webuntis');
}

async function selectAll(frame, parameter) {
    const element = frame.locator(`[id="${fields[parameter]}"]`);
    const options = await element.evaluate(select => Array.from(select.options ?? [], option => ({
        label: option.label.trim(), value: option.value, disabled: option.disabled,
    })));
    const all = options.filter(option => !option.disabled && /^(?:\[?alle(?:\b|\])|-\s*alle\s*-$|\[?-+\]?\s*$|\[?keine Auswahl\]?\s*$)/i.test(option.label));
    if (all.length === 1) {
        if (await element.inputValue() !== all[0].value) await element.selectOption(all[0].value);
        return all[0].value;
    }
    const current = await element.inputValue();
    if (all.length === 0 && ['', '-1', '0'].includes(current)) return current;
    throw new Error('Could not confirm an unrestricted absence report filter.');
}

async function selectCurrentSchoolyear(frame, reports) {
    const periodRow = frame.locator('tr').filter({ has: frame.locator(`[id="${fields.rpt_sd}"]`) });
    const periodPicker = periodRow.locator('[id^="widget_dijit_form_FilteringSelect_"]');
    const periodInput = periodPicker.locator('input[role="textbox"], input.dijitInputInner');
    if ((await periodInput.inputValue()).trim() !== 'Aktuelles Schuljahr') {
        const choice = frame.getByRole('option', { name: 'Aktuelles Schuljahr', exact: true });
        if (!await choice.isVisible()) await periodPicker.locator('.dijitArrowButton').click();
        await choice.click();
        await reports.settle();
    }
    if ((await periodInput.inputValue()).trim() !== 'Aktuelles Schuljahr') {
        throw new Error('Could not confirm the current WebUntis schoolyear.');
    }
}

async function reportRequest(page, target, scope) {
    const frame = await openReport(page, target);
    const classSelect = frame.locator(`[id="${fields.klasseOrStudentgroupId}"]`);
    const reports = trackUpdates(page, target.origin);
    try {
        const choices = await classSelect.evaluate(select => Array.from(select.options, option => ({
            label: option.label.trim(), value: option.value, disabled: option.disabled,
        })));
        const matches = choices.filter(option => !option.disabled
            && option.label.toLocaleLowerCase('de-AT') === scope.className.toLocaleLowerCase('de-AT'));
        if (matches.length !== 1) throw new Error('The WebUntis class is unavailable.');

        await classSelect.selectOption(matches[0].value);
        await reports.settle();
        await selectCurrentSchoolyear(frame, reports);
        const student = await selectAll(frame, 'studentId');
        await reports.settle();
        const reason = await selectAll(frame, 'absenceReasonId');
        await reports.settle();
        await frame.locator(`[id="${fields.excuseStatusId}"]`).selectOption({ label: '[offen]' });
        await reports.settle();
        await frame.locator(`[id="${fields.withMinorStudentsOnly}"]`).uncheck();
        await reports.settle();

        const selector = Object.values(fields).map(id => `[id="${id}"]`).join(',');
        const form = await frame.locator(selector).evaluateAll((elements, ids) => ({
            referer: elements[0]?.ownerDocument.URL,
            values: Object.fromEntries(Object.entries(ids).map(([key, id]) => {
                const element = elements.find(candidate => candidate.id === id);
                return [key, element?.type === 'checkbox' ? String(element.checked) : element?.value];
            })),
        }), fields);
        const adjustedFrom = scope.from.replaceAll('-', '');
        const adjustedUntil = scope.until.replaceAll('-', '');
        const formFrom = compactDate(form.values.rpt_sd);
        const formUntil = compactDate(form.values.rpt_ed);
        if (formFrom.slice(0, 4) !== adjustedFrom.slice(0, 4) || formUntil.slice(0, 4) !== adjustedUntil.slice(0, 4)
            || formFrom > adjustedUntil || formUntil < adjustedFrom
            || !form.referer || new URL(form.referer).origin !== target.origin
            || Object.values(form.values).some(value => typeof value !== 'string')
            || form.values.klasseOrStudentgroupId !== matches[0].value || form.values.excuseStatusId !== '0'
            || form.values.studentId !== student || form.values.absenceReasonId !== reason
            || form.values.withMinorStudentsOnly !== 'false') {
            throw new Error('Could not verify the WebUntis absence report filters.');
        }

        const referer = new URL(form.referer);
        referer.hash = '';
        const requestUrl = new URL('/WebUntis/reports.do', target.origin);
        requestUrl.search = new URLSearchParams({
            name: 'AbsenceList', format: 'csv', ...form.values,
            rpt_sd: adjustedFrom > formFrom ? adjustedFrom : formFrom,
            rpt_ed: adjustedUntil < formUntil ? adjustedUntil : formUntil,
        });
        const reasons = scope.loadReasons ? await frame.locator(`[id="${fields.absenceReasonId}"]`).evaluate((select, all) =>
            Array.from(select.options)
                .filter(option => !option.disabled && !option.parentElement.disabled && option.value !== all && /^\d+$/.test(option.value) && Number(option.value) > 0 && option.label.trim())
                .map(option => ({ id: option.value, label: option.label.trim() })), reason) : null;
        return { requestUrl, referer: referer.href, reasons };
    } finally {
        reports.close();
    }
}

async function readOpenAbsenceReport(page, target, progress, checkOnly = false) {
    progress?.('report');
    const request = await reportRequest(page, target, { ...target.absenceScope, loadReasons: target.loadReasons });
    if (checkOnly) return { reasons: request.reasons };
    progress?.('download');
    return { csv: await downloadAbsenceReport(page.context(), request), reasons: request.reasons };
}

module.exports = { compactDate, fields, readOpenAbsenceReport, selectAll, selectCurrentSchoolyear, trackUpdates, validateAbsenceScope };
