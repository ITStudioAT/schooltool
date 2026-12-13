const warningFolders = {
    'Frühwarnung: Mahnung': 'mahnungen',
    'Frühwarnung: Leistungsabfall': 'leistungsabfall',
    'Frühwarnung: Nicht beurteilt': 'nichtbeurteilung',
}

export function earlyWarningFolder(course, studentAccountId, warning) {
    const [schoolId, studentId, courseId] = [course.school_id, studentAccountId, course.id]
        .map(id => String(id ?? '').trim())
    if (!Object.hasOwn(warningFolders, warning) || ![schoolId, studentId, courseId].every(id => /^[1-9]\d*$/.test(id))) {
        return ''
    }

    return `teaching/students/${schoolId}/user-${studentId}/documents/${warningFolders[warning]}/kurs-${courseId}/`
}

export function eduFlowWarningReceipt(folder, date) {
    return [
        'Erst nach separater ausdrücklicher Versandfreigabe und geprüftem Versand erstelle eine PDF „edu.FLOW-Versandbestätigung“. Belege darin den tatsächlichen Status des Elternversands, der Schülerkopie und der einzelnen Erwachsenenbenachrichtigungen. Weise fehlende Bestätigungen ausdrücklich aus.',
        folder
            ? `Lege die Versandbestätigung mit put-receipt aus dem OVH-Skill im privaten Bucket schooltool-prod-eu-par neben dem Sokrates-Original ab. Zielordner ${folder} und eigener Dateiname ${date}-<sha256>-eduflow-versandbestaetigung.pdf. Vergleiche die aufgezeichneten Bytes mit dem frischen Rückabruf.`
            : 'Ermittle den eindeutigen privaten OVH-Ordner des Sokrates-Originals. Melde einen fehlenden Zielnachweis und halte vor der Ablage an.',
        'Falls kein freigegebener Ablageweg verfügbar ist oder der Rückabruf nicht übereinstimmt, melde den konkreten Grund und verwende keinen anderen Ablageort.',
    ]
}
