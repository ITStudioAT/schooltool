// @vitest-environment node
import { mkdtempSync, realpathSync, rmSync, writeFileSync } from 'node:fs'
import { createRequire } from 'node:module'
import { tmpdir } from 'node:os'
import { dirname, join } from 'node:path'
import { expect, it } from 'vitest'

const require = createRequire(import.meta.url)
const {
    browserError, isOutlookInbox, latestSubjects, readAccountsTogether, readFromOpenWindow, readInboxResponse,
    readStartup, rememberLoginFromResult, rememberedLoginName, serveOpenWindow, waitForOutlookSignIn,
} = require('../../../../scripts/local-outlook-pilot.cjs')
const { bodyQueries, loadMatchedContents, parentMailRequest, readParentMail } = require('../../../../scripts/outlook-parent-mail.cjs')

const parentMailScope = {
    parents: ['parent@example.test'],
    since: '2026-12-19T23:00:00.000Z',
    until: '2027-01-01T10:00:00.000Z',
}

function inboxPage(items: object[], offset: number, done: boolean, total = 3) {
    return { Body: { ResponseMessages: { Items: [{ ResponseClass: 'Success', RootFolder: {
        Items: items, TotalItemsInView: total, IndexedPagingOffset: offset, IncludesLastItemInRange: done,
    } }] } } }
}

function inboxMessage(id: string, address: string, date: string) {
    return {
        ItemId: { Id: id },
        Subject: 'Synthetic subject',
        DateTimeReceived: date,
        From: { Mailbox: { EmailAddress: address } },
        Body: 'Do not include the message body',
    }
}

it('pages through the Inbox and returns only matching parent message metadata', async () => {
    const offsets: number[] = []
    const first = inboxPage([
        inboxMessage('1', 'parent@example.test', '2026-12-31T12:00:00.000Z'),
        inboxMessage('2', 'unrelated@example.test', '2026-12-30T12:00:00.000Z'),
    ], 2, false)
    const second = inboxPage([
        inboxMessage('2', 'unrelated@example.test', '2026-12-30T12:00:00.000Z'),
        inboxMessage('3', ' PARENT@EXAMPLE.TEST ', parentMailScope.since),
    ], 3, true)
    const result = await readParentMail(async (offset: number) => {
        offsets.push(offset)
        return offset === 0 ? first : second
    }, parentMailScope)

    expect(offsets).toEqual([0, 1])
    expect(result).toEqual({ status: 'ready', messages: [
        { sender: 'parent@example.test', subject: 'Synthetic subject', received: '2026-12-31T12:00:00.000Z' },
        { sender: 'parent@example.test', subject: 'Synthetic subject', received: parentMailScope.since },
    ] })
    const query = parentMailRequest({}, 'inbox-id', 2).Body
    expect(query.Paging.Offset).toBe(2)
    expect(query.ItemShape.AdditionalProperties.map(({ FieldURI }: { FieldURI: string }) => FieldURI))
        .toEqual(['DateTimeReceived', 'Subject', 'From'])
})

it('rejects repeated Inbox pages and leaves newer messages for the next run', async () => {
    const message = inboxMessage('1', 'parent@example.test', parentMailScope.since)
    const second = inboxMessage('2', 'parent@example.test', parentMailScope.since)
    const repeated = await readParentMail(async () => inboxPage([message, second], 2, false, 3), parentMailScope)
    expect(repeated).toMatchObject({ status: 'unsupported' })
    const outside = await readParentMail(async () => inboxPage([
        inboxMessage('1', 'parent@example.test', parentMailScope.until),
    ], 1, true, 1), parentMailScope)
    expect(outside).toEqual({ status: 'ready', messages: [] })
    expect(await readParentMail(async () => inboxPage([], 0, true, 0), parentMailScope)).toEqual({ status: 'ready', messages: [] })
})

it('stops paging after reaching older messages in the descending inbox', async () => {
    let pages = 0
    const result = await readParentMail(async () => {
        pages++
        return inboxPage([
            inboxMessage('1', 'parent@example.test', parentMailScope.since),
            inboxMessage('2', 'parent@example.test', '2026-12-19T13:00:00.000Z'),
        ], 2, false, 500)
    }, parentMailScope)
    expect(pages).toBe(1)
    expect(result).toEqual({ status: 'ready', messages: [
        { sender: 'parent@example.test', subject: 'Synthetic subject', received: parentMailScope.since },
    ] })
})

