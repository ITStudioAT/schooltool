const { compactDate, fields, selectAll, selectCurrentSchoolyear, trackUpdates } = require('./webuntis-absence-report.cjs');
const { setTimeout: delay } = require('node:timers/promises');

const dialogPath = '/WebUntis/excusedlg.do';
const listPath = '/WebUntis/absencelist.do';
const publicOrigin = 'https://content.webuntis.com';
const guardToken = /^\d{1,20}$/;
const cacheKey = 'request.preventCache';
const statuses = { excused: 'entschuldigt', unexcused: 'nicht entschuldigt' };
const formFields = ['excuse.excuseDate', 'excuse.status', 'absenceReason', 'excuse.number', 'excuse.text', 'absenceText', '_csrf'];
const filterFields = [cacheKey, 'klasseOrStudentgroupId', 'studentId', 'searchString', 'selectedDateRange',
    '_filterAbsencesKlasse', '_withMinorStudentsOnly', 'absenceReasonId', 'excuseStatusId', 'absenceListOrder', 'guardianNotified', '_csrf'];

const normalize = value => String(value ?? '').normalize('NFC').replace(/[,\s]+/g, ' ').trim().toLocaleLowerCase('de-AT');
const sameKeys = (params, fields) => [...params.keys()].sort().join(',') === [...fields].sort().join(',');
const statusIs = (value, wanted) => normalize(value).replace(/^\[|\]$/g, '') === wanted;
const rowStatusIs = (value, wanted) => {
    const label = normalize(value).split('/')[0].trim();
    return statusIs(label, wanted)
        || (wanted === 'entschuldigt' && label === 'entsch.')
        || (wanted === 'nicht entschuldigt' && ['nicht entsch.', 'unentsch.', 'unentschuldigt'].includes(label));
};

function parentNotification(text) {
    const value = normalize(text);
    if (['nein', 'nicht benachrichtigt'].includes(value)) return { notified: false, at: null };
    const date = /^(?:(?:ja|benachrichtigt)(?: am)?\s+)?(\d{1,2})\.(\d{1,2})\.(\d{4})(?:\s+(?:um\s+)?((?:[01]\d|2[0-3]):[0-5]\d))?$/.exec(value);
    if (!date) return ['ja', 'benachrichtigt'].includes(value) ? { notified: true, at: null } : null;
    const [, day, month, year, time] = date;
    const dateKey = `${year}-${month.padStart(2, '0')}-${day.padStart(2, '0')}`;
    return { notified: true, at: time ? `${dateKey}T${time}` : dateKey };
}

function isDecisionWrite(method, url, body, origin, dialog, submitted) {
    return method === 'POST' && url.origin === origin && url.pathname === dialogPath
        && sameKeys(url.searchParams, [cacheKey]) && guardToken.test(url.searchParams.get(cacheKey) ?? '')
        && sameKeys(body, ['absenceId', 'selId', cacheKey, 'change', ...formFields])
        && body.get('absenceId') === dialog.id && body.get('selId') === dialog.selection
        && guardToken.test(body.get(cacheKey) ?? '') && body.get('change') === 'change'
        && formFields.every(field => body.get(field) === submitted[field]);
}

async function privateResponse(route, options = {}) {
    const response = await route.fetch({ timeout: 15_000, maxRedirects: 0, ...options });
    try {
        return response.status() >= 300 && response.status() < 400
            ? await route.abort()
            : await route.fulfill({ response });
    } finally {
        await response.dispose();
    }
}

