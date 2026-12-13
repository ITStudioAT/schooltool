export function eduFlowWarningAudience(school, course) {
    const isCdgym = school?.id && String(school.id) === String(course.school_id)
        && ['Christian-Doppler-Gymnasium', 'Christian-Doppler-Gymnasium Salzburg'].includes(school.long_name?.trim())
    return [
        'Wähle die bestätigten Erziehungsberechtigten dieser Person für die verpflichtende Kenntnisnahme.',
        'Informiere außerdem bei jeder Frühwarnung die betroffene Schülerin oder den betroffenen Schüler und hinterlege die Kopie unter „Adressaten & Kopien“, sofern dort verfügbar.',
        ...(isCdgym ? [
            'Informiere Gerhild Ungeringer und Günther Kron bei jeder Frühwarnung. Wähle beide anhand ihrer im edu.FLOW-Skill bestätigten Schuladressen einzeln im Benachrichtigungsdialog aus.',
            'Wenn der Dialog keine Entwurfsfunktion hat, zeige die ausgewählten Personen im Dialog. Löse „Personen benachrichtigen“ erst nach ausdrücklicher Versandfreigabe aus.',
        ] : [
            'Informiere bei jeder Frühwarnung auch die für diese Schule bestätigten Klassenvorstände.',
        ]),
        'Prüfe für alle Infoempfänger die persönliche Zuordnung. Wenn keine direkte Kopie möglich ist, richte für jede Person eine separate edu.FLOW-Benachrichtigung ein.',
        'Zeige alle Empfänger und ihre Rollen in der Vorschau. Melde jede fehlende Zuordnung oder technisch nicht einstellbare Benachrichtigung und halte vor der Freigabe an.',
    ]
}
