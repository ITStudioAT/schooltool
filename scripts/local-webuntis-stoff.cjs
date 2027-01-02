'use strict';


const { existsSync, mkdirSync, readFileSync, renameSync, writeFileSync } = require('node:fs');
const { constants, generateKeyPairSync, privateDecrypt } = require('node:crypto');
const { createServer } = require('node:http');
const { isAbsolute, join } = require('node:path');
const { readOpenAbsenceReport, validateAbsenceScope } = require('./webuntis-absence-report.cjs');
const { applyAbsenceDecisions } = require('./webuntis-absence-decisions.cjs');
const { readWebUntisInbox } = require('./webuntis-inbox.cjs');
const { readOpenLessons } = require('./webuntis-open-lessons.cjs');
const { readCourseStatus } = require('./webuntis-course-status.cjs');

const TIMETABLE = '/timetable/my-teacher';
const ENTRIES = '/WebUntis/api/rest/view/v1/timetable/entries';
const DAY = 86_400_000;
const MAX_WEEK_CHANGES = 53;
const LOGIN_WIDTH = 1024;
const LOGIN_HEIGHT = 768;
const LOGIN_RESULT_WAIT = 8_000;
const LOGIN_KEYS = new Set([
    'Tab', 'Shift+Tab', 'Enter', 'Escape', 'Backspace', 'Delete', 'Home', 'End',
    'ArrowLeft', 'ArrowRight', 'ArrowUp', 'ArrowDown', 'Space', 'ControlOrMeta+a',
]);
const EDITOR = 'textarea:visible, [contenteditable="true"]:visible';
const viennaTime = new Intl.DateTimeFormat('sv-SE', {
    timeZone: 'Europe/Vienna', year: 'numeric', month: '2-digit', day: '2-digit',
    hour: '2-digit', minute: '2-digit', hourCycle: 'h23',
});

class TransferError extends Error {}

function parseIsoDate(date) {
    const instant = typeof date === 'string' && /^\d{4}-\d{2}-\d{2}$/.test(date) ? new Date(date) : null;
    if (!instant || !Number.isFinite(instant.getTime()) || instant.toISOString().slice(0, 10) !== date) {
        throw new TransferError('Das Unterrichtsdatum ist ungültig.');
    }

    return instant;
}

function weeksToPress(weekStart, targetDate) {
    const start = parseIsoDate(weekStart);
    if (start.getUTCDay() !== 1) {
        throw new TransferError('WebUntis zeigt keinen eindeutigen Wochenstundenplan an.');
    }

    return Math.floor((parseIsoDate(targetDate) - start) / (7 * DAY));
}

function weekStartFromLabel(label) {
    const dates = label.trim().match(/^(\d{2})\.\s*(\d{2})\.\s*[-–]\s*(\d{2})\.\s*(\d{2})\.\s*(\d{4})$/);
    if (!dates) throw new TransferError('Der WebUntis-Wochenzeitraum konnte nicht gelesen werden.');

    const [, firstDay, firstMonth, lastDay, lastMonth, year] = dates;
    const sunday = parseIsoDate(`${year}-${lastMonth}-${lastDay}`);
    const monday = new Date(sunday.getTime() - 6 * DAY).toISOString().slice(0, 10);
    if (sunday.getUTCDay() !== 0 || !monday.endsWith(`-${firstMonth}-${firstDay}`)) {
        throw new TransferError('Der WebUntis-Wochenzeitraum ist nicht eindeutig.');
    }

    return monday;
}


function normalizeLabel(label) {
    return typeof label === 'string'
        ? label.normalize('NFKC').toLocaleUpperCase('de-AT').replace(/[\s\u2010-\u2015-]+/g, '')
        : '';
}

function webUntisTarget(schoolUrl, { neutral = false } = {}) {
    const login = URL.canParse(schoolUrl) ? new URL(schoolUrl) : null;
    if (!login || login.protocol !== 'https:' || !/^[a-z0-9-]+\.webuntis\.com$/.test(login.hostname)
        || login.port || login.username || login.password || login.pathname !== '/WebUntis/'
        || !/^[a-z0-9-]+$/i.test(login.searchParams.get('school') || '')) {
        throw new TransferError('Für diese Schule ist kein WebUntis-Ziel eingerichtet.');
    }

    if (neutral) {
        const school = login.searchParams.get('school');
        login.search = new URLSearchParams({ school }).toString();
        login.hash = '';
    }

    return { origin: login.origin, loginUrl: login.href };
}

