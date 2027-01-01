const { spawn } = require('node:child_process')
const { randomUUID } = require('node:crypto')
const { existsSync, readFileSync, rmSync, writeFileSync } = require('node:fs')
const { createServer, request } = require('node:http')
const { isAbsolute, join } = require('node:path')
const { setTimeout: delay } = require('node:timers/promises')
const { chromium } = require('playwright')
const { bodyQueries, loadMatchedContents, parentMailRequest, readParentMail } = require('./outlook-parent-mail.cjs')

const outlookUrl = 'https://outlook.cloud.microsoft/mail/0/inbox/'
const outlookHosts = new Set(['outlook.cloud.microsoft', 'outlook.office.com', 'outlook.office365.com'])
const accountButtonSelector = '#O365_MainLink_Me, #mectrl_headerPicture, [data-automationid="O365_MainLink_Me"]'
const currentAccountSelector = '#mectrl_currentAccount_secondary, #mectrl_currentAccount_primary, #O365_MeFlexPane_UserEmail, [data-automationid="currentAccountEmail"]'
const listSelector = '#MailList, [aria-label="Message list"], [aria-label="Nachrichtenliste"], [data-testid="mail-list"]'
const subjectSelector = '[data-subject], [data-testid="message-subject"], [data-testid="mail-list-item-subject"], [data-automationid="message-subject"], [id$="_subject"], [id$="-subject"]'
const loginPromptSelector = 'input[name="loginfmt"], input[type="password"], #tilesHolder, #idDiv_SAOTCS_Proofs, #idDiv_SAOTCAS_Title, #KmsiCheckboxField, input[name="otc"], input[name="SoftwareOathCode"]'
const deadlineMs = 32_000

function readDeadline(scope) {
    return scope?.names?.length || scope?.announcementParents?.length || scope?.includeContent ? 78_000 : deadlineMs
}

function parseReceived(value) {
    const german = /(?:^|\D)(\d{1,2})\.(\d{1,2})\.(\d{4})(?:,?\s+(\d{1,2}):(\d{2})(?::(\d{2}))?)?/.exec(value)
    if (german) {
        const [, day, month, year, hour = 0, minute = 0, second = 0] = german
        return new Date(+year, +month - 1, +day, +hour, +minute, +second).getTime()
    }
    return Date.parse(value)
}

function latestSubjects(messages) {
    const unique = new Map()
    for (const { id, subject, received } of messages) {
        if (typeof subject !== 'string' || typeof received !== 'string') return null
        const timestamp = parseReceived(received)
        if (!Number.isFinite(timestamp)) return null
        const key = id || Symbol()
        if (!unique.has(key) || unique.get(key).timestamp < timestamp) unique.set(key, { subject, timestamp })
    }
    return [...unique.values()]
        .sort((left, right) => right.timestamp - left.timestamp)
        .slice(0, 5)
        .map(({ subject }) => subject.trim().slice(0, 1024))
}

function inboxRoots(payload) {
    const body = payload?.Body ?? payload
    const entries = Array.isArray(body?.ResponseMessages?.Items) ? body.ResponseMessages.Items : [body]
    return entries.filter((entry) => entry && entry.ResponseClass !== 'Error').map((entry) => entry.RootFolder ?? entry)
}

function inboxItems(root) {
    const items = root.Items ?? root.Conversations?.Conversation ?? root.Conversations
    if (Array.isArray(items)) return items
    return root.TotalItemsInView === 0 || root.TotalConversationsInView === 0 ? [] : null
}

function folderId(folder) {
    return typeof folder === 'string' ? folder : folder?.Id
}

function isInboxFolder(folder, inboxFolder) {
    return typeof folder === 'string' && (folder.toLowerCase() === 'inbox' || folder === inboxFolder)
}

function readInboxResponse(payload, view = null) {
    const roots = inboxRoots(payload)
    const messages = []
    for (const root of roots) {
        const items = inboxItems(root)
        if (!items || (view && (!items.length || items.some((item) => item.InferenceClassification !== view)))) return null
        for (const item of items) {
            messages.push({
                id: item.ItemId?.Id ?? item.ConversationId?.Id,
                subject: item.Subject ?? item.ConversationTopic,
                received: item.DateTimeReceived ?? item.LastDeliveryTime ?? item.LastDeliveryOrRenewTime,
            })
        }
    }
    return roots.length && latestSubjects(messages) !== null ? messages : null
}

