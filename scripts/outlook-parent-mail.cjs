const receivedField = 'DateTimeReceived'
const pageSize = 100

function field(FieldURI) {
    return { __type: 'PropertyUri:#Exchange', FieldURI }
}

function parentMailRequest(header, inboxFolder, offset, query = '') {
    return {
        __type: 'FindItemJsonRequest:#Exchange',
        Header: header,
        Body: {
            __type: 'FindItemRequest:#Exchange',
            Traversal: 'Shallow',
            ParentFolderIds: [inboxFolder
                ? { __type: 'FolderId:#Exchange', Id: inboxFolder }
                : { __type: 'DistinguishedFolderId:#Exchange', Id: 'inbox' }],
            ItemShape: {
                __type: 'ItemResponseShape:#Exchange',
                BaseShape: 'IdOnly',
                AdditionalProperties: [receivedField, 'Subject', 'From'].map(field),
            },
            Paging: { __type: 'IndexedPageView:#Exchange', BasePoint: 'Beginning', Offset: offset, MaxEntriesReturned: pageSize },
            SortOrder: [{ __type: 'SortResults:#Exchange', Order: 'Descending', Path: field(receivedField) }],
            ViewFilter: 'All',
            ...(query ? { QueryString: { __type: 'QueryStringType:#Exchange', Value: query } } : {}),
        },
    }
}

function normalizeText(text) {
    return text.normalize('NFC').toLocaleLowerCase('de')
}

function namePattern(names) {
    const terms = names.map((name) => normalizeText(name).replace(/[.*+?^${}()|[\]\\]/g, '\\$&'))
    return terms.length ? new RegExp(`(?:^|[^\\p{L}\\p{N}])(?:${terms.join('|')})(?=$|[^\\p{L}\\p{N}])`, 'u') : null
}

