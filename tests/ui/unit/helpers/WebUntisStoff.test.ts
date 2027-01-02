// @vitest-environment node

import assert from 'node:assert/strict';
import { constants, createHash, generateKeyPairSync, publicEncrypt } from 'node:crypto';
import { mkdtemp, rm } from 'node:fs/promises';
import { createRequire } from 'node:module';
import { tmpdir } from 'node:os';
import { join } from 'node:path';
import { test } from 'vitest';

const require = createRequire(import.meta.url);
const { readOpenLessons } = require('../../../../scripts/webuntis-open-lessons.cjs');
const { statusForDate } = require('../../../../scripts/webuntis-course-status.cjs');
const {
    connectToWebUntis, findLessonTargets, loadPlaywright, loginAction, rememberOnlineSession, restoreOnlineSession,
    transferTopic, validateTransfer, webUntisTarget, weekStartFromLabel, weeksToPress,
} = require('../../../../scripts/local-webuntis-stoff.cjs');

test('calculates the arrow direction across the end of the year and rejects invalid weeks and dates', () => {
    assert.equal(weekStartFromLabel('28. 12. - 03. 01. 2027'), '2026-12-28');
    assert.equal(weeksToPress('2027-01-04', '2027-01-10'), 0);
    assert.equal(weeksToPress('2027-01-04', '2027-01-11'), 1);
    assert.equal(weeksToPress('2027-01-04', '2027-01-03'), -1);
    assert.throws(() => weeksToPress('2027-01-04', '2027-02-29'));
    assert.throws(() => weeksToPress('2027-01-05', '2027-01-11'));
});


const samplePayload = {
    title: 'FACH - 1X - 2', classes: ['1-X'], date: '2027-01-12',
    periods: [{ hour: 2, start: '08:40', end: '09:30' }],
    text: 'Synthetischer Stoff\nZweite Zeile',
};
const sampleSchool = 'https://sample.webuntis.com/WebUntis/?school=example';
const mockTarget = {
    ...validateTransfer(samplePayload, sampleSchool),
    origin: 'https://untis-fixture.invalid',
    loginUrl: 'https://untis-fixture.invalid/WebUntis/?school=example',
};
const sampleClass = { current: { type: 'CLASS', displayName: '1X' } };
const sampleEntry = {
    ids: [42], type: 'NORMAL_TEACHING_PERIOD', status: 'REGULAR', statusDetail: 'CONFIRMED',
    duration: { start: '2027-01-12T07:40:00Z', end: '2027-01-12T08:30:00Z' },
    position1: [{ current: { type: 'SUBJECT', displayName: 'FACH' } }],
    position2: [sampleClass],
};
const entriesFor = (...entries) => ({ days: [{ date: mockTarget.date, gridEntries: entries }] });

test('keeps WebUntis topic and attendance statuses separate across the periods of a course date', () => {
    const normalize = (label?: string) => label?.replaceAll('-', '').toUpperCase() ?? '';
    const lesson = {
        date: '2027-01-12',
        subject: 'FACH',
        groupedSubject: 'FACH2',
        classes: new Set(['1X']),
        periods: [{ start: '08:40', end: '09:30' }, { start: '09:35', end: '10:25' }],
    };
    const first = {
        date: 20270112, startTime: 840, endTime: 930, topic: 'Erfasst', absChecked: false,
        classes: [{ el: { nameShort: '1-X' } }], subject: { el: { nameShort: 'FACH2' } },
    };
    const second = { ...first, startTime: 935, endTime: 1025, topic: null, absChecked: true };
    const otherClass = { ...first, classes: [{ el: { nameShort: '2-X' } }] };
    const topicHashes = [createHash('sha256').update('Erfasst').digest('hex')];

    assert.deepEqual(statusForDate(lesson, [first, second, otherClass], true, normalize), {
        topic: 'partial', attendance: 'partial', topicHashes,
    });
    assert.deepEqual(statusForDate(lesson, [first, { ...second, topic: 'Erfasst', absChecked: null }], true, normalize), {
        topic: 'entered', attendance: 'missing', topicHashes,
    });
    assert.deepEqual(statusForDate(lesson, [first, second], false, normalize), {
        topic: 'partial', attendance: null, topicHashes,
    });
    assert.deepEqual(statusForDate(lesson, [first, { ...first }, second], true, normalize), {
        topic: null, attendance: null, topicHashes: [],
    });
    assert.deepEqual(statusForDate(lesson, [{ ...first, hasAbsences: true }, { ...second, absChecked: false }], true, normalize), {
        topic: 'partial', attendance: 'partial', topicHashes,
    });

    const reportLesson = { ...lesson, periods: lesson.periods.map((period, index) => ({ ...period, hour: index + 2 })) };
    const schooltoolHash = createHash('sha256').update('SchooltoolText').digest('hex');
    const report = statusForDate(reportLesson, [
        { ...first, topic: 'Erfasst\nText' },
        { ...second, topic: 'Erfasst Text' },
    ], true, normalize, schooltoolHash);
    assert.deepEqual(report.topicVariants, [{ text: 'Erfasst\nText', hours: [2, 3] }]);
    const sameText = statusForDate(reportLesson, [
        { ...first, topic: 'Schooltool - Text\n\n' }, second,
    ], true, normalize, schooltoolHash);
    assert.deepEqual(sameText.topicVariants, []);
});