function readStartup(payload) {
    const config = payload?.owaUserConfig?.Body ?? payload?.owaUserConfig
    const preferences = payload?.messageParams?.Body ?? payload?.messageParams
    const session = config?.SessionSettings
    const email = String(session?.PrimarySmtpAddress ?? session?.UserEmailAddress ?? '').trim().toLowerCase()
    const loginName = normalizeLoginName(session?.UserPrincipalName) ?? normalizeLoginName(session?.LogonEmailAddress)
    const order = preferences?.SortResults ?? []
    const response = payload?.findMailFolderItem ?? payload?.findMailFolderConversation ?? payload?.findConversation
    const inbox = isNewestFirst(order[0]) ? response : null
    const inboxIndex = session?.DefaultFolderNames?.findIndex?.((name) => /^(?:Inbox|Posteingang)$/i.test(name)) ?? -1
    const root = inboxRoots(response)[0]
    const inboxFolder = folderId(session?.DefaultFolderIds?.[inboxIndex])
        ?? folderId(root?.FolderId)
        ?? folderId(root?.Items?.[0]?.ParentFolderId)

    return { email, loginName, inbox, inboxFolder, focused: preferences?.IsFocusedInboxOn === true }
}

function isNewestFirst(sort) {
    return /(?:DateTimeReceived|LastDeliveryTime|LastDeliveryOrRenewTime|ReceivedOrRenewTime)$/i.test(sort?.Path?.FieldURI ?? '')
        && sort?.Order === 'Descending'
}

function watchInbox(page) {
    const state = { batches: [], email: '', loginName: null, startup: null, startupRequest: null, mailboxRequest: null }
    const watchResponse = async (response) => {
        const url = new URL(response.url())
        if (!outlookHosts.has(url.hostname) || !response.ok()) return

        const request = response.request()
        const action = url.searchParams.get('action') ?? request.headers().action
        if (url.pathname.toLowerCase().endsWith('/startupdata.ashx') || action === 'StartupData') {
            state.startupRequest = { url, request }
            state.startup = response.json().then(readStartup).catch(() => null)
            return
        }
        try {
            if (action === 'GetOwaUserConfiguration') {
                state.startupRequest ??= { url, request }
                const payload = await response.json()
                const options = payload.Body?.SessionSettings ?? payload.Body?.OwaUserConfiguration?.SessionSettings
                state.email = String(options?.PrimarySmtpAddress ?? options?.UserEmailAddress ?? '').trim().toLowerCase()
                state.loginName = normalizeLoginName(options?.UserPrincipalName) ?? normalizeLoginName(options?.LogonEmailAddress)
                return
            }
            if (!['FindItem', 'FindConversation'].includes(action)) return

            const queryText = request.headers()['x-owa-urlpostdata'] ?? request.postData() ?? ''
            const envelope = JSON.parse(queryText.startsWith('%') ? decodeURIComponent(queryText) : queryText)
            const query = envelope.Body
            if (/^\/(?:owa\/)?service\.svc$/i.test(url.pathname) && envelope.Header) {
                state.mailboxRequest = { url, request, header: envelope.Header }
            }
            const folder = query?.ParentFolderId ?? query?.ParentFolderIds?.[0] ?? query?.FolderId
            const order = query?.SortOrder ?? []
            if (!Array.isArray(order)) return
            if (!isNewestFirst(order[0])) return
            if ((query?.Paging?.Offset ?? query?.IndexedPageItemView?.Offset ?? 0) !== 0 || query?.Restriction || query?.QueryString || (query?.ViewFilter && query.ViewFilter !== 'All')) return

            const view = query.FocusedViewFilter === 0 ? 'Focused' : query.FocusedViewFilter === 1 ? 'Other' : null
            state.batches.push({ response, folder: folderId(folder), view })
        } catch {
            // The rendered inbox remains available when Outlook changes its response format.
        }
    }
    page.on('response', watchResponse)
    state.stop = () => page.off('response', watchResponse)
    return state
}

async function confirmAccount(page, state, email) {
    if (state.email) return state.email === email

    const accountButton = page.locator(accountButtonSelector).filter({ visible: true }).first()
    await accountButton.click({ timeout: 5000 })
    try {
        const currentAccount = page.locator(currentAccountSelector).filter({ visible: true })
        await currentAccount.first().waitFor({ timeout: 3000 })
        const labels = await currentAccount.allTextContents()
        return labels.some((label) => label.trim().toLowerCase() === email)
    } catch {
        return false
    } finally {
        await page.keyboard.press('Escape')
    }
}

