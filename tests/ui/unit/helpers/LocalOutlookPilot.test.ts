// @vitest-environment node
import { mkdtempSync, realpathSync, rmSync, writeFileSync } from 'node:fs'
import { createRequire } from 'node:module'
import { tmpdir } from 'node:os'
import { dirname, join } from 'node:path'
import { expect, it } from 'vitest'

const require = createRequire(import.meta.url)
const {
    browserError, isOutlookInbox, latestSubjects, readAccountsTogether, readFromOpenWindow, readInboxResponse,
    readStartup, rememberLoginFromResult, rememberedLoginName, serveOpenWindow,
} = require('../../../../scripts/local-outlook-pilot.cjs')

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
    const stop = await serveOpenWindow(profile, mailbox, async () => {
        readCount++
        return { status: 'ready', subjects }
    })
    try {
        expect(await readFromOpenWindow(profile, 'another@example.test')).toEqual({ status: 'account_unverified' })
        expect(await readFromOpenWindow(profile, mailbox)).toEqual({ status: 'ready', subjects })
        expect(readCount).toBe(1)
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