test('reads the open periods from the schoolyear start and rejects an incomplete rendered list', async () => {
    const { chromium } = loadPlaywright();
    const browser = await chromium.launch({ channel: 'chrome', headless: true });
    const page = await browser.newPage();
    const { origin } = mockTarget;
    const api = '/WebUntis/api/rest/view/v1/classreg/open-periods';
    const from = '2026-09-07';
    let returnedIds = [1, 2];

    try {
        await page.route('**/*', route => {
            const path = new URL(route.request().url()).pathname;
            if (path === api + '/meta') {
                return route.fulfill({ json: { schoolYear: { start: from, end: '2027-07-11' } } });
            }
            if (path === api) {
                const scope = route.request().postDataJSON();
                const ids = scope.dateRange.start === from ? returnedIds : [];
                return route.fulfill({ json: { periods: ids.map(id => ({ period: { id } })), total: 188 } });
            }
            const pages: Record<string, string> = {
                '/': '<a href="#" onclick="this.nextElementSibling.hidden=false;return false">Klassenbuch</a>'
                    + '<a href="/open-periods" hidden>Offene Stunden</a>',
                '/open-periods': `
                    <h2>Offene Stunden</h2>
                    <div class="page-header-date-picker">
                        <div role="dropdown-container-layer" onclick="this.querySelector('span').hidden=false">
                            Zeitraum <span hidden onclick="loadPeriods('${from}')">Beginn des Schuljahres</span>
                        </div>
                    </div>
                    <table>
                        <thead><tr><th></th><th>Datum</th><th>Lehrstoff</th></tr></thead>
                        <tbody></tbody>
                    </table>
                    <script>
                        fetch('${api}/meta');
                        async function loadPeriods(start) {
                            const response = await fetch('${api}', {
                                method: 'POST',
                                headers: { 'Content-Type': 'application/json' },
                                body: JSON.stringify({
                                    filter: 'TOPIC_OR_ABSENCE_OPEN', dateRange: { start, end: '2027-01-02' },
                                }),
                            });
                            const { periods } = await response.json();
                            if (periods.length) document.querySelector('tbody').innerHTML =
                                '<tr data-row-key="1"><td></td><td>07.09.2026</td><td>Offen</td></tr>'
                                + '<tr data-row-key="2"><td></td><td>08.09.2026</td><td>Erfasst</td></tr>';
                        }
                        loadPeriods('2026-12-28');
                    </script>`,
            };
            return route.fulfill({ contentType: 'text/html; charset=utf-8', body: pages[path] });
        });

        await page.goto(origin);
        assert.deepEqual(await readOpenLessons(page, { origin }), {
            from,
            headers: ['Datum', 'Lehrstoff'],
            rows: [['07.09.2026', 'Offen'], ['08.09.2026', 'Erfasst']],
        });

        returnedIds = [1, 2, 3];
        await page.goto(origin);
        await assert.rejects(readOpenLessons(page, { origin }), /incomplete/);

        returnedIds = [];
        await page.goto(origin);
        assert.deepEqual(await readOpenLessons(page, { origin }), { from, headers: [], rows: [] });
    } finally {
        await browser.close();
    }
}, 15_000);