function decisionRoutes(origin, state) {
    return async route => {
        const request = route.request();
        const method = request.method();
        const url = new URL(request.url());
        const dialog = state.dialog;
        try {
            if (url.origin === publicOrigin && method === 'GET' && !url.search
                && ['script', 'stylesheet', 'font', 'image'].includes(request.resourceType())
                && /^\/WebUntis\/static\//.test(url.pathname)) {
                return await privateResponse(route, { headers: { accept: '*/*', referer: origin + '/', cookie: '', authorization: '' } });
            }
            if (url.origin !== origin) return await route.abort();
            if (url.pathname === dialogPath && dialog) {
                if (method === 'GET' && sameKeys(url.searchParams, ['absenceId', 'selId', cacheKey])
                    && url.searchParams.get('absenceId') === dialog.id && guardToken.test(url.searchParams.get(cacheKey) ?? '')
                    && guardToken.test(url.searchParams.get('selId') ?? '')) {
                    const selection = url.searchParams.get('selId');
                    if (dialog.selection !== null && dialog.selection !== selection) return await route.abort();
                    dialog.selection = selection;
                    return await privateResponse(route);
                }
                if (dialog.submitted && !dialog.attempted
                    && isDecisionWrite(method, url, new URLSearchParams(request.postData() ?? ''), origin, dialog, dialog.submitted)) {
                    dialog.attempted = true;
                    return await privateResponse(route);
                }
            }
            if (method === 'POST' && !dialog?.submitted && url.pathname === listPath
                && sameKeys(url.searchParams, [cacheKey]) && guardToken.test(url.searchParams.get(cacheKey) ?? '')
                && sameKeys(new URLSearchParams(request.postData() ?? ''), filterFields)
                && new URL(request.frame().url()).pathname === '/WebUntis/embedded.do') {
                return await privateResponse(route);
            }
            if (method === 'GET' && !/(?:delete|remove|update|save|change|write|logout|excuse)/i.test(url.pathname)) {
                return await privateResponse(route);
            }
            return await route.abort();
        } catch {
            await route.abort().catch(() => {});
        }
    };
}

async function selectOption(select, predicate) {
    const options = await select.locator('option').evaluateAll(elements => elements.map(option => ({
        label: option.label, value: option.value, disabled: option.disabled,
    })));
    const matches = options.filter(option => !option.disabled && predicate(option.label, option.value));
    if (matches.length !== 1) throw new Error('WebUntis filter value is ambiguous.');
    await select.selectOption(matches[0].value);
    return matches[0].value;
}

async function locateInterval(page, target, entry, filteredStatus, reasonId = null) {
    await page.goto(new URL('/absences', target.origin).href, { waitUntil: 'domcontentloaded', timeout: 15_000 });
    const frame = page.frameLocator('iframe#embedded-webuntis');
    const filter = name => frame.locator(`[id="${fields[name]}"]`);
    const reports = trackUpdates(page, target.origin);
    const names = [entry.firstName + ' ' + entry.lastName, entry.lastName + ' ' + entry.firstName].map(normalize);
    try {
        await filter('klasseOrStudentgroupId').waitFor({ timeout: 12_000 });
        const classId = await selectOption(filter('klasseOrStudentgroupId'), label => normalize(label) === normalize(entry.className));
        await reports.settle();
        const studentId = await selectOption(filter('studentId'), label => names.includes(normalize(label)));
        await reports.settle();
        await selectCurrentSchoolyear(frame, reports);
        const selectedReason = reasonId === null
            ? await selectAll(frame, 'absenceReasonId')
            : await selectOption(filter('absenceReasonId'), (_, value) => value === reasonId);
        await reports.settle();
        const statusId = await selectOption(filter('excuseStatusId'), label => statusIs(label, filteredStatus));
        await reports.settle();
        const from = compactDate(await filter('rpt_sd').inputValue());
        const until = compactDate(await filter('rpt_ed').inputValue());
        if (!guardToken.test(studentId) || !await filter('klasseOrStudentgroupId').evaluate((select, value) => select.value === value, classId)
            || await filter('studentId').inputValue() !== studentId || await filter('excuseStatusId').inputValue() !== statusId
            || await filter('absenceReasonId').inputValue() !== selectedReason
            || from.slice(0, 4) !== target.absenceScope.from.slice(0, 4) || until.slice(0, 4) !== target.absenceScope.until.slice(0, 4)
            || from > entry.date.replaceAll('-', '') || until < entry.endDate.replaceAll('-', '')) {
            throw new Error('The active WebUntis filters could not be verified.');
        }

        const table = frame.locator('[id="absenceListForm.absences"]');
        const rows = table.locator('tr:has(> td)');
        const observed = await rows.evaluateAll(elements => elements.map((row, index) => {
            const cells = [...row.querySelectorAll(':scope > td')];
            const boxes = [...row.querySelectorAll('input[type="checkbox"][value]')];
            if (cells.length !== 15 || boxes.length !== 1) return null;
            return { index, id: boxes[0].value, name: cells[4].innerText, className: cells[5].innerText,
                date: cells[7].innerText, start: cells[8].innerText, endDate: cells[9].innerText,
                end: cells[10].innerText, status: cells[12].querySelector('[title]')?.title || cells[12].innerText,
                reason: cells[11].innerText, note: cells[13].innerText, notification: cells[14].innerText };
        }));
        const matches = observed.filter(row => row && guardToken.test(row.id) && names.includes(normalize(row.name))
            && normalize(row.className) === normalize(entry.className)
            && compactDate(row.date.trim()) === entry.date.replaceAll('-', '')
            && compactDate(row.endDate.trim()) === entry.endDate.replaceAll('-', '')
            && row.start.trim() === entry.start && row.end.trim() === entry.end
            && rowStatusIs(row.status, filteredStatus));
        if (matches.length !== 1) return null;
        const match = matches[0];
        const row = rows.nth(match.index);
        const checkbox = row.locator('input[type="checkbox"][value]');
        if (await checkbox.count() !== 1 || await checkbox.inputValue() !== match.id) return null;
        return { frame, id: match.id, reason: match.reason, note: match.note, notification: parentNotification(match.notification),
            statusButton: row.locator(':scope > td').nth(12).locator('button[title]') };
    } finally {
        reports.close();
    }
}

