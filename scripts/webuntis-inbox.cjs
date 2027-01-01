function inboxItems(payload) {
    if (!Array.isArray(payload?.incomingMessages) || !Array.isArray(payload?.readConfirmationMessages)) {
        throw new Error('Unrecognized WebUntis inbox response.');
    }

    const items = new Map();
    for (const entry of [...payload.incomingMessages, ...payload.readConfirmationMessages]) {
        const id = typeof entry?.id === 'string' || Number.isSafeInteger(entry?.id) ? String(entry.id) : '';
        const sentAt = entry?.sentDateTime;
        if (!id || id.length > 128 || typeof sentAt !== 'string'
            || !/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}(?::\d{2}(?:\.\d{1,9})?)?(?:Z|[+-]\d{2}:?\d{2})?$/.test(sentAt)) {
            throw new Error('Unrecognized WebUntis message metadata.');
        }

        items.set(id, {
            id,
            sent_at: sentAt,
            subject: typeof entry.subject === 'string' ? entry.subject.slice(0, 1000).trim() : '',
            sender: typeof entry.sender?.displayName === 'string' ? entry.sender.displayName.slice(0, 512).trim() : '',
        });
    }
    return [...items.values()];
}

async function readWebUntisInbox(page, origin) {
    const route = new URL('/messages/inbox', origin);
    const checkedAt = new Date().toISOString();
    const [response] = await Promise.all([
        page.waitForResponse(candidate => {
            const url = new URL(candidate.url());
            return url.origin === origin && candidate.request().method() === 'GET'
                && ['/WebUntis/api/rest/view/v1/messages', '/api/rest/view/v1/messages'].includes(url.pathname)
                && !url.searchParams.has('searchText');
        }, { timeout: 20_000 }),
        page.goto(route.href, { waitUntil: 'domcontentloaded', timeout: 18_000 }),
    ]);

    if (!response.ok() || new URL(page.url()).origin !== origin || new URL(page.url()).pathname !== route.pathname
        || !String(response.headers()['content-type']).includes('application/json')) {
        throw new Error('WebUntis inbox is not available.');
    }
    const body = await response.body();
    if (body.length > 12 * 1024 * 1024) throw new Error('WebUntis inbox response is too large.');

    return { checked_at: checkedAt, items: inboxItems(JSON.parse(body.toString('utf8'))) };
}

module.exports = { readWebUntisInbox };