function validateTransfer(payload, schoolUrl) {
    const target = webUntisTarget(schoolUrl);
    parseIsoDate(payload?.date);
    const titleParts = typeof payload.title === 'string' ? payload.title.split(/\s+[-–—]\s+/) : [];
    const subject = normalizeLabel(titleParts[0]);
    const group = titleParts.length > 2 ? titleParts.at(-1).trim() : '';
    const groupedSubject = /^[1-9]\d*$/.test(group) ? subject + group : null;
    const classes = new Set(Array.isArray(payload.classes) ? payload.classes.map(normalizeLabel) : []);
    if (!subject || classes.size === 0 || classes.has('')) {
        throw new TransferError('Für diesen Kurs fehlen das Fachkürzel oder die Klassen in Schooltool.');
    }

    const periods = Array.isArray(payload.periods) ? payload.periods : [];
    const clock = /^(?:[01]\d|2[0-3]):[0-5]\d$/;
    if (periods.length === 0 || periods.length > 24 || periods.some((period, index) => {
        const previous = periods[index - 1];
        return !Number.isInteger(period?.hour) || period.hour < 0
            || typeof period.start !== 'string' || typeof period.end !== 'string'
            || !clock.test(period.start) || !clock.test(period.end) || period.start >= period.end
            || (previous && (previous.hour >= period.hour || previous.end > period.start));
    })) {
        throw new TransferError('Die Schulzeiten dieses Termins sind nicht eindeutig hinterlegt.');
    }
    if (typeof payload.text !== 'string' || [...payload.text].length > 4096) {
        throw new TransferError('Der Stofftext kann nicht übertragen werden.');
    }

    return { ...target, subject, groupedSubject, classes, date: payload.date, periods, text: payload.text };
}

function timetableDateTime(value) {
    if (typeof value !== 'string' || !/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}/.test(value)) return null;
    if (/(?:Z|[+-]\d{2}:?\d{2})$/i.test(value)) {
        const instant = new Date(value);
        return Number.isFinite(instant.getTime()) ? viennaTime.format(instant) : null;
    }

    return value.slice(0, 16).replace('T', ' ');
}


function resourceLabels(resources, type) {
    return new Set(resources.filter((resource) => resource.type === type).map((resource) => normalizeLabel(resource.displayName)));
}

function findLessonTargets(entries, target) {
    const days = entries?.days?.filter((day) => day.date === target.date);
    if (!days || days.length !== 1 || !Array.isArray(days[0].gridEntries)) {
        throw new TransferError('Für dieses Datum wurde kein eindeutiger Stundenplan geladen.');
    }

    const matches = days[0].gridEntries.flatMap((entry) => {
        const resources = Array.from({ length: 7 }, (_, index) => entry['position' + (index + 1)])
            .flatMap((position) => Array.isArray(position) ? position.map(({ current }) => current) : [])
            .filter(Boolean);
        const classes = resourceLabels(resources, 'CLASS');
        const subjects = resourceLabels(resources, 'SUBJECT');

        const [subject] = subjects;
        const matchesClass = classes.size === target.classes.size
            && [...classes].every((label) => target.classes.has(label));
        return matchesClass && subjects.size === 1 && (subject === target.subject || subject === target.groupedSubject)
            ? [{ entry, subject }]
            : [];
    });

    const lessons = [];
    for (let index = 0; index < target.periods.length;) {
        const period = target.periods[index];
        const possibleEnds = new Map();
        for (let last = index; last < target.periods.length; last++) {
            if (last > index && target.periods[last].hour !== target.periods[last - 1].hour + 1) break;
            possibleEnds.set(target.date + ' ' + target.periods[last].end, last);
        }

        const candidates = matches.filter(({ entry }) => timetableDateTime(entry.duration?.start) === target.date + ' ' + period.start
            && possibleEnds.has(timetableDateTime(entry.duration?.end)));
        const groupedCandidates = candidates.filter(({ subject }) => subject === target.groupedSubject);
        const bestCandidates = groupedCandidates.length ? groupedCandidates : candidates;
        const entry = bestCandidates.length === 1 ? bestCandidates[0].entry : null;
        const last = possibleEnds.get(timetableDateTime(entry?.duration?.end));
        const ids = entry?.ids;
        if (entry?.type !== 'NORMAL_TEACHING_PERIOD' || entry.status !== 'REGULAR'
            || (entry.statusDetail && entry.statusDetail !== 'CONFIRMED')
            || !Array.isArray(ids) || (ids.length !== 1 && ids.length !== last - index + 1)
            || new Set(ids).size !== ids.length
            || ids.some((id) => !Number.isSafeInteger(id) || id < 1 || lessons.some((lesson) => lesson.ids.includes(id)))) {
            throw new TransferError('Die Stunden für diesen Kurs sind in WebUntis nicht eindeutig zuordenbar.');
        }

        lessons.push({ ids, start: period.start, end: target.periods[last].end });
        index = last + 1;
    }

    return lessons;
}