function bodyQueries(names) {
    const safeNames = names.map((name) => name.replace(/[^\p{L}\p{M}\p{N} .'-]/gu, ' ').trim()).filter(Boolean)
    const chunks = []
    for (let index = 0; index < safeNames.length; index += 12) {
        chunks.push(safeNames.slice(index, index + 12).map((name) => `body:"${name}"`).join(' OR '))
    }
    return chunks
}

function getMailItems(header, ids, includeContent, includeDetails = true) {
    const properties = includeContent ? ['Body', 'IsRead'] : ['IsRead'];
    if (includeContent && includeDetails) properties.push('DateTimeSent', 'HasAttachments', 'Attachments');
    return {
        __type: 'GetItemJsonRequest:#Exchange',
        Header: header,
        Body: {
            __type: 'GetItemRequest:#Exchange',
            ItemIds: ids.map((Id) => ({ __type: 'ItemId:#Exchange', Id })),
            ItemShape: {
                __type: 'ItemResponseShape:#Exchange',
                BaseShape: 'IdOnly',
                BodyType: 'Text',
                AdditionalProperties: properties.map(field),
            },
        },
    }
}

function markMailRead(header, items) {
    return {
        __type: 'UpdateItemJsonRequest:#Exchange',
        Header: header,
        Body: {
            __type: 'UpdateItemRequest:#Exchange',
            ConflictResolution: 'AutoResolve',
            MessageDisposition: 'SaveOnly',
            SuppressReadReceipts: true,
            ItemChanges: items.map((item) => ({
                __type: 'ItemChange:#Exchange',
                ItemId: { __type: 'ItemId:#Exchange', Id: item.Id, ChangeKey: item.ChangeKey },
                Updates: [{
                    __type: 'SetItemField:#Exchange',
                    Path: field('IsRead'),
                    Item: { __type: 'Message:#Exchange', IsRead: true },
                }],
            })),
        },
    }
}

function readMailItems(payload) {
    const responses = payload?.Body?.ResponseMessages?.Items
    const entries = Array.isArray(responses) ? responses : [payload?.Body]
    return new Map(entries.filter((entry) => entry?.ResponseClass === 'Success' && Array.isArray(entry.Items))
        .flatMap((entry) => entry.Items)
        .filter((item) => typeof item?.ItemId?.Id === 'string').map((item) => [item.ItemId.Id, item]))
}

async function loadMailAttachments(send, header, item) {
    if (item.HasAttachments === false) return [];
    if (!Array.isArray(item.Attachments)) return undefined;
    const attachments = item.Attachments.filter((entry) => entry?.IsInline !== true).flatMap((entry, index) => {
        if (typeof entry?.Name !== 'string' || entry.Name.trim() === '') return [];
        return [{
            id: entry.AttachmentId?.Id ?? `${index}:${entry.Name}`,
            name: entry.Name,
            size: Number.isSafeInteger(entry.Size) && entry.Size >= 0 ? entry.Size : null,
            fetch: typeof entry.AttachmentId?.Id === 'string' && !/ItemAttachment|ReferenceAttachment/.test(entry.__type ?? ''),
        }];
    });
    for (const attachment of attachments) {
        if (attachment.fetch && (attachment.size === null || attachment.size <= 8_000_000)) {
            const response = await send('GetAttachment', {
                __type: 'GetAttachmentJsonRequest:#Exchange',
                Header: header,
                Body: {
                    __type: 'GetAttachmentRequest:#Exchange',
                    AttachmentIds: [{ __type: 'AttachmentId:#Exchange', Id: attachment.id }],
                },
            }).catch(() => null);
            const result = response?.Body?.ResponseMessages?.Items?.[0] ?? response?.Body;
            const file = result?.ResponseClass === 'Success' ? result.Attachments?.[0] : null;
            if (typeof file?.Content === 'string' && file.Content.length <= 11_200_000
                && (!file.AttachmentId?.Id || file.AttachmentId.Id === attachment.id)) {
                attachment.content = file.Content;
            }
        }
        delete attachment.fetch;
    }
    return attachments;
}

async function loadMatchedContents(send, header, messages) {
    const completed = []
    let readUnverified = 0
    for (let index = 0; index < messages.length; index += 15) {
        const batch = messages.slice(index, index + 15)
        const ids = batch.map(({ id }) => id)
        const payload = await send('GetItem', getMailItems(header, ids, true)).catch(() => null)
        const items = readMailItems(payload)
        const missingIds = ids.filter((id) => !items.has(id));
        if (missingIds.length) {
            const fallback = await send('GetItem', getMailItems(header, missingIds, true, false)).catch(() => null);
            for (const [id, item] of readMailItems(fallback)) items.set(id, item);
        }
        const unread = []
        const withContent = []
        for (const message of batch) {
            const item = items.get(message.id)
            const content = typeof item?.Body === 'string' ? item.Body : item?.Body?.Value
            if (typeof content !== 'string') continue
            withContent.push({ message, item, content })
            if (item.IsRead !== true) unread.push(item.ItemId)
        }
        if (unread.length) {
            await send('UpdateItem', markMailRead(header, unread)).catch(() => null)
            const verificationIds = unread.map(({ Id }) => Id)
            const response = await send('GetItem', getMailItems(header, verificationIds, false)).catch(() => null)
            const verified = readMailItems(response)
            readUnverified += verificationIds.filter((id) => verified.get(id)?.IsRead !== true).length
        }
        for (const { message, item, content } of withContent) {
            const attachments = await loadMailAttachments(send, header, item);
            const sentAt = Date.parse(item.DateTimeSent);
            completed.push({
                ...message,
                content,
                ...(Number.isFinite(sentAt) ? { sent_at: new Date(sentAt).toISOString() } : {}),
                ...(attachments === undefined ? {} : { attachments }),
            });
        }
        if (items.size !== batch.length || completed.length !== index + batch.length) break
    }
    return {
        status: completed.length === messages.length && readUnverified === 0 ? 'ready' : 'partial',
        messages: completed,
        read_unverified: readUnverified,
    }
}

async function readParentMail(fetchPage, { since, until, parents, names = [] }, { bodySearch = false, includeIds = false, restrictSenders = false } = {}) {
    const addresses = new Set(parents)
    const inSubject = namePattern(names)
    const messages = []
    const seen = new Set()
    const start = Date.parse(since)
    const end = Date.parse(until)
    let previousTime = Infinity
    let boundaryId
    let total
    let offset = 0
    for (;;) {
        const payload = await fetchPage(offset)
        const responses = payload?.Body?.ResponseMessages?.Items
        const entry = Array.isArray(responses) ? responses[0] : payload?.Body
        const folder = entry?.RootFolder
        if (entry?.ResponseClass !== 'Success' || !folder) {
            const code = entry?.ResponseCode
            const detail = Number.isInteger(payload?.httpStatus) ? `inbox_http_${payload.httpStatus}`
                : typeof code === 'string' && /^Error[A-Za-z]+$/.test(code) ? code
                : 'inbox_page_missing'
            return { status: 'unsupported', detail }
        }
        const items = folder.Items ?? (folder.TotalItemsInView === 0 ? [] : null)
        if (!Array.isArray(items)) return { status: 'unsupported', detail: 'inbox_items_missing' }
        if (items.length && items.every((item) => !item?.From)) return { status: 'unsupported', detail: 'inbox_sender_missing' }
        total ??= folder.TotalItemsInView
        if (total !== folder.TotalItemsInView) return { status: 'unsupported', detail: 'inbox_total_changed' }

        if (boundaryId && items[0]?.ItemId?.Id !== boundaryId) {
            return { status: 'unsupported', detail: 'inbox_paging_changed' }
        }
        const newItems = boundaryId ? items.slice(1) : items
        for (const item of newItems) {
            const id = item?.ItemId?.Id
            const received = item?.DateTimeReceived
            const time = Date.parse(received)
            if (typeof id !== 'string' || !id || !Number.isFinite(time) || time > previousTime || seen.has(id)) {
                return { status: 'unsupported', detail: 'inbox_items_outside_page' }
            }
            previousTime = time
            seen.add(id)

            const from = item.From?.Mailbox ?? item.From
            const sender = typeof from?.EmailAddress === 'string' ? from.EmailAddress.trim().toLowerCase() : ''
            const subject = typeof item.Subject === 'string' ? item.Subject : ''
            const matches = restrictSenders ? addresses.has(sender) : (bodySearch || addresses.has(sender) || inSubject?.test(normalizeText(subject)));
            if (time >= start && time < end && matches) {
                messages.push({
                    ...(includeIds ? { id, match: bodySearch ? 'body' : 'metadata' } : {}),
                    sender,
                    subject,
                    received: new Date(time).toISOString(),
                })
            }
        }

        if (previousTime < start) return { status: 'ready', messages }
        if (folder.IncludesLastItemInRange === true) {
            if (Number.isInteger(folder.TotalItemsInView) && seen.size !== folder.TotalItemsInView) {
                return { status: 'unsupported', detail: 'inbox_total_changed' }
            }
            return { status: 'ready', messages }
        }
        if (folder.IncludesLastItemInRange !== false || items.length < 2 || folder.IndexedPagingOffset !== offset + items.length) {
            return { status: 'unsupported', detail: 'inbox_paging_incomplete' }
        }
        boundaryId = items.at(-1).ItemId.Id
        offset = folder.IndexedPagingOffset - 1
    }
}

module.exports = { bodyQueries, loadMatchedContents, parentMailRequest, readParentMail }
