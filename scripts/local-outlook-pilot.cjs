const { spawn } = require('node:child_process')
const { randomUUID } = require('node:crypto')
const { existsSync, readFileSync, rmSync, writeFileSync } = require('node:fs')
const { createServer, request } = require('node:http')
const { isAbsolute, join } = require('node:path')
const { chromium } = require('playwright')

const outlookUrl = 'https://outlook.cloud.microsoft/mail/0/inbox/'
const outlookHosts = new Set(['outlook.cloud.microsoft', 'outlook.office.com', 'outlook.office365.com'])
const accountButtonSelector = '#O365_MainLink_Me, #mectrl_headerPicture, [data-automationid="O365_MainLink_Me"]'
const currentAccountSelector = '#mectrl_currentAccount_secondary, #mectrl_currentAccount_primary, #O365_MeFlexPane_UserEmail, [data-automationid="currentAccountEmail"]'
const listSelector = '#MailList, [aria-label="Message list"], [aria-label="Nachrichtenliste"], [data-testid="mail-list"]'
const subjectSelector = '[data-subject], [data-testid="message-subject"], [data-testid="mail-list-item-subject"], [data-automationid="message-subject"], [id$="_subject"], [id$="-subject"]'
const deadlineMs = 32_000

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
    const state = { batches: [], email: '', loginName: null, startup: null }
    page.on('response', async (response) => {
        const url = new URL(response.url())
        if (!outlookHosts.has(url.hostname) || !response.ok()) return

        const request = response.request()
        const action = url.searchParams.get('action') ?? request.headers().action
        if (url.pathname.toLowerCase().endsWith('/startupdata.ashx') || action === 'StartupData') {
            state.startup = response.json().then(readStartup).catch(() => null)
            return
        }
        try {
            if (action === 'GetOwaUserConfiguration') {
                const payload = await response.json()
                const options = payload.Body?.SessionSettings ?? payload.Body?.OwaUserConfiguration?.SessionSettings
                state.email = String(options?.PrimarySmtpAddress ?? options?.UserEmailAddress ?? '').trim().toLowerCase()
                state.loginName = normalizeLoginName(options?.UserPrincipalName) ?? normalizeLoginName(options?.LogonEmailAddress)
                return
            }
            if (!['FindItem', 'FindConversation'].includes(action)) return

            const queryText = request.headers()['x-owa-urlpostdata'] ?? request.postData() ?? ''
            const query = JSON.parse(queryText.startsWith('%') ? decodeURIComponent(queryText) : queryText).Body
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
    })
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

async function openProfile(profile, { headless, channel = 'msedge' }) {
    return chromium.launchPersistentContext(profile, {
        channel, headless, chromiumSandbox: true, timeout: 8000, acceptDownloads: false,
        viewport: { width: 1400, height: 980 },
        args: ['--disable-sync'],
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
        const { id, token } = JSON.parse(readFileSync(controlFile(profile), 'utf8'))
        if (/^[0-9a-f-]{36}$/.test(id) && /^[0-9a-f-]{36}$/.test(token)) return { id, token }
    } catch (error) {
        if (error.code !== 'ENOENT' && !(error instanceof SyntaxError)) throw error
    }
    return null
}

async function serveOpenWindow(profile, email, readSubjects) {
    const control = { id: randomUUID(), token: randomUUID() }
    let running = false
    const server = createServer(async (incoming, outgoing) => {
        if (incoming.method !== 'POST' || incoming.url !== '/subjects'
            || incoming.headers.authorization !== `Bearer ${control.token}`
            || incoming.headers['x-schooltool-outlook-mailbox'] !== encodeURIComponent(email)) {
            outgoing.writeHead(403).end()
            return
        }

        let result = { status: 'busy' }
        if (!running) {
            running = true
            try {
                result = await readSubjects()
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

async function readFromOpenWindow(profile, email) {
    const control = readControl(profile)
    if (!control) return null

    return new Promise((resolve) => {
        const call = request({
            socketPath: socketAddress(profile, control.id), path: '/subjects', method: 'POST',
            headers: {
                Authorization: `Bearer ${control.token}`,
                'X-Schooltool-Outlook-Mailbox': encodeURIComponent(email),
            },
            timeout: deadlineMs + 3500,
        }, (response) => {
            if (response.statusCode !== 200) {
                response.resume()
                resolve({ status: response.statusCode === 403 ? 'account_unverified' : 'busy' })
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
        call.end()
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
            stopServing = await serveOpenWindow(profile, email, async () => {
                const loginPage = context.pages().find((tab) => tab !== page && isLoginPage(new URL(tab.url())))
                if (loginPage || isLoginPage(new URL(page.url()))) return { status: 'login_required' }

                const inboxAlreadyOpen = !page.isClosed() && isOutlookInbox(new URL(page.url()))
                const readPage = inboxAlreadyOpen ? page : await context.newPage()
                try {
                    return await readSubjectsFromPage(readPage, email)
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

async function readSubjectsFromPage(page, email) {
    const state = watchInbox(page)
    let timer
    try {
        const result = await Promise.race([
            (async () => {
                const options = { waitUntil: 'domcontentloaded', timeout: 14_000 }
                if (isOutlookInbox(new URL(page.url()))) await page.reload(options)
                else await page.goto(outlookUrl, options)
                if (isLoginPage(new URL(page.url()))) return { status: 'login_required' }
                const inbox = await collectInbox(page, state, email)
                return isLoginPage(new URL(page.url())) ? { status: 'login_required' } : inbox
            })(),
            page.waitForURL(isLoginPage, { waitUntil: 'commit', timeout: 0 }).then(() => ({ status: 'login_required' })),
            new Promise((resolve) => { timer = setTimeout(() => resolve({ status: 'timeout' }), deadlineMs) }),
        ])
        return result.status === 'ready' && state.email === email && state.loginName
            ? { ...result, loginName: state.loginName }
            : result
    } catch {
        const signInVisible = await page.locator('#tilesHolder, input[name="loginfmt"], input[name="passwd"]')
            .filter({ visible: true }).first().isVisible().catch(() => false)
        return isLoginPage(new URL(page.url())) || signInVisible
            ? { status: 'login_required' }
            : { status: 'unsupported', detail: 'inbox_page_error' }
    } finally {
        clearTimeout(timer)
    }
}

async function loadSubjects(profile, email) {
    if (!existsSync(profile)) return { status: 'login_required' }

    const openResult = await readFromOpenWindow(profile, email)
    if (openResult) return rememberLoginFromResult(profile, email, openResult)

    let context
    try {
        const browser = chosenBrowser(profile)
        context = await openProfile(browser.directory, { headless: true, channel: browser.channel })
    } catch (error) {
        return { status: browserError(error) }
    }
    try {
        const page = context.pages()[0] ?? await context.newPage()
        return rememberLoginFromResult(profile, email, await readSubjectsFromPage(page, email))
    } finally {
        await context.close().catch(() => {})
    }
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

    if (!['connect', 'subjects'].includes(action) || !validBrowserAccount(input)) return { status: 'unavailable' }
    const { email, profile } = input
    return action === 'connect' ? startLogin(profile, email) : loadSubjects(profile, email)
}

function validBrowserAccount(account) {
    return typeof account?.profile === 'string' && isAbsolute(account.profile)
        && /^[^\s@]+@(?:cdgym\.at|bildung\.gv\.at)$/.test(account.email)
}

async function readAccountsTogether(accounts, readAccount = loadSubjects) {
    return Promise.all(accounts.map(async ({ slot, profile, email }) => {
        try {
            return { slot, ...await readAccount(profile, email) }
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
}