test('prefers the WebUntis subject for the course group and excludes another group', () => {
    const groupEntry = (group: number, id: number) => ({
        ...sampleEntry, ids: [id], position1: [{ current: { type: 'SUBJECT', displayName: 'FACH' + group } }],
    });
    const firstGroup = groupEntry(1, 41);
    const secondGroup = groupEntry(2, 43);
    const expected = [{ ids: [43], start: '08:40', end: '09:30' }];

    assert.deepEqual(findLessonTargets(entriesFor(secondGroup), mockTarget), expected);
    assert.deepEqual(findLessonTargets(entriesFor(firstGroup, sampleEntry, secondGroup), mockTarget), expected);
    assert.throws(() => findLessonTargets(entriesFor(firstGroup), mockTarget), /nicht eindeutig/);
    assert.throws(() => findLessonTargets(entriesFor(secondGroup, groupEntry(2, 44)), mockTarget), /nicht eindeutig/);
    assert.throws(() => findLessonTargets(entriesFor(sampleEntry, {
        ...secondGroup, status: 'CANCELLED',
    }), mockTarget), /nicht eindeutig/);
});

test('matches any course by its classes, subject, date and hours and rejects unsafe alternatives', () => {
    const differentClass = {
        ...sampleEntry, ids: [37], position2: [{ current: { type: 'CLASS', displayName: '1XY' } }],
    };
    assert.deepEqual(findLessonTargets(entriesFor(differentClass, sampleEntry), mockTarget), [
        { ids: [42], start: '08:40', end: '09:30' },
    ]);
    for (const unsafe of [
        [],
        [differentClass],
        [sampleEntry, { ...sampleEntry, ids: [43] }],
        [{ ...sampleEntry, ids: [42, 43] }],
        [{ ...sampleEntry, status: 'CANCELLED' }],
        [{ ...sampleEntry, duration: { ...sampleEntry.duration, end: '2027-01-12T09:30:00Z' } }],
        [{ ...sampleEntry, position2: [...sampleEntry.position2, ...differentClass.position2] }],
    ]) {
        assert.throws(() => findLessonTargets(entriesFor(...unsafe), mockTarget), /nicht eindeutig/);
    }

    assert.throws(() => validateTransfer(samplePayload, 'https://webuntis.example.invalid/WebUntis/?school=example'), /kein WebUntis-Ziel/);
    assert.throws(() => validateTransfer({ ...samplePayload, classes: [] }, sampleSchool), /fehlen/);
});

const secondPeriod = { hour: 3, start: '09:35', end: '10:25' };
const secondEntry = {
    ...sampleEntry, ids: [43], duration: { start: '2027-01-12T08:35:00Z', end: '2027-01-12T09:25:00Z' },
};
const combinedEntry = {
    ...sampleEntry, ids: [42, 43], duration: { ...sampleEntry.duration, end: secondEntry.duration.end },
};

test('accepts a double period as either one grouped entry or two distinct entries', () => {
    const target = { ...mockTarget, periods: [...mockTarget.periods, secondPeriod] };
    assert.deepEqual(findLessonTargets(entriesFor(sampleEntry, secondEntry), target), [
        { ids: [42], start: '08:40', end: '09:30' }, { ids: [43], start: '09:35', end: '10:25' },
    ]);
    assert.deepEqual(findLessonTargets(entriesFor(combinedEntry), target), [
        { ids: [42, 43], start: '08:40', end: '10:25' },
    ]);
    assert.throws(() => findLessonTargets(entriesFor(combinedEntry, sampleEntry), target), /nicht eindeutig/);
    assert.throws(() => findLessonTargets(entriesFor(sampleEntry), target), /nicht eindeutig/);
    assert.throws(() => findLessonTargets(entriesFor(combinedEntry), {
        ...target, periods: [mockTarget.periods[0], { ...secondPeriod, hour: 4 }],
    }), /nicht eindeutig/);
});

test('asks for an interactive WebUntis login only when the isolated profile is signed out', async () => {
    const { chromium } = loadPlaywright();
    const browser = await chromium.launch({ channel: 'chrome', headless: true });
    const context = await browser.newContext();
    let signedIn = false;
    await context.route(mockTarget.origin + '/WebUntis/**', (route) => route.fulfill({
        contentType: 'text/html',
        body: signedIn ? '<button>Abmelden</button>' : '<input type="password">',
    }));

    try {
        assert.equal(await connectToWebUntis(context, mockTarget, false), null);
        signedIn = true;
        const page = await connectToWebUntis(context, mockTarget, false);
        assert.equal(new URL(page.url()).origin, mockTarget.origin);
    } finally {
        await browser.close();
    }
});

test('uses the neutral school address for background login', () => {
    const target = webUntisTarget(`${sampleSchool}&login=1#lesson`, { neutral: true });
    assert.equal(target.loginUrl, sampleSchool);
});