it('matches individual names in the subject and asks Outlook to search the message body separately', async () => {
    const scope = { ...parentMailScope, parents: [], names: ['Ava', 'Beispiel'] }
    const data = inboxPage([
        { ...inboxMessage('1', 'visitor@example.test', '2026-12-30T12:00:00.000Z'), Subject: 'Fehlzeit Ava' },
        { ...inboxMessage('2', 'visitor@example.test', '2026-12-29T12:00:00.000Z'), Subject: 'Beispielstadt' },
    ], 2, true, 2)
    const metadata = await readParentMail(async () => data, scope, { includeIds: true })
    expect(metadata.messages.map(({ id }: { id: string }) => id)).toEqual(['1'])
    const [query] = bodyQueries(scope.names)
    expect(parentMailRequest({}, 'inbox-id', 0, query).Body.QueryString.Value).toBe('body:"Ava" OR body:"Beispiel"')
    const indexed = await readParentMail(async () => inboxPage([
        inboxMessage('3', 'visitor@example.test', '2026-12-28T12:00:00.000Z'),
    ], 1, true, 1), scope, { includeIds: true, bodySearch: true })
    expect(indexed.messages[0]).toMatchObject({ id: '3', match: 'body', subject: 'Synthetic subject' })
    expect(indexed.messages[0]).not.toHaveProperty('Body')
})

it('retrieves full matching bodies and verifies that unread emails were marked without receipts', async () => {
    const calls: string[] = []
    const id = 'synthetic-mail-id'
    const content = 'Vollständiger Inhalt '.repeat(60)
    const messageResponse = (isRead: boolean, body?: string) => ({
        Body: { ResponseMessages: { Items: [{ ResponseClass: 'Success', Items: [{
            ItemId: { Id: id, ChangeKey: 'synthetic-change-key' },
            IsRead: isRead,
            ...(body === undefined ? {} : {
                Body: { BodyType: 'Text', Value: body },
                DateTimeSent: '2026-12-19T13:00:00Z',
                Attachments: [{ __type: 'FileAttachment:#Exchange', AttachmentId: { Id: 'attachment-id' }, Name: 'Beleg.pdf', Size: 4 }],
            }),
        }] }] } },
    })
    const result = await loadMatchedContents(async (action: string, request: any) => {
        calls.push(action)
        if (action === 'UpdateItem') {
            expect(request.Body.SuppressReadReceipts).toBe(true)
            expect(request.Body.ItemChanges[0].ItemId.Id).toBe(id)
            expect(request.Body.ItemChanges[0].Updates[0].Item.IsRead).toBe(true)
            return {}
        }
        if (action === 'GetAttachment') {
            expect(request.Body.AttachmentIds[0].Id).toBe('attachment-id')
            return { Body: { ResponseMessages: { Items: [{ ResponseClass: 'Success', Attachments: [{
                AttachmentId: { Id: 'attachment-id' }, Content: 'dGVzdA==',
            }] }] } } }
        }
        const properties = request.Body.ItemShape.AdditionalProperties.map(({ FieldURI }: { FieldURI: string }) => FieldURI)
        return properties.includes('Body') ? messageResponse(false, content) : messageResponse(true)
    }, {}, [{ id, sender: 'parent@example.test', subject: 'Synthetic' }])

    expect(calls).toEqual(['GetItem', 'UpdateItem', 'GetItem', 'GetAttachment'])
    expect(result).toMatchObject({ status: 'ready', read_unverified: 0, messages: [{
        id, content, sent_at: '2026-12-19T13:00:00.000Z',
        attachments: [{ id: 'attachment-id', name: 'Beleg.pdf', content: 'dGVzdA==' }],
    }] })
})