async function readList(list) {
    return list.locator('[role="option"], [data-convid], [data-item-id]').evaluateAll((rows, selector) => {
        return rows.filter((row) => row.getClientRects().length && !rows.some((parent) => parent !== row && parent.contains(row)))
            .map((row) => {
                const subject = row.matches(selector) ? row : row.querySelector(selector)
                const time = row.querySelector('time, [data-received], [data-testid="message-received"], [data-automationid="received-time"]')
                return {
                    id: row.getAttribute('data-item-id') ?? row.getAttribute('data-convid') ?? row.id,
                    subject: subject?.getAttribute('data-subject') ?? subject?.getAttribute('title') ?? subject?.textContent,
                    received: time?.getAttribute('datetime') ?? time?.getAttribute('data-received') ?? time?.getAttribute('title') ?? time?.textContent,
                }
            })
    }, subjectSelector)
}

async function tabMessages(page, list, state, view = null, startupResponse = null, allowRenderedRows = true) {
    const initialMessages = readInboxResponse(startupResponse)
    if (initialMessages) return initialMessages

    const empty = page.getByText(/^(?:This folder is empty|No messages|Your inbox is empty|Dieser Ordner ist leer|Keine Nachrichten|Ihr Posteingang ist leer)[.!]?$/i).first()
    await list.locator('[role="option"], [data-convid], [data-item-id]').first().or(empty)
        .first().waitFor({ state: 'visible', timeout: 4500 }).catch(() => {})

    for (const { response, folder, view: requestedView } of [...state.batches].reverse()) {
        if (view && requestedView && requestedView !== view) continue
        const payload = await response.json().catch(() => null)
        if (!isInboxFolder(folder, state.inboxFolder)
            && !inboxRoots(payload).some((root) => isInboxFolder(folderId(root.FolderId), state.inboxFolder))) continue
        const messages = readInboxResponse(payload, requestedView ? null : view)
        if (messages) return messages
    }
    if (!allowRenderedRows) return null
    const rows = await readList(list)
    if (!rows.length) return await empty.isVisible() ? [] : null
    return latestSubjects(rows) === null ? null : rows
}

async function collectInbox(page, state, email) {
    const list = page.locator(listSelector).filter({ visible: true }).first()
    await list.waitFor({ timeout: 12_000 })
    const startup = await state.startup
    if (startup) {
        if (startup.email) {
            state.loginName = startup.loginName ?? (startup.email === state.email ? state.loginName : null)
            state.email = startup.email
        }
        state.inboxFolder = startup.inboxFolder
    }
    if (!await confirmAccount(page, state, email).catch(() => false)) return { status: 'account_unverified' }

    const focused = page.getByRole('tab').filter({ has: page.getByText(/^(?:Focused|Relevant)$/i), visible: true }).first()
    const other = page.getByRole('tab').filter({ has: page.getByText(/^(?:Other|Sonstige)$/i), visible: true }).first()
    if (startup?.focused) {
        await other.waitFor({ timeout: 5000 }).catch(() => {})
    }
    const tabs = await focused.isVisible() && await other.isVisible() ? [focused, other] : []
    if (tabs.length === 0) {
        if (startup?.focused) return { status: 'unsupported', detail: 'inbox_tabs_missing' }
        const messages = await tabMessages(page, list, state, null, startup?.inbox)
        return messages ? { status: 'ready', subjects: latestSubjects(messages) } : { status: 'unsupported', detail: 'inbox_rows_missing' }
    }

    const active = await other.getAttribute('aria-selected') === 'true' ? other : focused
    const firstView = active === focused ? 'Focused' : 'Other'
    const first = await tabMessages(page, list, state, firstView, firstView === 'Focused' ? startup?.inbox : null)
    if (!first) return { status: 'unsupported', detail: 'first_inbox_view_missing' }

    const firstRow = await list.locator('[role="option"], [data-convid], [data-item-id]').first()
        .elementHandle({ timeout: 350 }).catch(() => null)
    const firstLabel = await firstRow?.textContent()
    const next = active === focused ? other : focused
    await next.click()
    let rowsChanged = firstRow === null
    if (firstRow) {
        rowsChanged = await page.waitForFunction(({ row, label }) => {
            return !row.isConnected || !row.getClientRects().length || row.textContent !== label
        }, { row: firstRow, label: firstLabel }, { timeout: 3500 }).then(() => true, () => false)
    }
    const secondView = next === focused ? 'Focused' : 'Other'
    const second = await tabMessages(page, list, state, secondView, secondView === 'Focused' ? startup?.inbox : null, rowsChanged)
    await active.click()
    if (!second) return { status: 'unsupported', detail: 'second_inbox_view_missing' }
    const subjects = latestSubjects([...first, ...second])
    return subjects ? { status: 'ready', subjects } : { status: 'unsupported', detail: 'inbox_timestamps_missing' }
}

