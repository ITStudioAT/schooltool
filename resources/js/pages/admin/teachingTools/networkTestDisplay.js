export const networkQuestionSections = [
    { id: 'device', label: 'Fragen zu Geräten', pointsLabel: 'Gerätefragen' },
    { id: 'additional', label: 'Weitere Fragen', pointsLabel: 'weitere Fragen' },
]

const pointFormatter = new Intl.NumberFormat('de-AT')

export function percentageOfPoints(value, weight) {
    if (value == null || !Number.isFinite(Number(value)) || Number(value) < 0) return null

    // Multiply the stored decimal by an integer percentage before formatting any points.
    const [mantissa, exponent = '0'] = String(value).toLowerCase().split('e')
    const [whole, fraction = ''] = mantissa.split('.')
    const digits = (BigInt(whole + fraction) * BigInt(weight)).toString()
    const scale = fraction.length - Number(exponent) + 2
    if (scale <= 0) return digits.padEnd(digits.length - scale, '0')

    const padded = digits.padStart(scale + 1, '0')
    const decimals = padded.slice(-scale).replace(/0+$/, '')
    return decimals ? `${padded.slice(0, -scale)}.${decimals}` : padded.slice(0, -scale)
}

function formatPointDecimal(points) {
    const [whole, fraction] = points.split('.')
    return pointFormatter.format(BigInt(whole)) + (fraction ? `,${fraction}` : '')
}

export function formatPoints(value) {
    const points = percentageOfPoints(value, 100)
    if (points === null) return ''
    return `${formatPointDecimal(points)} ${points === '1' ? 'Punkt' : 'Punkte'}`
}

export function formatNetworkQuestionMaximum(points) {
    const amounts = networkQuestionSections.map(({ id }) => percentageOfPoints(points?.[id], 100))
    if (amounts.includes(null)) return null

    const decimals = amounts.map(amount => amount.split('.'))
    const scale = Math.max(...decimals.map(([, fraction = '']) => fraction.length))
    const sum = decimals.reduce((total, [whole, fraction = '']) => total + BigInt(whole + fraction.padEnd(scale, '0')), 0n)
    const digits = sum.toString().padStart(scale + 1, '0')
    if (scale === 0) return formatPointDecimal(digits)

    const fraction = digits.slice(-scale).replace(/0+$/, '')
    return formatPointDecimal(digits.slice(0, -scale) + (fraction ? '.' + fraction : ''))
}

export function answerMap(answers) {
    return Object.fromEntries(answers.map(({ question_id: id, answer }) => [id, answer ?? '']))
}

export function defaultNetworkTestSettings(plans, title = 'Netzwerktest') {
    return {
        title, room_plan_mode: 'fixed', room_plan: plans[0]?.id,
        question_counts: { device: 0, additional: 0 }, points: { build: 0, device: 0, additional: 0 },
        start_mode: 'manual', scheduled_start: '', duration_minutes: 45,
    }
}

export function networkTestStatusAt(test, now) {
    if (test.stopped_at || test.status === 'ended') return 'ended'
    if (test.paused_at || test.status === 'paused') return 'paused'
    if (!test.starts_at || !Number.isFinite(now)) return test.status
    if (now < Date.parse(test.starts_at)) return 'scheduled'
    return now >= Date.parse(test.ends_at) ? 'ended' : 'running'
}

export function networkTestStatusLabel(test, now) {
    const labels = { waiting: 'Startbereit', scheduled: 'Geplant', running: 'Läuft', paused: 'Pausiert', ended: 'Beendet' }
    return labels[networkTestStatusAt(test, now)]
}

export function networkPreparationBlocked(test) {
    return test?.preparation_blocked ?? ['pending', 'failed'].includes(test?.dropbox_folder?.status)
}

export function networkReviewLocked(test) {
    return !!test && (networkPreparationBlocked(test) || !['running', 'paused', 'ended'].includes(test.status))
}

export function networkRemainingTime(seconds) {
    const minutes = Math.floor(seconds / 60)
    return `${String(minutes).padStart(2, '0')}:${String(seconds % 60).padStart(2, '0')}`
}
