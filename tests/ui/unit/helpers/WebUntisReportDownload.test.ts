import { describe, expect, it, vi } from 'vitest'
import reportDownload from '../../../../scripts/local-webuntis-download.cjs'

const origin = 'https://school.example.test'
const requestUrl = new URL('/WebUntis/reports.do?name=AbsenceList&format=csv&klasseOrStudentgroupId=42', origin)
const referer = `${origin}/WebUntis/embedded.do`
const currentCsv = Buffer.from('Klasse;Status\nMusterklasse;offen\n')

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