async function collectParentMail(page, state, email, scope, stopAt) {
    await page.locator(listSelector).filter({ visible: true }).first().waitFor({ timeout: 12_000 })
    const startup = await state.startup
    if (startup?.email) {
        state.email = startup.email
        state.loginName = startup.loginName
    }
    if (!await confirmAccount(page, state, email).catch(() => false)) return { status: 'account_unverified' }

    const exchange = state.mailboxRequest ?? state.startupRequest
    const inbox = startup?.inboxFolder
    if (!exchange || exchange.url.origin !== new URL(page.url()).origin) {
        return { status: 'unsupported', detail: 'inbox_request_missing' }
    }

    const url = new URL(state.mailboxRequest ? exchange.url.pathname : '/owa/service.svc', exchange.url.origin)
    url.searchParams.set('action', 'FindItem')
    const allowed = /^(?:authorization|x-owa-(?:canary|sessionid|clientid|clientbuildversion|correlationid|culture)|x-req-source)$/i
    const headers = Object.fromEntries(Object.entries(await exchange.request.allHeaders()).filter(([name]) => allowed.test(name)))
    headers.action = 'FindItem'
    headers['content-type'] = 'application/json; charset=utf-8'
    headers.origin = url.origin
    if (!headers['x-owa-canary']) {
        const canary = (await page.context().cookies(url.href)).find((cookie) => cookie.name.toLowerCase() === 'x-owa-canary')
        if (canary) headers['x-owa-canary'] = canary.value
    }

    const header = exchange.header ?? { __type: 'JsonRequestHeaders:#Exchange', RequestServerVersion: 'Exchange2016' }
    const send = async (action, data) => {
        if (Date.now() >= stopAt) throw new Error('Inbox read expired')
        url.searchParams.set('action', action)
        const response = await page.context().request.post(url.href, { headers: { ...headers, action }, data, maxRedirects: 0, timeout: 7000 })
        try {
            return response.ok() ? await response.json() : { httpStatus: response.status() }
        } finally {
            await response.dispose()
        }
    }

    const fetchPage = (offset, query) => {
        const data = parentMailRequest(header, inbox, offset, query)
        if (scope.checkOnly) {
            data.Body.Paging.MaxEntriesReturned = 1
            data.Body.ItemShape.AdditionalProperties = []
        }
        return send('FindItem', data)
    }

    if (scope.checkOnly) {
        const payload = await fetchPage(0)
        const entry = payload?.Body?.ResponseMessages?.Items?.[0] ?? payload?.Body
        return { status: entry?.ResponseClass === 'Success' && entry.RootFolder ? 'ready' : 'unsupported' }
    }

    const queries = bodyQueries(scope.names ?? [])
    if (!queries.length && !scope.includeContent) return readParentMail(fetchPage, scope)

    const result = await readParentMail(fetchPage, scope, { includeIds: true })
    if (result.status !== 'ready') return result
    const messages = new Map(result.messages.map((message) => [message.id, message]))
    for (const query of queries) {
        const found = await readParentMail((offset) => fetchPage(offset, query), scope, { bodySearch: true, includeIds: true })
        if (found.status !== 'ready') return found
        for (const message of found.messages) {
            if (!messages.has(message.id)) messages.set(message.id, message)
        }
    }
    if (scope.announcementParents?.length) {
        const query = 'subject:"Entschuldigung" OR subject:"Attest" OR body:"Entschuldigung" OR body:"entschuldigen" OR body:"abwesend" OR body:"fehlt" OR body:"krank"';
        const found = await readParentMail((offset) => fetchPage(offset, query), { ...scope, parents: scope.announcementParents },
            { bodySearch: true, includeIds: true, restrictSenders: true });
        if (found.status !== 'ready') return found;
        for (const message of found.messages) {
            if (!messages.has(message.id)) messages.set(message.id, message);
        }
    }
    const ordered = [...messages.values()].sort((a, b) => b.received.localeCompare(a.received))
    return scope.includeContent ? loadMatchedContents(send, header, ordered) : { status: 'ready', messages: ordered }
}

