export const classTeacherSchoolMailInstruction = [
    'Verständige Klassenvorstände ausschließlich per separater E-Mail über das zugeordnete Schulpostfach. Verwende dafür weder edu.FLOW-Kopien noch die Aktion „Personen benachrichtigen“.',
    'Bündle im gesamten Auftrag je eindeutig identifiziertem Klassenvorstand alle ihm zugeordneten, noch offenen Fälle samt ihren jeweiligen geprüften Original-PDFs in genau einer Sammelmail. Jeder Entwurf hat genau eine zuständige Person als Empfänger. Lass fremde Fälle und bereits belegte Sendungen für diese Person weg.',
    'Ordne in jeder Schulmail Person, Klasse, Fach, Art, Stichtag und Original-PDF je Fall eindeutig zu. Zeige vor dem Versand jede vollständige Sammelmail zur Freigabe und prüfe den Versand anschließend in „Gesendete Elemente“.',
].join('\n')

export function eduFlowWarningGroups(recipients) {
    return [
        { type: 'parents', label: 'Beide Eltern · Kenntnisnahme' },
        { type: 'student', label: 'Schüler:in · Kopie' },
        { type: 'class_teacher', label: 'Alle Klassenvorstände der Klasse · Separate Schul-E-Mail' },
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
        'Trage die betroffene Schülerin oder den betroffenen Schüler unter „Adressaten & Kopien“ als lesende Kopie ein.',
        'Prüfe die Eltern und die Schüleradresse in edu.FLOW. Ergänze fehlende Kontakte nur nach eindeutiger Zuordnung und benenne offene Zuordnungen vor der Versandfreigabe.',
        '',
        'Empfänger laut Schooltool',
        ...eduFlowWarningGroups(recipients).flatMap(({ label, contacts }) => [
            label,
            ...(contacts.length ? contacts.map(eduFlowWarningContact) : ['Keine Kontakte verfügbar']),
        ]),
    ]
}