async function openDialog(interval, state) {
    state.dialog = { id: interval.id, selection: null, submitted: null, attempted: false };
    if (await interval.statusButton.count() !== 1) throw new Error('WebUntis status button is ambiguous.');
    await interval.statusButton.click({ timeout: 5_000 });
    const dialog = interval.frame.locator('[role="dialog"]:visible').filter({ has: interval.frame.locator('form#excuseForm') });
    await dialog.waitFor({ timeout: 8_000 });
    if (!state.dialog.selection) throw new Error('WebUntis dialog identity was not verified.');
    return dialog;
}

async function pickDialogOption(frame, dialog, widget, label, matches = value => normalize(value) === normalize(label)) {
    const input = dialog.locator(`[id="${widget}"]`);
    if (matches(await input.inputValue())) return;
    await dialog.locator(`[id="widget_${widget}"] .dijitArrowButton`).click({ timeout: 5_000 });
    const exact = frame.locator('[role="option"]:visible,.dijitMenuItem:visible')
        .and(frame.getByText(label, { exact: true }));
    await exact.click({ timeout: 5_000 });
    const deadline = Date.now() + 5_000;
    do {
        if (matches(await input.inputValue())) return;
        await delay(100);
    } while (Date.now() < deadline);
    throw new Error('The WebUntis selection was not accepted.');
}

async function dialogMatches(dialog, entry) {
    return statusIs(await dialog.locator('[id="excuseForm.idexcusestatus"]').inputValue(), statuses[entry.status])
        && await dialog.locator('[name="absenceReason"]').inputValue() === entry.reason.id
        && normalize(await dialog.locator('[id="excuseForm.idabsenceReason"]').inputValue()) === normalize(entry.reason.label)
        && (!entry.note || await dialog.locator('[name="absenceText"]').inputValue() === entry.note);
}

async function intervalMatches(page, target, interval, state, entry) {
    if (normalize(interval.reason) === normalize(entry.reason.label) && (!entry.note || interval.note.trim() === entry.note)) return true;
    state.dialog = null;
    const filtered = await locateInterval(page, target, entry, statuses[entry.status], entry.reason.id);
    return filtered?.id === interval.id && (!entry.note || filtered.note.trim() === entry.note);
}

function eligible(entry, scope) {
    const date = /^\d{4}-\d{2}-\d{2}$/;
    const clock = /^(?:[01]\d|2[0-3]):[0-5]\d$/;
    return Number.isSafeInteger(entry?.id) && entry.id > 0
        && (entry.externalId == null || guardToken.test(entry.externalId))
        && [entry.className, entry.firstName, entry.lastName, entry.reason?.label].every(value => typeof value === 'string' && value.trim())
        && Object.hasOwn(statuses, entry.status) && guardToken.test(entry.reason.id)
        && date.test(entry.date) && date.test(entry.endDate) && entry.date <= entry.endDate
        && entry.date >= scope.from && entry.endDate <= scope.until
        && ((entry.start === '' && entry.end === '') || (clock.test(entry.start) && clock.test(entry.end)))
        && typeof entry.note === 'string' && entry.note.length <= 500 && !/[\r\n]/.test(entry.note);
}