async function openProfile(profile, { headless, channel = 'msedge' }) {
    return chromium.launchPersistentContext(profile, {
        channel, headless, chromiumSandbox: true, timeout: 8000, acceptDownloads: false,
        viewport: { width: 1400, height: 980 },
        args: ['--disable-sync'],
        ignoreDefaultArgs: ['--password-store=basic', '--use-mock-keychain'],
    })
}

function accountChoiceMarker(profile) {
    return join(profile, 'schooltool-use-chrome')
}

function chosenBrowser(profile) {
    return existsSync(accountChoiceMarker(profile))
        ? { directory: join(profile, 'schooltool-chrome-profile'), channel: 'chrome' }
        : { directory: profile, channel: 'msedge' }
}

async function selectLoginBrowser(profile, email) {
    const saved = chosenBrowser(profile)
    if (saved.channel === 'chrome') return saved

    // Let Outlook identify the mailbox before displaying the sign-in window.
    const context = await openProfile(saved.directory, { headless: true, channel: saved.channel })
    try {
        const page = context.pages()[0] ?? await context.newPage()
        const startup = page.waitForResponse((response) => {
            const url = new URL(response.url())
            return outlookHosts.has(url.hostname) && response.ok()
                && (url.pathname.toLowerCase().endsWith('/startupdata.ashx') || url.searchParams.get('action') === 'StartupData')
        }, { timeout: 7000 }).then((response) => response.json()).then(readStartup).catch(() => null)
        await page.goto(outlookUrl, { waitUntil: 'commit', timeout: 7000 })
        const current = await startup
        if (current?.email && current.email !== email) {
            return { directory: join(profile, 'schooltool-chrome-profile'), channel: 'chrome' }
        }
        return saved
    } finally {
        await context.close().catch(() => {})
    }
}

function browserError(error) {
    return /ProcessSingleton|SingletonLock|opening in existing browser session|profile.*(?:in use|already running)/i.test(error.message)
        ? 'busy'
        : 'unavailable'
}

function controlFile(profile) {
    return join(profile, 'schooltool-outlook-window.json')
}

function normalizeLoginName(value) {
    const name = typeof value === 'string' ? value.trim() : ''
    return name.length <= 254 && /^[^\s@]+@[^\s@]+\.[^\s@]+$/.test(name) ? name : null
}

function readLoginNameRecord(profile, email) {
    try {
        const saved = JSON.parse(readFileSync(join(profile, 'schooltool-login-name.json'), 'utf8'))
        const loginName = normalizeLoginName(saved?.loginName)
        return saved?.email === email && loginName ? { loginName, selected: saved.selected === true } : null
    } catch {
        return null
    }
}

function rememberedLoginName(profile, email) {
    return readLoginNameRecord(profile, email)?.loginName ?? null
}

function rememberLoginFromResult(profile, email, result) {
    const { loginName, ...output } = result
    const name = normalizeLoginName(loginName)
    const saved = readLoginNameRecord(profile, email)
    if (output.status === 'ready' && name && !saved?.selected && name !== saved?.loginName) {
        try {
            writeFileSync(join(profile, 'schooltool-login-name.json'), JSON.stringify({ email, loginName: name }), { mode: 0o600 })
        } catch {
            // The mailbox result remains usable when the local sign-in hint cannot be saved.
        }
    }
    return output
}

async function prefillMicrosoftLogin(page, loginName) {
    if (!loginName) return

    const microsoft = (url) => url.protocol === 'https:' && url.hostname === 'login.microsoftonline.com'
    await page.waitForURL(microsoft, { waitUntil: 'domcontentloaded', timeout: 30_000 })
    const input = page.locator('input[name="loginfmt"]').filter({ visible: true }).first()
    await input.waitFor({ timeout: 120_000 })
    if (microsoft(new URL(page.url())) && await input.inputValue({ timeout: 2000 }) === '') {
        await input.fill(loginName, { timeout: 3000 })
    }
}

function socketAddress(profile, id) {
    return process.platform === 'win32' ? `\\\\.\\pipe\\schooltool-outlook-${id}` : join(profile, 'outlook.sock')
}

