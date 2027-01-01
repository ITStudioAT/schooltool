const { setTimeout: delay } = require('node:timers/promises')

const reportName = /^(?:AbsenceList|Abwesenheitsliste)(?:(?:[\s_.-]|\d)[^\r\n]{0,180})?\.csv$/i
const maximumBytes = 10 * 1024 * 1024
const reportPath = '/WebUntis/reports.do'

function hasCsvHeaders(headers) {
    return /^(?:text|application)\/csv\b/i.test(headers['content-type'] ?? '') ||
        /filename\*?\s*=.*\.csv(?:["';\s]|$)/i.test(headers['content-disposition'] ?? '')
}

async function readReport(response) {
    const headers = response.headers()
    if (!hasCsvHeaders(headers) || Number(headers['content-length']) > maximumBytes) {
        throw new Error('Invalid CSV response.')
    }

    const csv = await response.body()
    if (!csv.length || csv.length > maximumBytes || /^\s*</.test(csv.subarray(0, 256).toString('utf8'))) {
        throw new Error('Invalid CSV content.')
    }

    return csv
}

function reportParameters(report) {
    return new URLSearchParams(typeof report.reportParams === 'string' ? report.reportParams.replace(/^[?&]+/, '') : '')
}

function downloadUrl(report, origin) {
    const parameters = reportParameters(report)
    const name = parameters.get('name') ?? report.reportName ?? ''
    const filename = /\.csv$/i.test(name) ? name : `${name}.csv`
    if (!reportName.test(filename) || parameters.get('format')?.toLowerCase() !== 'csv' || !parameters.has('get')) {
        throw new Error('Missing valid WebUntis CSV download parameters.')
    }

    if (report.messageId != null) parameters.set('msgId', String(report.messageId))
    const url = new URL(reportPath, origin)
    url.search = parameters

    return url.href
}

async function waitForReport(context, origin, started, headers) {
    const parameters = reportParameters(started)
    const messageId = started.messageId ?? parameters.get('msgId')
    const jobId = started.jobId ?? parameters.get('jobId')
    if (messageId == null && jobId == null) throw new Error('Missing WebUntis report identifier.')

    const statusUrl = new URL('/WebUntis/api/polling/REPORT', origin).href
    const deadline = Date.now() + 55_000
    while (Date.now() < deadline) {
        const status = await context.request.get(statusUrl, {
            headers, maxRedirects: 0, timeout: Math.min(8000, Math.max(1, deadline - Date.now())),
        })
        try {
            if (!status.ok()) throw new Error(`WebUntis report status HTTP ${status.status()}.`)
            const jobs = (await status.json())?.data?.pollingJobs
            const job = jobs?.find(candidate => {
                if (!candidate?.data || (!candidate.isJobFinished && !candidate.hasJobError)) return false

                const resultParams = reportParameters(candidate.data)
                return messageId != null
                    ? String(candidate.data.messageId ?? resultParams.get('msgId')) === String(messageId)
                    : String(candidate.data.jobId ?? resultParams.get('jobId')) === String(jobId)
            })
            if (job?.hasJobError || job?.data.error) throw new Error('WebUntis could not generate the absence report.')
            if (job) return job.data
        } finally {
            await status.dispose()
        }

        await delay(1500)
    }

    throw new Error('Timed out waiting for the current WebUntis absence report.')
}

async function downloadAbsenceReport(context, { requestUrl, referer }) {
    const { origin } = requestUrl
    if (requestUrl.pathname !== reportPath || new URL(referer).origin !== origin) {
        throw new Error('Unexpected WebUntis report destination.')
    }

    const headers = { accept: 'application/json, text/csv', referer }
    const response = await context.request.get(requestUrl.href, { headers, maxRedirects: 0, timeout: 15_000 })
    let started
    try {
        if (!response.ok()) throw new Error(`WebUntis report request HTTP ${response.status()}.`)
        if (hasCsvHeaders(response.headers())) return await readReport(response)

        const payload = await response.json()
        started = payload?.data
        if (!started || typeof started !== 'object' || started.error || payload.errors?.length) {
            throw new Error('WebUntis did not accept the absence report request.')
        }
    } finally {
        await response.dispose()
    }

    const report = started.finished ? started : await waitForReport(context, origin, started, headers)
    const file = await context.request.get(downloadUrl(report, origin), {
        headers: { referer }, maxRedirects: 0, timeout: 20_000,
    })
    try {
        if (!file.ok()) throw new Error(`WebUntis CSV download HTTP ${file.status()}.`)
        return await readReport(file)
    } finally {
        await file.dispose()
    }
}

module.exports = { downloadAbsenceReport }