test('relays encrypted login input and carries a session cookie into the next browser context', async () => {
    const { chromium } = loadPlaywright();
    const browser = await chromium.launch({ channel: 'chrome', headless: true });
    const directory = await mkdtemp(join(tmpdir(), 'schooltool-webuntis-test-'));
    const sessionFile = join(directory, 'session.json');
    const { publicKey, privateKey } = generateKeyPairSync('rsa', { modulusLength: 2048 });
    const encrypt = value => publicEncrypt({ key: publicKey, padding: constants.RSA_PKCS1_OAEP_PADDING, oaepHash: 'sha256' },
        value).toString('base64');
    const encrypted = encrypt(Buffer.from('Beispiel-Ä!'));
    const password = Buffer.from('Synthetisch-Ä🔐');
    const credentials = {
        type: 'credentials', encryptedUsername: [encrypt(Buffer.from('Testperson'))],
        encryptedPassword: [encrypt(password.subarray(0, 13)), encrypt(password.subarray(13))],
    };
    const mockLogin = context => context.route(mockTarget.origin + '/WebUntis/**', async route => route.fulfill({
        contentType: 'text/html',
        body: (await route.request().allHeaders()).cookie?.includes('fixture=session')
            ? '<button>Abmelden</button>' : `<!doctype html><meta charset="utf-8">
                <input type="text" id="unrelated">
                <form>
                    <label>Benutzername <input id="username" type="text"></label>
                    <label>Passwort <input id="password" type="password" autofocus></label>
                    <button type="submit">Login</button>
                </form>
                <script>
                    document.querySelector('form').onsubmit = event => {
                        event.preventDefault();
                        if (document.getElementById('username').value === 'Testperson'
                            && document.getElementById('password').value === 'Synthetisch-Ä🔐') {
                            document.cookie = 'fixture=session; Secure; Path=/';
                            document.body.innerHTML = '<button>Abmelden</button>';
                        }
                    };
                </script>`,
    }));

    try {
        const firstContext = await browser.newContext();
        await mockLogin(firstContext);
        const login = await firstContext.newPage();
        await login.goto(mockTarget.loginUrl);
        const passwordField = login.getByLabel('Passwort');
        await passwordField.focus();
        assert.equal(await loginAction(login, { origin: 'https://other.invalid' }, privateKey, { type: 'text', encrypted }), false);
        assert.equal(await passwordField.inputValue(), '');
        assert.equal(await loginAction(login, mockTarget, privateKey, { type: 'text', encrypted }), true);
        assert.equal(await passwordField.inputValue(), 'Beispiel-Ä!');
        assert.equal(await loginAction(login, { origin: 'https://other.invalid' }, privateKey, credentials), false);
        assert.equal(await loginAction(login, mockTarget, privateKey, credentials), true);
        await login.getByRole('button', { name: 'Abmelden' }).waitFor({ timeout: 3000 });
        await rememberOnlineSession(firstContext, mockTarget, sessionFile);
        await firstContext.close();

        const nextContext = await browser.newContext();
        await mockLogin(nextContext);
        assert.equal(await connectToWebUntis(nextContext, mockTarget, false), null);
        await restoreOnlineSession(nextContext, sessionFile);
        assert.ok(await connectToWebUntis(nextContext, mockTarget, false));
    } finally {
        await browser.close();
        await rm(directory, { recursive: true, force: true });
    }
});