function readControl(profile) {
    try {
        const { id, token, parentMail } = JSON.parse(readFileSync(controlFile(profile), 'utf8'))
        if (/^[0-9a-f-]{36}$/.test(id) && /^[0-9a-f-]{36}$/.test(token)) return { id, token, parentMail }
    } catch (error) {
        if (error.code !== 'ENOENT' && !(error instanceof SyntaxError)) throw error
    }
    return null
}

async function serveOpenWindow(profile, email, readSubjects) {
    const control = { id: randomUUID(), token: randomUUID(), parentMail: 4 }
    let running = false
    const server = createServer(async (incoming, outgoing) => {
        if (incoming.method !== 'POST' || !['/subjects', '/parent-mail'].includes(incoming.url)
            || incoming.headers.authorization !== `Bearer ${control.token}`
            || incoming.headers['x-schooltool-outlook-mailbox'] !== encodeURIComponent(email)) {
            outgoing.writeHead(403).end()
            return
        }

        let result = { status: 'busy' }
        if (!running) {
            running = true
            try {
                let scope
                if (incoming.url === '/parent-mail') {
                    let body = ''
                    for await (const chunk of incoming.setEncoding('utf8')) {
                        body += chunk
                        if (body.length > 1_000_000) throw new Error('Outlook request too large')
                    }
                    scope = JSON.parse(body)
                    if (!validParentScope(scope)) throw new Error('Invalid Outlook date range')
                }
                result = await readSubjects(scope)
            } catch {
                result = { status: 'unavailable' }
            } finally {
                running = false
            }
        }
        outgoing.writeHead(200, { 'Content-Type': 'application/json', 'Cache-Control': 'no-store' }).end(JSON.stringify(result))
    })

    const stop = () => {
        server.close()
        server.closeIdleConnections()
        if (readControl(profile)?.id === control.id) rmSync(controlFile(profile), { force: true })
    }

    try {
        await new Promise((resolve, reject) => {
            server.once('error', reject)
            server.listen(socketAddress(profile, control.id), resolve)
        })
        writeFileSync(controlFile(profile), JSON.stringify(control), { mode: 0o600 })
        return stop
    } catch (error) {
        stop()
        throw error
    }
}

async function readFromOpenWindow(profile, email, scope) {
    const control = readControl(profile)
    if (!control) return null
    if ((scope?.checkOnly || scope?.names?.length || scope?.announcementParents?.length || scope?.includeContent) && control.parentMail !== 4) {
        return { status: 'restart_required' }
    }

    return new Promise((resolve) => {
        const call = request({
            socketPath: socketAddress(profile, control.id), path: scope ? '/parent-mail' : '/subjects', method: 'POST',
            headers: {
                Authorization: `Bearer ${control.token}`,
                'X-Schooltool-Outlook-Mailbox': encodeURIComponent(email),
            },
            timeout: readDeadline(scope) + 3500,
        }, (response) => {
            if (response.statusCode !== 200) {
                response.resume()
                const status = response.statusCode === 403
                    ? (scope && !control.parentMail ? 'restart_required' : 'account_unverified')
                    : 'busy'
                resolve({ status })
                return
            }
            let body = ''
            response.setEncoding('utf8')
            response.on('data', (chunk) => { body += chunk })
            response.on('end', () => {
                try { resolve(JSON.parse(body)) } catch { resolve({ status: 'unavailable' }) }
            })
            response.on('error', () => resolve({ status: 'unavailable' }))
        })
        call.on('timeout', () => {
            resolve({ status: 'timeout' })
            call.destroy()
        })
        call.on('error', (error) => resolve(['ENOENT', 'ECONNREFUSED'].includes(error.code) ? null : { status: 'busy' }))
        call.end(scope ? JSON.stringify(scope) : undefined)
    })
}

