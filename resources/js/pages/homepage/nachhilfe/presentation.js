const currency = new Intl.NumberFormat('de-AT', { minimumFractionDigits: 2, maximumFractionDigits: 2 })
const day = new Intl.DateTimeFormat('de-AT', { day: 'numeric', month: 'short' })
const time = new Intl.DateTimeFormat('de-AT', { dateStyle: 'short', timeStyle: 'short' })

export function dateLabel(date, includeTime = false) {
    return (includeTime ? time : day).format(new Date(date))
}

export function priceLabel(price) {
    const amount = Number(price)
    if (amount === 0) return 'Gratis'
    return (Number.isInteger(amount) ? amount : currency.format(amount)) + ' € / h'
}

export function gradeLabel(grades) {
    const sorted = [...grades].sort((a, b) => a - b)
    if (sorted.length === 13) return 'Alle Klassen'
    if (sorted.length > 1 && sorted.at(-1) - sorted[0] === sorted.length - 1) {
        return sorted[0] + '.–' + sorted.at(-1) + '. Klasse'
    }
    return sorted.map(grade => grade + '.').join(', ') + ' Klasse'
}

export function ratingLabel(rating) {
    return Number(rating).toLocaleString('de-AT', { minimumFractionDigits: 1, maximumFractionDigits: 1 })
}

export const offerStatus = { active: 'Aktiv', hidden: 'Ausgeblendet', closed: 'Beendet', expired: 'Abgelaufen' }
export const feedbackLabels = {
    clear: 'Klar erklärt',
    patient: 'Geduldig',
    prepared: 'Gut vorbereitet',
    motivating: 'Motivierend',
}
export const contactStatus = { accepted: 'Verbunden', closed: 'Beendet', declined: 'Abgelehnt', pending: 'Offen' }

export function actionError(error) {
    const response = error.response
    if (response?.status === 422) {
        return Object.values(response.data?.errors ?? {}).flat()[0] || 'Überprüfe deine Eingaben.'
    }
    if (response?.status === 429) return 'Zu viele Versuche. Warte bitte kurz und versuche es erneut.'
    if (response?.status === 409 && response.data?.message) return response.data.message
    if ([401, 403, 419].includes(response?.status)) return 'Bitte prüfe deine Anmeldung und die gewählte Schule.'
    if ([404, 409, 410].includes(response?.status)) {
        return 'Das hat sich inzwischen geändert. Aktualisiere die Übersicht und versuche es erneut.'
    }
    return 'Das hat gerade nicht geklappt. Prüfe deine Verbindung und versuche es erneut.'
}