it('starts every mailbox before waiting and keeps failures scoped to their mailbox', async () => {
    const accounts = [
        { slot: 1, profile: 'first', email: 'first@example.test' },
        { slot: 3, profile: 'last', email: 'last@example.test' },
    ]
    const started: string[] = []
    let finish!: () => void
    const wait = new Promise<void>((resolve) => { finish = resolve })
    const results = readAccountsTogether(accounts, async (profile: string) => {
        started.push(profile)
        await wait
        if (profile === 'last') throw new Error('Synthetic error')
        return { status: 'ready', subjects: ['Synthetic subject'] }
    })
    expect(started).toEqual(['first', 'last'])
    finish()
    expect(await results).toEqual([
        { slot: 1, status: 'ready', subjects: ['Synthetic subject'] },
        { slot: 3, status: 'unavailable' },
    ])
})

it('reuses the open window only for its configured mailbox', async () => {
    const root = realpathSync(tmpdir())
    const profile = mkdtempSync(join(root, 'outlook-window-'))
    const mailbox = 'teacher@example.test'
    const subjects = ['Synthetic subject']
    let readCount = 0
    const stop = await serveOpenWindow(profile, mailbox, async (scope?: object) => {
        readCount++
        return scope ? { status: 'ready', messages: [], scope } : { status: 'ready', subjects }
    })
    try {
        expect(await readFromOpenWindow(profile, 'another@example.test')).toEqual({ status: 'account_unverified' })
        expect(await readFromOpenWindow(profile, mailbox)).toEqual({ status: 'ready', subjects })
        expect(await readFromOpenWindow(profile, mailbox, parentMailScope)).toEqual({ status: 'ready', messages: [], scope: parentMailScope })
        expect(readCount).toBe(2)
    } finally {
        stop()
        if (dirname(realpathSync(profile)) === root) rmSync(profile, { recursive: true, force: true })
    }
})

it('identifies an Edge profile already open from a previous login window', () => {
    expect(browserError(new Error('Opening in existing browser session.'))).toBe('busy')
})

it('reuses the signed-in inbox tab and excludes authentication and message routes', () => {
    expect(isOutlookInbox(new URL('https://outlook.cloud.microsoft/mail/0/inbox/'))).toBe(true)
    expect(isOutlookInbox(new URL('https://outlook.office.com/mail/0/'))).toBe(true)
    expect(isOutlookInbox(new URL('https://login.microsoftonline.com/common/oauth2/authorize'))).toBe(false)
    expect(isOutlookInbox(new URL('https://outlook.cloud.microsoft/mail/0/inbox/id/message'))).toBe(false)
})

it('uses the mailbox address and newest-first inbox data from Outlook startup', () => {
    const inbox = { Body: { ResponseMessages: { Items: [{ RootFolder: { Items: [{
        ParentFolderId: { Id: 'synthetic-inbox' },
    }] } }] } } }
    const config = {
        owaUserConfig: { Body: { SessionSettings: {
            UserEmailAddress: 'Mailbox@Example.test', UserPrincipalName: 'mfa-login@example.test',
        } } },
        findMailFolderItem: inbox,
        messageParams: { IsFocusedInboxOn: true, SortResults: [
            { Path: { FieldURI: 'item:ReceivedOrRenewTime' }, Order: 'Descending' },
        ] },
    }
    expect(readStartup(config)).toEqual({
        email: 'mailbox@example.test', loginName: 'mfa-login@example.test', inbox, inboxFolder: 'synthetic-inbox', focused: true,
    })

    config.messageParams.SortResults[0].Order = 'Ascending'
    expect(readStartup(config).inbox).toBeNull()
})

it('remembers the confirmed sign-in name only in its mailbox profile and keeps it out of the result', () => {
    const root = realpathSync(tmpdir())
    const profile = mkdtempSync(join(root, 'outlook-login-name-'))
    const email = 'mailbox@example.test'
    const loginName = 'school-login@example.test'

    try {
        rememberLoginFromResult(profile, email, { status: 'account_unverified', loginName })
        expect(rememberedLoginName(profile, email)).toBeNull()

        expect(rememberLoginFromResult(profile, email, { status: 'ready', loginName, subjects: [] }))
            .toEqual({ status: 'ready', subjects: [] })
        expect(rememberedLoginName(profile, email)).toBe(loginName)
        expect(rememberedLoginName(profile, 'another@example.test')).toBeNull()

        const selected = 'my-selection@example.test'
        writeFileSync(join(profile, 'schooltool-login-name.json'), JSON.stringify({ email, loginName: selected, selected: true }))
        rememberLoginFromResult(profile, email, { status: 'ready', loginName, subjects: [] })
        expect(rememberedLoginName(profile, email)).toBe(selected)
    } finally {
        if (dirname(realpathSync(profile)) === root) rmSync(profile, { recursive: true, force: true })
    }
})