function matchesTimetableResponse(response, target) {
    const url = new URL(response.url());
    const start = url.searchParams.get('start');
    const end = url.searchParams.get('end');

    return url.origin === target.origin && [ENTRIES, ENTRIES.slice('/WebUntis'.length)].includes(url.pathname)
        && response.request().method() === 'GET'
        && url.searchParams.get('timetableType') === 'MY_TIMETABLE'
        && response.ok() && start && end && start <= target.date && end >= target.date;
}

function isLessonView(url, target, lesson) {
    const prefix = `${TIMETABLE}/lessonDetails/`;
    if (url.origin !== target.origin || !url.pathname.startsWith(prefix)) return false;
    const [id, , , start, end, grouped] = url.pathname.slice(prefix.length).split('/');

    return /^\d+$/.test(id) && lesson.ids.includes(Number(id)) && grouped === String(lesson.ids.length > 1)
        && timetableDateTime(start) === `${target.date} ${target.start}`
        && timetableDateTime(end) === `${target.date} ${target.end}`;
}

async function readTimetable(page, target) {
    let responseForDate;
    const rememberResponse = (response) => {
        if (matchesTimetableResponse(response, target)) responseForDate = response;
    };

    page.on('response', rememberResponse);
    try {
        const timetable = new URL(TIMETABLE, target.origin);
        timetable.searchParams.set('date', target.date);
        await page.goto(timetable.href, { waitUntil: 'domcontentloaded' });

        const weekLabel = page.getByTestId('date-picker-with-arrows-date-text').filter({ visible: true });
        const login = page.locator('input[type="password"]:visible');
        await weekLabel.or(login).first().waitFor({ timeout: 12_000 }).catch(() => null);
        const view = new URL(page.url());
        if (await login.count() || view.origin !== target.origin || view.pathname.startsWith('/WebUntis/')) {
            throw new TransferError('Die Anmeldung bei WebUntis ist abgelaufen. Bitte erneut versuchen.');
        }
        if (view.pathname !== TIMETABLE || await weekLabel.count() !== 1) {
            throw new TransferError('Der persönliche Wochenstundenplan ist in WebUntis nicht verfügbar.');
        }

        let currentWeek = weekStartFromLabel(await weekLabel.innerText());
        for (let count = 0; weeksToPress(currentWeek, target.date) !== 0; count++) {
            const distance = weeksToPress(currentWeek, target.date);
            if (count >= MAX_WEEK_CHANGES || Math.abs(distance) > MAX_WEEK_CHANGES) {
                throw new TransferError('Das Datum ist mit den Stundenplanpfeilen nicht erreichbar.');
            }

            const direction = distance > 0 ? 'next' : 'previous';
            const previousLabel = await weekLabel.innerText();
            await page.getByTestId(`date-picker-with-arrows-${direction}`).click({ timeout: 4_000 });
            await page.waitForFunction((previous) => {
                const label = document.querySelector('[data-testid="date-picker-with-arrows-date-text"]');
                return label && label.innerText !== previous;
            }, previousLabel, { timeout: 5_000 });
            currentWeek = weekStartFromLabel(await weekLabel.innerText());
            if (Math.abs(weeksToPress(currentWeek, target.date)) >= Math.abs(distance)) {
                throw new TransferError('Der Stundenplan hat die gewünschte Woche nicht erreicht.');
            }
        }

        const response = responseForDate ?? await page.waitForResponse(
            (item) => matchesTimetableResponse(item, target), { timeout: 10_000 },
        );
        const lessons = findLessonTargets(await response.json(), target);
        if (new URL(page.url()).origin !== target.origin || new URL(page.url()).pathname !== TIMETABLE) {
            throw new TransferError('Der Stundenplan wurde zwischenzeitlich gewechselt.');
        }
        return lessons;
    } finally {
        page.off('response', rememberResponse);
    }
}


async function openLesson(page, target, lesson) {
    await page.getByTestId('timetable-grid-card-' + lesson.ids.join('-')).click({ timeout: 8_000 });
    await page.waitForURL((url) => isLessonView(url, target, lesson), { timeout: 8_000 });
}

async function lessonFrame(page, target, lesson) {
    if (!isLessonView(new URL(page.url()), target, lesson)) {
        throw new TransferError('Die geöffnete WebUntis-Stunde stimmt nicht mehr mit der Auswahl überein.');
    }

    const element = await page.locator('iframe#wu-page-iframe:visible').elementHandle({ timeout: 10_000 });
    const frame = await element?.contentFrame();
    await frame?.waitForURL((url) => url.origin === target.origin && url.pathname === '/WebUntis/embedded.do',
        { timeout: 10_000 });
    if (!frame) {
        throw new TransferError('Das Klassenbuch der ausgewählten Schule ist nicht verfügbar.');
    }

    return frame;
}