async function runLoginWindow() {
    process.once('message', async ({ profile, email }) => {
        let context
        let stopServing
        try {
            const browser = await selectLoginBrowser(profile, email)
            context = await openProfile(browser.directory, { headless: false, channel: browser.channel })
            const page = context.pages()[0] ?? await context.newPage()
            const closed = new Promise((resolve) => context.once('close', resolve))
            prefillMicrosoftLogin(page, rememberedLoginName(profile, email)).catch(() => {})
            await page.goto(outlookUrl, { waitUntil: 'commit', timeout: 14_000 })
            stopServing = await serveOpenWindow(profile, email, async (scope) => {
                const loginPage = context.pages().find((tab) => tab !== page && isLoginPage(new URL(tab.url())))
                const signInPage = loginPage ?? page
                if (isLoginPage(new URL(signInPage.url()))) {
                    const status = await waitForOutlookSignIn(signInPage)
                    if (status !== 'ready') return { status }
                }

                const inboxAlreadyOpen = !page.isClosed() && isOutlookInbox(new URL(page.url()))
                const readPage = inboxAlreadyOpen ? page : await context.newPage()
                try {
                    return await readSubjectsFromPage(readPage, email, scope)
                } finally {
                    if (!inboxAlreadyOpen) await readPage.close().catch(() => {})
                }
            })
            if (browser.channel === 'chrome') writeFileSync(accountChoiceMarker(profile), '', { mode: 0o600 })
            process.send?.({ status: 'opened' })
            await closed
        } catch (error) {
            if (process.connected) process.send({ status: browserError(error) })
        } finally {
            await context?.close().catch(() => {})
            stopServing?.()
            if (process.connected) process.disconnect()
        }
    })
}

async function startLogin(profile, email) {
    return new Promise((resolve) => {
        const worker = spawn(process.execPath, [__filename, 'login-window'], {
            detached: true, windowsHide: true, stdio: ['ignore', 'ignore', 'ignore', 'ipc'],
        })
        const timer = setTimeout(() => {
            worker.kill()
            resolve({ status: 'timeout' })
        }, 39_000)
        const finish = (result) => {
            clearTimeout(timer)
            if (worker.connected) worker.disconnect()
            worker.unref()
            resolve(result)
        }
        worker.once('message', finish)
        worker.once('error', () => finish({ status: 'unavailable' }))
        worker.once('exit', () => finish({ status: 'unavailable' }))
        worker.send({ profile, email }, (error) => { if (error) finish({ status: 'unavailable' }) })
    })
}

