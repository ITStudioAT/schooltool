const { createHash } = require('node:crypto');

const overviewPath = '/WebUntis/api/rest/view/v2/classreg-overview';
const overviewTimeout = 15_000;
const dayMs = 86_400_000;

function isOverviewResponse(response, origin, suffix, method) {
    const url = new URL(response.url());
    return url.origin === origin && url.pathname === overviewPath + suffix && response.request().method() === method;
}

function dateNumber(value) {
    return Number(value.replaceAll('-', ''));
}

function clockNumber(value) {
    return Number(value.replace(':', ''));
}

function aggregate(states) {
    if (states.length === 0 || states.some(state => state === null)) return null;
    if (states.every(state => state === 'entered')) return 'entered';
    return states.some(state => state !== 'missing') ? 'partial' : 'missing';
}

function statusForDate(lesson, entries, absenceChecking, normalize, schooltoolHash) {
    const day = dateNumber(lesson.date);
    const candidates = entries.flatMap(entry => {
        if (entry.date !== day || !Array.isArray(entry.classes)) return [];
        const subject = entry.subject?.el;
        const subjectLabels = [subject?.nameShort, subject?.name].map(normalize);
        const classes = new Set(entry.classes.map(({ el }) => normalize(el?.nameShort || el?.name)));
        const grouped = Boolean(lesson.groupedSubject && subjectLabels.includes(lesson.groupedSubject));
        if ((!grouped && !subjectLabels.includes(lesson.subject))
            || classes.size !== lesson.classes.size || ![...classes].every(name => lesson.classes.has(name))) return [];

        return [{ entry, grouped }];
    });

    const topics = [];
    const topicHashes = new Set();
    const topicVariants = new Map();
    const attendances = [];
    for (const period of lesson.periods) {
        const matches = candidates.filter(({ entry }) => entry.startTime === clockNumber(period.start)
            && entry.endTime === clockNumber(period.end));
        const grouped = matches.filter(match => match.grouped);
        const best = grouped.length ? grouped : matches;
        const entry = best.length === 1 ? best[0].entry : null;
        const topic = entry?.topic;
        if (typeof topic === 'string') {
            const text = topic.replace(/[\s\p{Z}\u0085\u200B\uFEFF\u00AD]+/gu, '')
                .replace(/(?<=\p{L})[-\u2010\u2011](?=\p{L})/gu, '');
            topics.push(text ? 'entered' : 'missing');
            if (text) {
                const hash = createHash('sha256').update(text).digest('hex');
                topicHashes.add(hash);
                if (schooltoolHash && hash !== schooltoolHash) {
                    if (!topicVariants.has(hash)) topicVariants.set(hash, { text: topic.trim(), hours: [] });
                    topicVariants.get(hash).hours.push(period.hour);
                }
            }
        } else {
            topics.push(topic === null ? 'missing' : null);
        }
        if (!absenceChecking || !entry) {
            attendances.push(null);
        } else if (entry.absChecked === true) {
            attendances.push('entered');
        } else if (entry.hasAbsences) {
            attendances.push('partial');
        } else {
            attendances.push(entry.absChecked === false || entry.absChecked === null ? 'missing' : null);
        }
    }

    return {
        topic: aggregate(topics),
        attendance: aggregate(attendances),
        topicHashes: [...topicHashes],
        ...(schooltoolHash ? { topicVariants: [...topicVariants.values()] } : {}),
    };
}

function dateRanges(dates) {
    const ranges = [];
    for (const date of [...new Set(dates)].sort()) {
        const current = ranges.at(-1);
        if (!current || (Date.parse(date) - Date.parse(current.start)) / dayMs >= 28) {
            ranges.push({ start: date, end: date });
        } else {
            current.end = date;
        }
    }
    return ranges;
}