test.each(['direktes Feld', 'nachgeladener Dialog'])('saves and confirms only Lehrstoff in the block (%s)', async (editor) => {
    const { chromium } = loadPlaywright();
    const browser = await chromium.launch({ channel: 'chrome', headless: true });
    const context = await browser.newContext();
    const page = await context.newPage();
    const target = { ...mockTarget, periods: [...mockTarget.periods, secondPeriod] };
    const lessonPath = '/timetable/my-teacher/lessonDetails/42/7/2/2027-01-12T08:40:00/2027-01-12T10:25:00/true';
    const dialogEditor = editor === 'nachgeladener Dialog';
    const state = { arrowPresses: 0, submitted: [], homeworkEdits: 0, text: 'Alter synthetischer Text', rejectWrite: false };

    await context.route('**/*', async (route) => {
        const url = new URL(route.request().url());
        if (url.origin !== mockTarget.origin) return route.abort();
        if (url.pathname === '/timetable/my-teacher') return route.fulfill({
            contentType: 'text/html',
            body: `<!doctype html>
                <button data-testid="date-picker-with-arrows-next">Weiter</button>
                <span data-testid="date-picker-with-arrows-date-text">04. 01. - 10. 01. 2027</span>
                <button data-testid="timetable-grid-card-42-43" hidden>Stunde</button>
                <script>
                    const button = document.querySelector('[data-testid="timetable-grid-card-42-43"]');
                    document.querySelector('[data-testid="date-picker-with-arrows-next"]').onclick = async () => {
                        document.querySelector('span').textContent = '11. 01. - 17. 01. 2027';
                        await fetch('/WebUntis/api/rest/view/v1/timetable/entries?start=2027-01-11&end=2027-01-17&timetableType=MY_TIMETABLE');
                        button.hidden = false;
                    };
                    button.onclick = () => { location.href = ${JSON.stringify(lessonPath)}; };
                </script>`,
        });
        if (url.pathname === '/WebUntis/api/rest/view/v1/timetable/entries') {
            state.arrowPresses++;
            return route.fulfill({ json: entriesFor(combinedEntry) });
        }
        if (url.pathname === lessonPath) return route.fulfill({
            contentType: 'text/html', body: '<iframe id="wu-page-iframe" src="/WebUntis/embedded.do"></iframe>',
        });
        if (url.pathname === '/WebUntis/embedded.do') return route.fulfill({
            contentType: 'text/html',
            body: `<!doctype html>
                ${dialogEditor ? `
                    <section class="lesson-topic-section">
                        <div>Lehrstoff
                            <button id="open-topic" aria-label="Bearbeiten" hidden></button>
                        </div>
                        <div class="lesson-topic-content"></div>
                    </section>
                    <div id="topic-dialog" role="dialog" aria-label="Lehrstoff" hidden>
                        <input type="search" aria-label="Vorlage suchen">
                        <form id="lessonTopicForm"><textarea name="topic" id="topic"></textarea></form>
                        <button id="save-topic" aria-label="Speichern"></button>
                    </div>
                ` : `
                    <section>
                        <label for="topic">Lehrstoff</label><textarea id="topic"></textarea>
                        <button id="save-topic">Speichern</button>
                    </section>
                `}
                <section class="homework-section">
                    <label for="notes">Hausaufgaben</label><textarea id="notes">Bleibt bestehen</textarea>
                    <button id="open-homework" aria-label="Bearbeiten"></button>
                </section>
                <script>
                    document.getElementById('topic').value = ${JSON.stringify(state.text)};
                    document.getElementById('open-homework').onclick = () => fetch('/unexpected-homework-edit', { method: 'PUT' });
                    const openTopic = document.getElementById('open-topic');
                    const topicDialog = document.getElementById('topic-dialog');
                    if (openTopic) {
                        openTopic.onclick = () => { topicDialog.hidden = false; };
                        setTimeout(() => { openTopic.hidden = false; }, 250);
                    }
                    document.getElementById('save-topic').onclick = async (event) => {
                        const button = event.currentTarget;
                        await fetch('/topic', { method: 'PUT', body: document.getElementById('topic').value });
                        if (topicDialog) topicDialog.hidden = true;
                        else button.hidden = true;
                    };
                </script>`,
        });
        if (url.pathname === '/unexpected-homework-edit') {
            state.homeworkEdits++;
            return route.fulfill({ status: 204 });
        }
        if (url.pathname === '/topic' && route.request().method() === 'PUT') {
            const text = route.request().postData();
            state.submitted.push(text);
            if (state.rejectWrite) return route.fulfill({ status: 500, body: '' });
            state.text = text;
            return route.fulfill({ status: 204 });
        }
        return route.abort();
    });

    try {
        assert.equal(await transferTopic(page, target, true), 1);
        assert.deepEqual(state.submitted, []);
        assert.equal(state.arrowPresses, 1);
        await transferTopic(page, target);
        await transferTopic(page, target);
        assert.deepEqual(state.submitted, [mockTarget.text]);
        assert.equal(state.homeworkEdits, 0);
        assert.equal(await page.frameLocator('#wu-page-iframe').getByLabel('Hausaufgaben').inputValue(), 'Bleibt bestehen');

        state.rejectWrite = true;
        await assert.rejects(transferTopic(page, { ...target, text: 'Anderer Text' }), /nicht bestätigt/);
        assert.equal(state.text, mockTarget.text);
        state.rejectWrite = false;
        await transferTopic(page, { ...target, text: 'Anderer Text' });
        assert.equal(state.text, 'Anderer Text');
    } finally {
        await browser.close();
    }
}, 15_000);