function isLoginPage(url) {
    return url.protocol === 'https:' && (!outlookHosts.has(url.hostname) || /\/owa\/auth\//i.test(url.pathname))
}

function isOutlookInbox(url) {
    return url.protocol === 'https:' && outlookHosts.has(url.hostname) && /^\/mail(?:\/\d+)?(?:\/inbox)?\/?$/i.test(url.pathname)
}

async function hasOutlookLoginPrompt(page) {
    return isLoginPage(new URL(page.url())) && await page.locator(loginPromptSelector)
        .filter({ visible: true }).first().isVisible().catch(() => false)
}

async function waitForOutlookSignIn(page) {
    const until = Date.now() + 12_000
    let visibleSince = null
    while (!page.isClosed() && Date.now() < until) {
        if (isOutlookInbox(new URL(page.url()))) return 'ready'
        if (await hasOutlookLoginPrompt(page)) {
            visibleSince ??= Date.now()
            if (Date.now() - visibleSince >= 600) return 'login_required'
        } else {
            visibleSince = null
        }
        await delay(200)
    }
    return 'timeout'
}

async function readSubjectsFromPage(page, email, scope) {
    const state = watchInbox(page)
    const deadline = readDeadline(scope)
    const stopAt = Date.now() + (scope?.includeContent ? deadline - 8000 : deadline)
    let timer
    try {
        const result = await Promise.race([
            (async () => {
                const options = { waitUntil: 'domcontentloaded', timeout: 14_000 }
                if (isOutlookInbox(new URL(page.url()))) await page.reload(options)
                else await page.goto(outlookUrl, options)
                if (isLoginPage(new URL(page.url()))) {
                    const status = await waitForOutlookSignIn(page)
                    if (status !== 'ready') return { status }
                }
                const inbox = scope
                    ? await collectParentMail(page, state, email, scope, stopAt)
                    : await collectInbox(page, state, email)
                if (isLoginPage(new URL(page.url()))) {
                    const status = await waitForOutlookSignIn(page)
                    return { status: status === 'ready' ? 'timeout' : status }
                }
                return inbox
            })(),
            new Promise((resolve) => { timer = setTimeout(() => resolve({ status: 'timeout' }), deadline) }),
        ])
        return result.status === 'ready' && state.email === email && state.loginName
            ? { ...result, loginName: state.loginName }
            : result
    } catch {
        if (isLoginPage(new URL(page.url()))) {
            const status = await waitForOutlookSignIn(page)
            if (status !== 'ready') return { status }
        }
        return { status: 'unsupported', detail: 'inbox_page_error' }
    } finally {
        state.stop()
        clearTimeout(timer)
    }
}

async function loadSubjects(profile, email, scope) {
    const interactive = scope && !scope.checkOnly
    if (!existsSync(profile) && !interactive) return { status: 'login_required' }

    const openResult = await readFromOpenWindow(profile, email, scope)
    if (openResult) {
        return interactive && openResult.status === 'login_required'
            ? { status: 'opened' }
            : rememberLoginFromResult(profile, email, openResult)
    }

    let context
    try {
        const browser = chosenBrowser(profile)
        context = await openProfile(browser.directory, { headless: true, channel: browser.channel })
    } catch (error) {
        return { status: browserError(error) }
    }
    let result
    try {
        const page = context.pages()[0] ?? await context.newPage()
        result = rememberLoginFromResult(profile, email, await readSubjectsFromPage(page, email, scope))
    } finally {
        await context.close().catch(() => {})
    }
    if (interactive && result.status === 'login_required') {
        return (await startLogin(profile, email)).status === 'opened' ? { status: 'opened' } : result
    }
    return result
}

async function main() {
    const action = process.argv[2]
    if (action === 'login-window') return runLoginWindow()

    const input = JSON.parse(readFileSync(0, 'utf8'))
    if (action === 'subjects-all') {
        const { accounts } = input
        if (!Array.isArray(accounts) || accounts.length > 3 || !accounts.every(validBrowserAccount)) {
            return { status: 'unavailable' }
        }
        return { results: await readAccountsTogether(accounts) }
    }
    if (action === 'parent-mail-all') {
        const { accounts, parents, names, until, includeContent, announcementParents } = input
        if (!Array.isArray(accounts) || accounts.length > 3
            || !accounts.every((account) => validBrowserAccount(account) && validParentScope({ since: account.since, until, parents, names, announcementParents }))) {
            return { status: 'unavailable' }
        }
        return { results: await readAccountsTogether(accounts, (profile, email, since) => loadSubjects(profile, email, { since, until, parents, names, includeContent, announcementParents })) }
    }
    if (action === 'check-all') {
        const { accounts } = input
        if (!Array.isArray(accounts) || accounts.length > 3 || !accounts.every(validBrowserAccount)) return { status: 'unavailable' }
        const scope = { checkOnly: true, parents: [], since: '2000-01-01T00:00:00.000Z', until: new Date().toISOString() }
        return { results: await readAccountsTogether(accounts, (profile, email) => loadSubjects(profile, email, scope)) }
    }

    if (!['connect', 'subjects'].includes(action) || !validBrowserAccount(input)) return { status: 'unavailable' }
    const { email, profile } = input
    return action === 'connect' ? startLogin(profile, email) : loadSubjects(profile, email)
}

function validBrowserAccount(account) {
    return typeof account?.profile === 'string' && isAbsolute(account.profile)
        && /^[^\s@]+@(?:cdgym\.at|bildung\.gv\.at)$/.test(account.email)
}

function validParentScope(scope) {
    return Array.isArray(scope?.parents) && scope.parents.every((address) => typeof address === 'string')
        && (scope.names === undefined || (Array.isArray(scope.names) && scope.names.every((name) => typeof name === 'string' && name.length <= 255)))
        && (scope.announcementParents === undefined || (Array.isArray(scope.announcementParents) && scope.announcementParents.every((address) => typeof address === 'string')))
        && (scope.includeContent === undefined || typeof scope.includeContent === 'boolean')
        && typeof scope.since === 'string' && typeof scope.until === 'string' && Date.parse(scope.since) < Date.parse(scope.until)
}

async function readAccountsTogether(accounts, readAccount = loadSubjects) {
    return Promise.all(accounts.map(async ({ slot, profile, email, since }) => {
        try {
            return { slot, ...await readAccount(profile, email, since) }
        } catch {
            return { slot, status: 'unavailable' }
        }
    }))
}

if (require.main === module) {
    main().then((result) => {
        if (result) process.stdout.write(JSON.stringify(result))
    }).catch(() => process.stdout.write(JSON.stringify({ status: 'unavailable' })))
}

module.exports = {
    browserError, collectInbox, isOutlookInbox, latestSubjects, prefillMicrosoftLogin, readAccountsTogether, readFromOpenWindow, readInboxResponse,
    readStartup, readSubjectsFromPage, rememberLoginFromResult, rememberedLoginName, selectLoginBrowser, serveOpenWindow,
    waitForOutlookSignIn,
}