async function topicField(frame) {
    const section = frame.locator('.lesson-topic-section:visible');
    const labelled = frame.getByRole('textbox', { name: 'Lehrstoff', exact: true })
        .or(frame.getByPlaceholder(/^Lehrstoff(?: eingeben)?[.…]*$/i)).filter({ visible: true });
    const heading = frame.getByText('Lehrstoff', { exact: true }).filter({ visible: true });
    await section.or(labelled).or(heading).first().waitFor({ timeout: 10_000 });

    const sectionCount = await section.count();
    if (sectionCount === 1) {
        const dialog = frame.getByRole('dialog', { name: 'Lehrstoff', exact: true }).filter({ visible: true });
        const field = dialog.locator('form#lessonTopicForm textarea[name="topic"]:visible');
        const edit = section.getByRole('button', { name: 'Bearbeiten', exact: true }).filter({ visible: true });
        const inlineField = section.locator(EDITOR);

        await field.or(edit).or(inlineField).first().waitFor({ timeout: 10_000 }).catch(() => {});
        if (await field.count() === 1) return field;
        if (await inlineField.count() === 1) return inlineField;
        if (await edit.count() === 1) {
            await edit.click({ timeout: 5_000 });
            await field.first().waitFor({ timeout: 10_000 }).catch(() => {});
            if (await field.count() === 1) return field;
        }

        throw new TransferError('Im Lehrstoff-Abschnitt konnte kein eindeutiger Editor geöffnet werden.');
    }

    if (sectionCount > 1) {
        throw new TransferError('Im Klassenbuch wurden mehrere Lehrstoff-Abschnitte gefunden.');
    }
    if (await labelled.count() === 1) return labelled;

    await heading.waitFor({ timeout: 10_000 });
    if (await labelled.count() === 1) return labelled;

    let region = heading;
    for (let depth = 0; depth < 4; depth++) {
        region = region.locator('..');
        const otherSection = region.getByText(
            /^(Hausaufgaben?|Abwesenheiten|Abwesende Schüler.*|Klassenbucheinträge|Anmerkung|Notiz|Unterricht)$/i,
        ).filter({ visible: true });
        if (await otherSection.count() > 0) break;
        const candidates = region.locator(EDITOR);
        if (await candidates.count() > 1) break;
        if (await candidates.count() === 1) return candidates;
    }

    const openEditor = frame.getByRole('button', { name: /^Lehrstoff(?: bearbeiten| eintragen)?$/i })
        .or(heading.locator('../..').getByRole('button', { name: /^Bearbeiten$|^Eintragen$/i }))
        .filter({ visible: true });
    if (await openEditor.count() === 1) {
        await openEditor.click({ timeout: 4_000 });
        const field = frame.getByRole('dialog').filter({ hasText: /Lehrstoff/, visible: true }).locator(EDITOR);
        await field.waitFor({ timeout: 4_000 });
        return field;
    }

    throw new TransferError('Im Klassenbuch konnte kein eindeutiges Lehrstoff-Feld gefunden werden.');
}

async function fieldText(field) {
    return field.evaluate((element) => (element.value ?? element.innerText).replace(/\r\n/g, '\n'));
}

async function topicSaveButton(field) {
    const topicForm = field.locator('xpath=ancestor::form[@id="lessonTopicForm"][1]');
    if (await topicForm.count() === 1) {
        const dialog = topicForm.locator('xpath=ancestor::*[@role="dialog"][1]');
        const save = dialog.getByRole('button', { name: 'Speichern', exact: true }).filter({ visible: true });
        await save.first().waitFor({ timeout: 8_000 }).catch(() => {});
        if (await save.count() === 1) return save;

        throw new TransferError('Im Lehrstoff-Dialog wurde kein eindeutiger Speichern-Button gefunden.');
    }

    let region = field;
    for (let depth = 0; depth < 6; depth++) {
        region = region.locator('..');
        if (await region.locator(EDITOR).count() !== 1) break;
        if (await region.getByText(/^(Hausaufgaben?|Abwesenheiten|Klassenbucheinträge)$/i).count() > 0) break;
        const buttons = region.getByRole('button', { name: 'Speichern', exact: true }).filter({ visible: true });
        if (await buttons.count() > 1) break;
        if (await buttons.count() === 1) return buttons;
    }

    throw new TransferError('Für dieses Lehrstoff-Feld wurde kein eindeutiger Speichern-Button gefunden.');
}

