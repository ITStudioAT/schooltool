import { describe, expect, it, vi } from 'vitest'
import absenceReport from '../../../../scripts/webuntis-absence-report.cjs'
import reportDownload from '../../../../scripts/local-webuntis-download.cjs'
import messages from '../../../../scripts/webuntis-inbox.cjs'
import absenceDecisions from '../../../../scripts/webuntis-absence-decisions.cjs'

const origin = 'https://school.example.test'
const requestUrl = new URL('/WebUntis/reports.do?name=AbsenceList&format=csv&klasseOrStudentgroupId=42', origin)
const referer = `${origin}/WebUntis/embedded.do`
const currentCsv = Buffer.from('Klasse;Status\nMusterklasse;offen\n')

it('allows exactly the selected WebUntis interval and submitted decision values', () => {
    const url = new URL('/WebUntis/excusedlg.do?request.preventCache=123', origin)
    const dialog = { id: '42', selection: '73' }
    const form = {
        'excuse.excuseDate': '',
        'excuse.status': '1',
        absenceReason: '21',
        'excuse.number': '',
        'excuse.text': '',
        absenceText: 'Synthetische Notiz',
        _csrf: 'test',
    }
    const body = new URLSearchParams({ absenceId: dialog.id, selId: dialog.selection, 'request.preventCache': '123', change: 'change', ...form })
    const isAllowed = (values: URLSearchParams) => absenceDecisions.isDecisionWrite('POST', url, values, origin, dialog, form)
    expect(isAllowed(body)).toBe(true)
    for (const [field, value] of Object.entries({ absenceId: '43', selId: '74', absenceReason: '22', 'excuse.status': '2', absenceText: 'Anderer Text' })) {
        const altered = new URLSearchParams(body)
        altered.set(field, value)
        expect(isAllowed(altered)).toBe(false)
    }
    body.append('absenceId', '42')
    expect(isAllowed(body)).toBe(false)
})

it('recognizes WebUntis status abbreviations and explicit parental notifications', () => {
    expect(absenceDecisions.rowStatusIs('entsch. / 360267', 'entschuldigt')).toBe(true)
    expect(absenceDecisions.rowStatusIs('nicht entsch. / 360267', 'entschuldigt')).toBe(false)
    expect(absenceDecisions.parentNotification('Nein')).toEqual({ notified: false, at: null })
    expect(absenceDecisions.parentNotification('Ja')).toEqual({ notified: true, at: null })
    expect(absenceDecisions.parentNotification('Ja, 02.01.2027, 08:15')).toEqual({ notified: true, at: '2027-01-02T08:15' })
    expect(absenceDecisions.parentNotification('–')).toBeNull()
})

it('preserves the full WebUntis message when the same item occurs in the confirmation list', () => {
    const sentDateTime = '2027-01-01T10:00:00Z'
    const content = '<p>Vollständiger Testinhalt</p>'.repeat(100)
    const [item] = messages.inboxItems({
        incomingMessages: [{ id: 1, sentDateTime, subject: 'Test', content, contentPreview: 'Vorschau',
            attachments: [{ id: 4, name: 'Beleg.pdf', downloadUrl: '/WebUntis/attachments/4' }] }],
        readConfirmationMessages: [{ id: 1, sentDateTime, subject: 'Test', sender: { displayName: 'Ava Beispiel', className: '3A' } }],
    }, origin)

    expect(item).toMatchObject({ content, sender_class: '3A', sender: 'Ava Beispiel',
        attachments: [{ id: '4', name: 'Beleg.pdf', original_url: `${origin}/WebUntis/attachments/4` }] })
})

function jsonResponse(data: unknown) {
    return {
        ok: () => true,
        headers: () => ({ 'content-type': 'application/json' }),
        json: async () => ({ data }),
        dispose: vi.fn(),
    }
}

function csvResponse(body = currentCsv) {
    return {
        ok: () => true,
        headers: () => ({ 'content-type': 'text/csv' }),
        body: async () => body,
        dispose: vi.fn(),
    }
}

describe('WebUntis report download', () => {
    it('clears a previously selected student using the decorated all-students option', async () => {
        const selectOption = vi.fn()
        const frame = {
            locator: () => ({
                evaluate: async () => [
                    { label: '- Alle -', value: '-3', disabled: false },
                    { label: 'Testperson', value: '42', disabled: false },
                ],
                inputValue: async () => '42',
                selectOption,
            }),
        }

        await expect(absenceReport.selectAll(frame, 'studentId')).resolves.toBe('-3')
        expect(selectOption).toHaveBeenCalledWith('-3')
    })

    it('downloads the completed report identified by the current request', async () => {
        const started = jsonResponse({ finished: false, messageId: 42 })
        const status = jsonResponse({ pollingJobs: [
            { isJobFinished: true, data: { messageId: 17, reportName: 'AbsenceList_old', reportParams: 'get=old&format=csv' } },
            { isJobFinished: true, data: { messageId: 42, reportName: 'AbsenceList_new', reportParams: 'get=new&format=csv' } },
        ] })
        const file = csvResponse()
        const get = vi.fn().mockResolvedValueOnce(started).mockResolvedValueOnce(status).mockResolvedValueOnce(file)

        await expect(reportDownload.downloadAbsenceReport({ request: { get } }, { requestUrl, referer }))
            .resolves.toEqual(currentCsv)

        expect(get.mock.calls.map(([url]) => url)).toEqual([
            requestUrl.href,
            `${origin}/WebUntis/api/polling/REPORT`,
            `${origin}/WebUntis/reports.do?get=new&format=csv&msgId=42`,
        ])
        expect(get.mock.calls.every(([, options]) => options.maxRedirects === 0)).toBe(true)
        expect(file.dispose).toHaveBeenCalledOnce()
    })

    it('retrieves an immediately completed report without polling', async () => {
        const started = jsonResponse({
            finished: true, messageId: 42, reportName: 'AbsenceList_new', reportParams: 'get=new&format=csv',
        })
        const get = vi.fn().mockResolvedValueOnce(started).mockResolvedValueOnce(csvResponse())

        await expect(reportDownload.downloadAbsenceReport({ request: { get } }, { requestUrl, referer }))
            .resolves.toEqual(currentCsv)

        expect(get).toHaveBeenCalledTimes(2)
    })

    it('rejects an HTML response even if WebUntis labels it CSV', async () => {
        const get = vi.fn().mockResolvedValue(csvResponse(Buffer.from('<html>Login</html>')))

        await expect(reportDownload.downloadAbsenceReport({ request: { get } }, { requestUrl, referer }))
            .rejects.toThrow('Invalid CSV content.')
    })
})