async function applyDecision(page, target, state, entry) {
    const wanted = statuses[entry.status];
    const categorized = await locateInterval(page, target, entry, wanted, entry.reason.id);
    if (categorized && (!entry.externalId || categorized.id === entry.externalId)
        && (!entry.note || categorized.note.trim() === entry.note)) {
        return { id: categorized.id, notification: categorized.notification };
    }

    const existing = await locateInterval(page, target, entry, wanted);
    if (existing) {
        if (entry.externalId && existing.id !== entry.externalId) return null;
        if (await intervalMatches(page, target, existing, state, entry)) return { id: existing.id, notification: existing.notification };
        if (!entry.externalId) return null;
        state.dialog = null;
    }

    const otherStatus = entry.status === 'excused' ? statuses.unexcused : statuses.excused;
    const interval = existing ? await locateInterval(page, target, entry, wanted)
        : await locateInterval(page, target, entry, 'offen')
            ?? (entry.externalId ? await locateInterval(page, target, entry, otherStatus) : null);
    if (!interval || (entry.externalId && interval.id !== entry.externalId)) return null;
    const dialog = await openDialog(interval, state);
    await pickDialogOption(interval.frame, dialog, 'excuseForm.idexcusestatus', wanted, value => statusIs(value, wanted));
    await pickDialogOption(interval.frame, dialog, 'excuseForm.idabsenceReason', entry.reason.label);
    if (entry.note) await dialog.locator('[name="absenceText"]').fill(entry.note);
    if (!await dialogMatches(dialog, entry)) return null;

    const values = await dialog.locator('form#excuseForm').evaluate((form, fields) => fields.map(name => {
        const input = form.elements.namedItem(name);
        return [name, input instanceof HTMLInputElement || input instanceof HTMLTextAreaElement ? input.value : null];
    }), formFields);
    if (values.some(([, value]) => value === null)) return null;
    const submitted = Object.fromEntries(values);
    if (!guardToken.test(submitted['excuse.status']) || !submitted._csrf) return null;

    const outcome = page.waitForResponse(response => response.url().startsWith(target.origin + dialogPath + '?')
        && response.request().method() === 'POST', { timeout: 10_000 }).catch(() => null);
    state.dialog.submitted = submitted;
    await dialog.getByText('Speichern', { exact: true }).filter({ visible: true }).click({ timeout: 5_000 });
    await outcome;
    if (!state.dialog.attempted) return null;
    state.dialog = null;
    const persisted = await locateInterval(page, target, entry, wanted);
    return persisted && persisted.id === interval.id && await intervalMatches(page, target, persisted, state, entry)
        ? { id: persisted.id, notification: persisted.notification } : null;
}

async function applyAbsenceDecisions(page, target, entries, progress) {
    if (!Array.isArray(entries)) throw new Error('Invalid WebUntis decisions.');
    const confirmed = {};
    const notifications = {};
    const state = { dialog: null };
    const route = decisionRoutes(target.origin, state);
    await page.route('**/*', route);
    try {
        const deadline = Date.now() + 220_000;
        for (const entry of entries) {
            if (Date.now() >= deadline) break;
            if (!eligible(entry, target.absenceScope)) continue;
            progress?.('decisions');
            try {
                const observation = await applyDecision(page, target, state, entry);
                if (observation) {
                    confirmed[entry.id] = observation.id;
                    notifications[entry.id] = observation.notification;
                }
            } catch {
                // A failed or unverified submission remains pending for a fresh read on retry.
            } finally {
                state.dialog = null;
            }
        }
        return { confirmed, notifications };
    } finally {
        await page.unroute('**/*', route);
    }
}

module.exports = { applyAbsenceDecisions, isDecisionWrite, parentNotification, rowStatusIs };
