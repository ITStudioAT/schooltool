export function eduFlowWarningGroups(recipients) {
    return [
        { type: 'parents', label: 'Beide Eltern · Kenntnisnahme' },
        { type: 'student', label: 'Schüler:in · Kopie' },
        { type: 'class_teacher', label: 'Alle Klassenvorstände der Klasse · Kopie' },
    ].map(group => ({
        ...group,
        contacts: recipients.filter(recipient => recipient.recipient_type === group.type),
    }))
}

export function eduFlowWarningContact(recipient) {
    if (recipient.available !== false && recipient.email) return `${recipient.recipient_label} <${recipient.email}>`
    if (recipient.recipient_label === 'Keine E-Mail-Adresse vorhanden') return recipient.recipient_label
    return `${recipient.recipient_label} · Keine E-Mail-Adresse vorhanden`
}

export function eduFlowWarningAudience(recipients) {
    return [
        'Trage bei jeder Frühwarnung beide Eltern als Adressaten für die verpflichtende Kenntnisnahme ein.',
        'Trage die betroffene Schülerin oder den betroffenen Schüler und alle Klassenvorstände dieser Klasse unter „Adressaten & Kopien“ als Kopie ein.',
        'Prüfe jede Person und Adresse in edu.FLOW. Ergänze fehlende Kontakte nur nach eindeutiger Zuordnung und zeige sie in der Vorschau.',
        'Falls ein Kontakt fehlt oder eine Kopie technisch nicht möglich ist, zeige die konkrete Lücke vor der Versandfreigabe. Stelle eine mögliche separate edu.FLOW-Benachrichtigung zur Freigabe vor.',
        '',
        'Empfänger laut Schooltool',
        ...eduFlowWarningGroups(recipients).flatMap(({ label, contacts }) => [
            label,
            ...(contacts.length ? contacts.map(eduFlowWarningContact) : ['Keine Kontakte verfügbar']),
        ]),
    ]
}