async function writeTopic(page, target, lesson) {
    const frame = await lessonFrame(page, target, lesson);
    const field = await topicField(frame);
    if (await fieldText(field) === target.text) return;
    if (!await field.isEditable()) throw new TransferError('Diese Stunde erlaubt keine Lehrstoffänderung.');

    await field.fill(target.text);
    const save = await topicSaveButton(field);
    if (await fieldText(field) !== target.text || !isLessonView(new URL(page.url()), target, lesson)
        || new URL(frame.url()).origin !== target.origin) {
        throw new TransferError('Eingabe oder Zielstunde konnte vor dem Speichern nicht bestätigt werden.');
    }

    try {
        const acknowledged = page.waitForEvent('requestfinished', {
            predicate: (request) => {
                if (!['POST', 'PUT', 'PATCH'].includes(request.method())) return false;
                if (new URL(request.url()).origin !== target.origin) return false;
                return request.frame() === frame;
            },
            timeout: 8_000,
        }).then(() => true, () => false);
        const closed = save.waitFor({ state: 'hidden', timeout: 8_000 }).then(() => true, () => false);
        await save.click({ timeout: 5_000 });
        if (!await acknowledged && !await closed) {
            throw new TransferError('Die Antwort von WebUntis steht noch aus.');
        }
        // Even a success message is not sufficient: re-read after loading the lesson again.
        await page.reload({ waitUntil: 'domcontentloaded' });
        await page.waitForURL((url) => isLessonView(url, target, lesson), { timeout: 8_000 });
        const persisted = await topicField(await lessonFrame(page, target, lesson));
        if (await fieldText(persisted) === target.text) return;
    } catch {
        // A timeout may happen after a write. The next click re-reads before attempting another save.
    }

    throw new TransferError('WebUntis hat die Speicherung nicht bestätigt. Bitte prüfen oder erneut versuchen.');
}


function loadPlaywright() {
    return require(process.env.SCHOOLTOOL_WEBUNTIS_PLAYWRIGHT || 'playwright');
}