async function readCourseStatus(page, target, scopes, validateTransfer, normalize) {
    const link = page.getByRole('link', { name: 'Klassenbuch', exact: true });
    const [metaResponse, overviewResponse] = await Promise.all([
        page.waitForResponse(item => isOverviewResponse(item, target.origin, '/meta', 'GET'),
            { timeout: overviewTimeout }),
        page.waitForResponse(item => isOverviewResponse(item, target.origin, '', 'POST'),
            { timeout: overviewTimeout }),
        link.click({ timeout: overviewTimeout }),
    ]);
    if (!metaResponse.ok() || !overviewResponse.ok() || new URL(page.url()).origin !== target.origin
        || new URL(page.url()).pathname !== '/class-register-overview') {
        throw new Error('The WebUntis class-register overview is unavailable.');
    }

    const meta = await metaResponse.json();
    const currentScope = overviewResponse.request().postDataJSON();
    if (!Number.isSafeInteger(currentScope?.teacherId) || currentScope.teacherId < 1
        || !Number.isSafeInteger(meta.allowedStartDate) || !Number.isSafeInteger(meta.allowedEndDate)
        || typeof meta.absenceChecking !== 'boolean') {
        throw new Error('The WebUntis teacher or date range could not be confirmed.');
    }
    const targets = new Map();
    for (const scope of scopes) {
        for (const item of scope.dates) {
            if (!item.periods.length || dateNumber(item.date) < meta.allowedStartDate || dateNumber(item.date) > meta.allowedEndDate) continue;

            try {
                targets.set(item.id, validateTransfer({
                    title: scope.title, classes: scope.classes, date: item.date, periods: item.periods, text: '',
                }, target.loginUrl));
            } catch {
                // Incomplete course metadata leaves that date unverified.
            }
        }
    }

    const originalHeaders = await overviewResponse.request().allHeaders();
    const headers = { 'content-type': 'application/json' };
    for (const key of ['authorization', 'tenant-id', 'x-webuntis-api-school-year-id']) {
        if (originalHeaders[key]) headers[key] = originalHeaders[key];
    }

    const periods = [];
    const targetDates = [...targets.values()].map(item => item.date);
    const dates = new Set(targetDates.map(dateNumber));
    for (const dateRange of dateRanges(targetDates)) {
        const result = await page.evaluate(async ({ path, headers, teacherId, dateRange, wantedDates }) => {
            const response = await fetch(path, {
                method: 'POST', credentials: 'same-origin', redirect: 'error', headers,
                body: JSON.stringify({ teacherId, dateRange }),
                signal: AbortSignal.timeout(12_000),
            });
            if (!response.ok) throw new Error('WebUntis rejected the class-register query.');
            const data = await response.json();
            if (!Array.isArray(data.periods)) throw new Error('Invalid WebUntis class-register response.');
            const wanted = new Set(wantedDates);
            const plainTopic = topic => {
                if (typeof topic !== 'string') return topic;
                const template = document.createElement('template');
                template.innerHTML = topic.replace(/<br\s*\/?>|<\/(?:div|h[1-6]|li|p|pre|blockquote)>/gi, '\n');
                return template.content.textContent;
            };
            return data.periods.filter(period => wanted.has(period.date)).map(period => ({
                date: period.date, startTime: period.startTime, endTime: period.endTime,
                subject: period.subject, classes: period.classes, absChecked: period.absChecked,
                hasAbsences: Array.isArray(period.stAbsences) && period.stAbsences.length > 0,
                topic: plainTopic(period.topic),
            }));
        }, { path: overviewPath, headers, teacherId: currentScope.teacherId, dateRange, wantedDates: [...dates] });
        periods.push(...result);
    }

    return scopes.flatMap(scope => scope.dates).map(({ id, schooltoolHash }) => ({
        id,
        ...(targets.has(id) ? statusForDate(targets.get(id), periods, meta.absenceChecking, normalize, schooltoolHash)
            : { topic: null, attendance: null, topicHashes: [] }),
    }));
}

module.exports = { readCourseStatus, statusForDate };