it('extracts only subject and receipt metadata from the Outlook list response', () => {
    expect(readInboxResponse({
        Body: { ResponseMessages: { Items: [{ RootFolder: { Items: [{
            ItemId: { Id: 'message-1' },
            Subject: 'Synthetic subject',
            DateTimeReceived: '2026-01-03T11:00:00Z',
            InferenceClassification: 'Other',
            Body: 'Mailbox body stays out of the result',
        }] } }] } },
    }, 'Other')).toEqual([{ id: 'message-1', subject: 'Synthetic subject', received: '2026-01-03T11:00:00Z' }])
})

it('reads grouped inbox rows and resolves the inbox folder even without message rows', () => {
    const inbox = { Body: { ResponseMessages: { Items: [{
        ResponseClass: 'Success',
        Conversations: [{
            ConversationId: { Id: 'thread-1' },
            ConversationTopic: 'Synthetic conversation',
            LastDeliveryTime: '2026-01-03T12:00:00Z',
        }],
    }] } } }
    const startup = readStartup({
        owaUserConfig: { Body: { SessionSettings: {
            UserEmailAddress: 'mailbox@example.test',
            DefaultFolderNames: ['Entwürfe', 'Posteingang'],
            DefaultFolderIds: [{ Id: 'synthetic-drafts' }, { Id: 'synthetic-inbox' }],
        } } },
        messageParams: { IsFocusedInboxOn: true, SortResults: [
            { Path: { FieldURI: 'conversation:LastDeliveryOrRenewTime' }, Order: 'Descending' },
        ] },
        findMailFolderItem: inbox,
    })

    expect(startup.inboxFolder).toBe('synthetic-inbox')
    expect(readInboxResponse(startup.inbox)).toEqual([
        { id: 'thread-1', subject: 'Synthetic conversation', received: '2026-01-03T12:00:00Z' },
    ])
    expect(readStartup({ findConversation: { Body: { FolderId: { Id: 'synthetic-inbox' }, Conversations: [] } } }).inboxFolder)
        .toBe('synthetic-inbox')
    expect(readInboxResponse({ Body: { TotalConversationsInView: 0 } })).toEqual([])
    expect(readInboxResponse({ Body: { ResponseClass: 'Error', TotalConversationsInView: 0 } })).toBeNull()
})

it('returns the five latest subjects while keeping distinct messages with the same subject', () => {
    const messages = [4, 8, 2, 6, 3, 5, 1, 7, 7].map((number) => ({
        id: `row-${number}`,
        subject: number === 8 || number === 7 ? 'Repeated subject' : `Synthetic ${number}`,
        received: `2026-01-0${number}T15:00:00Z`,
    }))

    expect(latestSubjects(messages)).toEqual(['Repeated subject', 'Repeated subject', 'Synthetic 6', 'Synthetic 5', 'Synthetic 4'])
    expect(latestSubjects([{ id: 'without-date', subject: 'Unknown', received: '' }])).toBeNull()
})

it('uses a saved Outlook session after Microsoft silently redirects to the inbox', async () => {
    let url = 'https://login.microsoftonline.com/common/oauth2/v2.0/authorize'
    const page = {
        isClosed: () => false,
        url: () => url,
        locator: () => ({
            filter: () => ({
                first: () => ({
                    isVisible: async () => {
                        url = 'https://outlook.cloud.microsoft/mail/0/inbox/'
                        return false
                    },
                }),
            }),
        }),
    }

    await expect(waitForOutlookSignIn(page)).resolves.toBe('ready')
})

it('requires a new Outlook login when Microsoft continues to show an interactive form', async () => {
    const page = {
        isClosed: () => false,
        url: () => 'https://login.microsoftonline.com/common/oauth2/v2.0/authorize',
        locator: () => ({ filter: () => ({ first: () => ({ isVisible: async () => true }) }) }),
    }

    await expect(waitForOutlookSignIn(page)).resolves.toBe('login_required')
})
