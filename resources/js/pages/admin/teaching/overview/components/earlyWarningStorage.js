import { isInTeachingSemester, teachingCourseMatchesSchoolyear, teachingDateKey, teachingPerformanceDateScope } from '@/helpers/teachingSemester'

const warningFolders = {
    'Frühwarnung: Mahnung': 'mahnungen',
    'Frühwarnung: Leistungsabfall': 'leistungsabfall',
    'Frühwarnung: Nicht beurteilt': 'nichtbeurteilung',
}

const warningKinds = {
    FW: 'Frühwarnung: Mahnung',
    LA: 'Frühwarnung: Leistungsabfall',
    NB: 'Frühwarnung: Nicht beurteilt',
}

export function earlyWarningKind(entry, course) {
    if (entry.source === 'course_work' || !Object.hasOwn(warningKinds, entry.type)) return null
    const definition = course?.teaching_entry_area?.entry_definitions?.find(item => item.short_name === entry.type)
    if (definition?.category && definition.category !== 'Weitere') return null
    return warningKinds[entry.type]
}

export function earlyWarningsByStudent(entries, course, semester, semesterTwoStart, schoolyear) {
    const warnings = new Map()
    if (!course?.id) return warnings
    const courseSchoolyear = teachingCourseMatchesSchoolyear(course, schoolyear) ? schoolyear : null

    for (const entry of entries) {
        if (!entry.user_id || String(entry.teaching_course_id) !== String(course.id)) continue
        const kind = earlyWarningKind(entry, course)
        const date = teachingDateKey(entry.date)
        if (!kind || !isInTeachingSemester(date, semester, semesterTwoStart)
            || teachingPerformanceDateScope(date, 3, null, courseSchoolyear) === 'excluded') continue

        const userId = String(entry.user_id)
        const studentWarnings = warnings.get(userId) || []
        studentWarnings.push({ entry, date, label: kind.slice('Frühwarnung: '.length), folder: warningFolders[kind] })
        warnings.set(userId, studentWarnings)
    }

    for (const studentWarnings of warnings.values()) {
        studentWarnings.sort((first, second) => second.date.localeCompare(first.date))
    }
    return warnings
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
        'Erst nach separater ausdrücklicher Versandfreigabe und geprüftem Versand erstelle eine PDF „edu.FLOW-Versandbestätigung“. Belege den edu.FLOW-Versand an beide Eltern und die Schülerkopie im Teilnehmerprotokoll. Belege die separaten Schul-E-Mails an die Klassenvorstände aus „Gesendete Elemente“. Dokumentiere eine Eltern-Kenntnisnahme nur anhand der edu.FLOW-Bestätigung mit Person und Zeitpunkt. Falls ein erforderlicher Versand noch ausständig ist, melde den offenen Status und lege noch keine Versandbestätigung ab.',
        folder
            ? `Lege die Versandbestätigung mit put-receipt aus dem OVH-Skill im privaten Bucket schooltool-prod-eu-par neben dem Sokrates-Original ab. Zielordner ${folder} und eigener Dateiname ${date}-<sha256>-eduflow-versandbestaetigung.pdf. Vergleiche die aufgezeichneten Bytes mit dem frischen Rückabruf.`
            : 'Ermittle den eindeutigen privaten OVH-Ordner des Sokrates-Originals. Melde einen fehlenden Zielnachweis und halte vor der Ablage an.',
        'Falls kein freigegebener Ablageweg verfügbar ist oder der Rückabruf nicht übereinstimmt, melde den konkreten Grund und verwende keinen anderen Ablageort.',
    ]
}