async function openProfile(profile, headless, { online = false, restoreTabs = true } = {}) {
    const defaultProfile = join(profile, 'Default');
    const preferences = join(defaultProfile, 'Preferences');
    if (!existsSync(preferences)) {
        mkdirSync(defaultProfile, { recursive: true, mode: 0o700 });
        writeFileSync(preferences, JSON.stringify({
            credentials_enable_service: false,
            profile: { password_manager_enabled: false },
        }), { flag: 'wx', mode: 0o600 });
    }

    const { chromium } = loadPlaywright();
    const options = {
        headless, chromiumSandbox: true, timeout: 10_000, locale: 'de-AT', timezoneId: 'Europe/Vienna',
        serviceWorkers: 'block', acceptDownloads: false,
        viewport: online ? { width: LOGIN_WIDTH, height: LOGIN_HEIGHT } : { width: 1366, height: 900 },
        args: ['--disable-sync', '--no-first-run', ...(restoreTabs ? ['--restore-last-session'] : [])],
    };

    for (const channel of online ? [undefined] : ['msedge', 'chrome', undefined]) {
        try {
            return await chromium.launchPersistentContext(profile, { ...options, channel });
        } catch (error) {
            if (!/executable doesn't exist|distribution .* is not found/i.test(error.message)) throw error;
        }
    }

    throw new TransferError('Für Playwright wird Microsoft Edge, Google Chrome oder Chromium benötigt.');
}

async function connectToWebUntis(context, target, interactive) {
    const page = context.pages()[0] ?? await context.newPage();
    await page.goto(target.loginUrl, {
        waitUntil: 'domcontentloaded', timeout: 18_000,
    });
    const signedIn = page.getByText('Abmelden', { exact: true }).filter({ visible: true });
    const password = page.locator('input[type="password"]:visible');

    if (!interactive) {
        await signedIn.or(password).first().waitFor({ timeout: 8_000 }).catch(() => {});
        return new URL(page.url()).origin === target.origin && await signedIn.count() === 1 ? page : null;
    }

    await page.bringToFront();
    try {
        await signedIn.waitFor({ timeout: 90_000 });
    } catch {
        throw new TransferError('Die Anmeldung bei WebUntis wurde nicht abgeschlossen. Bitte erneut versuchen.');
    }
    if (new URL(page.url()).origin !== target.origin) {
        throw new TransferError('Die Anmeldung bei der ausgewählten Schule konnte nicht bestätigt werden.');
    }

    return page;
}

async function restoreOnlineSession(context, sessionFile) {
    if (!existsSync(sessionFile)) return;
    const cookies = JSON.parse(readFileSync(sessionFile, 'utf8'));
    await context.addCookies(cookies.filter(cookie => cookie.expires === -1 || cookie.expires > Date.now() / 1000));
}

async function rememberOnlineSession(context, target, sessionFile) {
    const cookies = await context.cookies(target.loginUrl);
    const temporaryFile = `${sessionFile}.tmp`;
    writeFileSync(temporaryFile, JSON.stringify(cookies), { mode: 0o600 });
    renameSync(temporaryFile, sessionFile);
}

function allowedLoginOrigin(origin, schoolOrigin) {
    return origin === schoolOrigin || origin === 'https://login.microsoftonline.com';
}

async function nativeLoginFields(page, target) {
    if (new URL(page.url()).origin !== target.origin) return null;

    const form = page.locator('form').filter({ has: page.locator('input[type="password"]:visible') });
    const username = form.locator('input[type="text"]:visible, input[type="email"]:visible');
    const password = form.locator('input[type="password"]:visible');
    const submit = form.locator('button[type="submit"]:visible').filter({ hasText: /^(Login|Anmelden|Sign in)$/i });
    const counts = await Promise.all([form.count(), username.count(), password.count(), submit.count()]);

    return counts.every(count => count === 1) ? { username, password, submit } : null;
}

function decryptLoginText(privateKey, value) {
    const encrypted = Buffer.from(value, 'base64');
    if (encrypted.length !== 256) throw new TransferError('Die verschlüsselte Anmeldeeingabe ist ungültig.');

    return privateDecrypt({ key: privateKey, padding: constants.RSA_PKCS1_OAEP_PADDING, oaepHash: 'sha256' }, encrypted);
}

async function fillLoginField(field, privateKey, ciphertexts) {
    const parts = [];
    let text;
    try {
        for (const ciphertext of ciphertexts) parts.push(decryptLoginText(privateKey, ciphertext));
        text = Buffer.concat(parts);
        await field.fill(text.toString('utf8'), { timeout: 1_000 });
    } finally {
        for (const part of parts) part.fill(0);
        text?.fill(0);
    }
}

async function loginAction(page, target, privateKey, action) {
    if (!allowedLoginOrigin(new URL(page.url()).origin, target.origin)) return false;
    if (action?.type === 'credentials') {
        const fields = await nativeLoginFields(page, target);
        if (!fields) return false;

        await fillLoginField(fields.username, privateKey, action.encryptedUsername);
        if (new URL(page.url()).origin !== target.origin) return false;
        await fillLoginField(fields.password, privateKey, action.encryptedPassword);
        if (new URL(page.url()).origin !== target.origin) return false;
        await fields.submit.click({ timeout: 1_000 });
    } else if (action?.type === 'click' && Number.isInteger(action.x) && Number.isInteger(action.y)
        && action.x >= 0 && action.x < LOGIN_WIDTH && action.y >= 0 && action.y < LOGIN_HEIGHT) {
        await page.mouse.click(action.x, action.y);
    } else if (action?.type === 'key' && LOGIN_KEYS.has(action.key)) {
        await page.keyboard.press(action.key);
    } else if (action?.type === 'text' && typeof action.encrypted === 'string') {
        const text = decryptLoginText(privateKey, action.encrypted);
        try {
            await page.keyboard.insertText(text.toString('utf8'));
        } finally {
            text.fill(0);
        }
    } else {
        return false;
    }

    return true;
}

async function loginWithCredentials(context, target, attempt) {
    const page = context.pages()[0];
    const fields = page ? await nativeLoginFields(page, target) : null;
    if (!fields) {
        throw new TransferError('Das WebUntis-Anmeldeformular für diese Schule konnte nicht geöffnet werden.');
    }

    if (attempt) {
        const destination = await fields.submit.evaluate(button => button.getAttribute('formaction') || button.form?.action);
        if (!destination || new URL(destination, page.url()).origin !== target.origin) {
            throw new TransferError('Das Ziel der WebUntis-Anmeldung konnte nicht bestätigt werden.');
        }
        await loginAction(page, target, attempt.privateKey, { ...attempt, type: 'credentials' }).catch(() => false);
        const signedIn = page.getByText('Abmelden', { exact: true }).filter({ visible: true });
        await signedIn.waitFor({ timeout: 12_000 }).catch(() => {});
        if (new URL(page.url()).origin === target.origin && await signedIn.count() === 1) return { page };
        if (!await nativeLoginFields(page, target)) {
            throw new TransferError('WebUntis verlangt einen weiteren Anmeldeschritt. Prüfe deinen WebUntis-Zugang.');
        }
    }

    const { publicKey, privateKey } = generateKeyPairSync('rsa', { modulusLength: 2048 });
    return {
        challenge: {
            ok: false,
            status: 'login_required',
            message: attempt ? 'WebUntis hat die Anmeldung noch nicht bestätigt. Bitte prüfe deine Eingaben.'
                : 'Bitte melde dich bei WebUntis an.',
            publicKey: publicKey.export({ type: 'spki', format: 'der' }).toString('base64'),
            privateKey: privateKey.export({ type: 'pkcs8', format: 'pem' }),
        },
    };
}

async function waitForOnlineLogin(page, target, socketPath) {
    const { publicKey, privateKey } = generateKeyPairSync('rsa', { modulusLength: 2048 });
    const key = publicKey.export({ type: 'spki', format: 'der' }).toString('base64');
    let handling = false;
    let submittedAt = 0;
    let inputComplete = Promise.resolve();
    const server = createServer(async (request, response) => {
        response.setHeader('content-type', 'application/json');
        response.setHeader('cache-control', 'no-store');
        if (handling) {
            response.writeHead(409).end('{}');
            return;
        }
        handling = true;
        try {
            if (request.method === 'GET' && (request.url === '/frame' || request.url === '/form')
                && allowedLoginOrigin(new URL(page.url()).origin, target.origin)) {
                if (request.url === '/form' && await nativeLoginFields(page, target)) {
                    const pending = submittedAt > 0 && Date.now() - submittedAt < LOGIN_RESULT_WAIT;
                    response.end(JSON.stringify({ form: true, key, pending, retry: submittedAt > 0 && !pending }));
                } else {
                    const image = await page.screenshot({ type: 'jpeg', quality: 48, timeout: 3500 });
                    response.end(JSON.stringify({ image: image.toString('base64'), key, width: LOGIN_WIDTH, height: LOGIN_HEIGHT }));
                }
            } else if (request.method === 'POST' && request.url === '/input') {
                inputComplete = new Promise(resolve => {
                    response.once('finish', resolve);
                    response.once('close', resolve);
                });
                let body = '';
                for await (const chunk of request) {
                    body += chunk;
                    if (body.length > 8192) {
                        response.writeHead(413).end('{}');
                        return;
                    }
                }
                const action = JSON.parse(body);
                if (action?.type === 'credentials' && Date.now() - submittedAt < LOGIN_RESULT_WAIT) {
                    response.writeHead(409).end('{}');
                    return;
                }
                const accepted = await loginAction(page, target, privateKey, action);
                if (accepted && action.type === 'credentials') submittedAt = Date.now();
                response.writeHead(accepted ? 200 : 400).end('{}');
            } else {
                response.writeHead(404).end('{}');
            }
        } catch {
            if (!response.headersSent) response.writeHead(409);
            response.end('{}');
        } finally {
            handling = false;
        }
    });

    try {
        await new Promise((resolve, reject) => {
            server.once('error', reject);
            server.listen(socketPath, resolve);
        });
        const authenticated = page.getByText('Abmelden', { exact: true }).filter({ visible: true });
        await authenticated.waitFor({ timeout: 110_000 }).catch(() => {});
        await inputComplete;
        return new URL(page.url()).origin === target.origin && await authenticated.count() === 1;
    } finally {
        server.close();
        server.closeAllConnections();
    }
}

async function transferTopic(page, target, check = false) {
    const lessons = await readTimetable(page, target);
    let confirmed = 0;
    for (const lesson of lessons) {
        try {
            if (confirmed > 0) {
                const current = await readTimetable(page, target);
                if (JSON.stringify(current) !== JSON.stringify(lessons)) {
                    throw new TransferError('Der WebUntis-Stundenplan hat sich während der Übertragung geändert.');
                }
            }

            const lessonTarget = { ...target, start: lesson.start, end: lesson.end };
            await openLesson(page, lessonTarget, lesson);
            if (check) {
                const field = await topicField(await lessonFrame(page, lessonTarget, lesson));
                await topicSaveButton(field);
            } else {
                await writeTopic(page, lessonTarget, lesson);
            }
            confirmed++;
        } catch (error) {
            if (confirmed > 0 && !check) {
                throw new TransferError('WebUntis hat ' + confirmed + ' von ' + lessons.length
                    + ' Einträgen bestätigt. Bitte erneut versuchen.');
            }
            throw error;
        }
    }

    return confirmed;
}

async function main() {
    const [schoolUrl, profile, checkFlag, socketPath] = process.argv.slice(2);
    if (!profile || !isAbsolute(profile)) throw new TransferError('Das lokale WebUntis-Profil ist nicht verfügbar.');

    let input = '';
    for await (const chunk of process.stdin.setEncoding('utf8')) input += chunk;
    const payload = JSON.parse(input);
    const report = checkFlag === '--absence-report';
    const openLessons = checkFlag === '--open-lessons';
    const courseStatus = checkFlag === '--course-status';
    const classRegisterQuery = openLessons || courseStatus;
    const target = report
        ? { ...webUntisTarget(schoolUrl), absenceScope: validateAbsenceScope(payload) }
        : classRegisterQuery ? webUntisTarget(schoolUrl, { neutral: true }) : validateTransfer(payload, schoolUrl);
    const check = checkFlag === '--check';
    const online = ['--online-prepare', '--online-transfer'].includes(checkFlag);
    if (online || report || classRegisterQuery) process.umask(0o077);
    const sessionFile = join(profile, 'webuntis-session.json');
    const progress = (step) => process.stderr.write(`webuntis-progress:${step}\n`);
    let context = await openProfile(profile, true, { online, restoreTabs: !classRegisterQuery });

    try {
        if (online || report || classRegisterQuery) {
            if (online) await restoreOnlineSession(context, sessionFile);
            await context.route('**/*', async (route) => {
                const request = route.request();
                if (request.isNavigationRequest() && !allowedLoginOrigin(new URL(request.url()).origin, target.origin)) {
                    await route.abort();
                    return;
                }
                await route.continue();
            });
            await context.routeWebSocket('**/*', (socket) => socket.close());
        }
        if (report) progress('connect');
        let page = await connectToWebUntis(context, target, false);
        if (!page && (report || classRegisterQuery) && existsSync(sessionFile)) {
            await restoreOnlineSession(context, sessionFile);
            page = await connectToWebUntis(context, target, false);
        }
        if (checkFlag === '--online-prepare') {
            if (!socketPath || !isAbsolute(socketPath)) throw new TransferError('Die Anmeldeansicht ist nicht verfügbar.');
            const ready = Boolean(page) || await waitForOnlineLogin(context.pages()[0], target, socketPath);
            if (ready) await rememberOnlineSession(context, target, sessionFile);
            return ready ? { ok: true } : {
                ok: false, status: 'login_required', message: 'Die Anmeldung bei WebUntis wurde nicht abgeschlossen.',
            };
        }
        if (!page && (report || classRegisterQuery)) {
            if (report) progress('login');
            const result = await loginWithCredentials(context, target, payload.login);
            if (result.challenge) return result.challenge;
            page = result.page;
        }
        if (!page) {
            if (check) throw new TransferError('Im lokalen WebUntis-Profil ist eine Anmeldung erforderlich.');
            if (online) {
                return { ok: false, status: 'login_required', message: 'Bitte erneut bei WebUntis anmelden.' };
            }

            await context.close();
            context = await openProfile(profile, false);
            page = await connectToWebUntis(context, target, true);
        }
        if (online || report || classRegisterQuery) await rememberOnlineSession(context, target, sessionFile);
        if (courseStatus) {
            try {
                const statuses = payload.scopes.length
                    ? await readCourseStatus(page, target, payload.scopes, validateTransfer, normalizeLabel) : [];
                const openEntries = payload.includeOpenEntries ? await readOpenLessons(page, target) : null;
                return { ok: true, statuses, openEntries };
            } catch {
                throw new TransferError('Die Kursstatus im WebUntis-Klassenbuch konnten nicht vollständig gelesen werden.');
            }
        }
        if (openLessons) {
            try {
                return { ok: true, ...await readOpenLessons(page, target) };
            } catch {
                throw new TransferError('Die offenen Stunden ab Schuljahresbeginn konnten nicht vollständig gelesen werden.');
            }
        }
        if (report) {
            if (Array.isArray(payload.decisions)) {
                return { ok: true, ...await applyAbsenceDecisions(page, target, payload.decisions, progress) };
            }
            let reportData;
            try {
                if (payload.checkOnly === true && Array.isArray(payload.checkClasses)) {
                    let reasons = null;
                    for (const className of payload.checkClasses) {
                        const scope = validateAbsenceScope({ ...payload, className });
                        const checked = await readOpenAbsenceReport(page, {
                            ...target, absenceScope: scope, loadReasons: payload.loadReasons === true && !reasons?.length,
                        }, progress, true);
                        if (checked.reasons?.length) reasons = checked.reasons;
                    }
                    return { ok: true, reasons };
                }
                reportData = await readOpenAbsenceReport(page, { ...target, loadReasons: payload.loadReasons === true }, progress, payload.checkOnly === true);
            } catch {
                throw new TransferError('Die offenen Fehlzeiten konnten für diese Klasse in WebUntis nicht geladen werden. Prüfe den Klassenbuch-Zugang.');
            }
            if (payload.checkOnly === true) return { ok: true, reasons: reportData.reasons };
            const result = { ok: true, report: reportData.csv.toString('base64'), reasons: reportData.reasons };
            if (payload.includeInbox === false) return result;
            progress('inbox');
            const inbox = await readWebUntisInbox(page, target.origin).catch(() => null);
            return { ...result, inbox };
        }
        const count = await transferTopic(page, target, check);
        return check ? { ok: true, count } : { ok: true };
    } finally {
        await context.close();
    }
}

if (require.main === module) {
    main().then(result => console.log(JSON.stringify(result))).catch((error) => {
        console.log(JSON.stringify({
            ok: false,
            message: error instanceof TransferError
                ? error.message
                : 'WebUntis konnte nicht sicher aktualisiert werden. Bitte erneut versuchen.',
        }));
        process.exitCode = 1;
    });
}

module.exports = {
    connectToWebUntis, findLessonTargets, loadPlaywright, loginAction, loginWithCredentials, readTimetable, rememberOnlineSession, restoreOnlineSession,
    transferTopic, validateTransfer, waitForOnlineLogin, webUntisTarget, weekStartFromLabel, weeksToPress, writeTopic,
};
