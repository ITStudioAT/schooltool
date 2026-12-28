import { add, compare, display, fraction, jsonDecimal, simulationSignBalance, sum } from './gradingSimulation'

const zero = fraction(0n)
const hundred = fraction(100n)
const pointModes = ['at_50', 'over_50', 'custom_percent', 'custom_points']
const presetThresholds = { 1: 87.5, 2: 75, 3: 62.5, 4: 50 }
const invalidPeriodCodes = ['invalid_period', 'unassigned_date']

export const courseExamGradingRows = [
    { key: 'low-five', label: 'Schlechter Fünfer (unter 25 %)', grades: [4, 4, 4, 5, 5] },
    { key: 'five', label: 'Normaler Fünfer (ab 25 %)', grades: [3, 4, 4, 4, 5] },
    { key: '4', label: 'Note 4', grades: [3, 3, 3, 4, 4] },
    { key: '3', label: 'Note 3', grades: [2, 2, 3, 3, 4] },
    { key: '2', label: 'Note 2', grades: [1, 2, 2, 3, 3] },
    { key: '1', label: 'Note 1', grades: [1, 1, 2, 2, 2] },
]

function isExamName(name) {
    return typeof name === 'string' && name.trim().toLocaleLowerCase('de-AT') === 'prüfung'
}

export function isCourseExamDraft(draft, definitions) {
    if (draft?.mode !== 'direct_grade' || draft.entry_definition_ids?.length !== 1) return false
    const definition = definitions.find((entry) => String(entry.id) === String(draft.entry_definition_ids[0]))
    return [definition?.name, definition?.short_name].some(isExamName)
}

function multiply(left, right) {
    return fraction(left.numerator * right.numerator, left.denominator * right.denominator)
}

function divide(left, right) {
    return fraction(left.numerator * right.denominator, left.denominator * right.numerator)
}

function weightedMean(results) {
    const totalWeight = sum(results.map(({ weight }) => weight))
    return totalWeight.numerator > 0n
        ? divide(sum(results.map(({ value, weight }) => multiply(value, weight))), totalWeight)
        : null
}

function displayGrade(value) {
    return value === null ? null : Number((2n * value.numerator + value.denominator) / (2n * value.denominator))
}

function calculationValue(value) {
    return value ? Number(value.numerator) / Number(value.denominator) : null
}

function calculationLabel(value) {
    const label = display(value)
    if (!label.includes('/')) return label
    return `rund ${calculationValue(value).toLocaleString('de-AT', { maximumFractionDigits: 2 })}`
}

function weightedCalculationLabel(results, value, title, grade = null) {
    const totalWeight = sum(results.map(({ weight }) => weight))
    const terms = results.map(({ name, value, weight, configuredWeight, fixedPercentage }) =>
        `${name} ${calculationLabel(value)} × ${calculationLabel(divide(multiply(weight, hundred), totalWeight))} %`
        + (fixedPercentage ? ` (fester Anteil ${calculationLabel(fixedPercentage)} %)`
            : ` (Gewicht ${calculationLabel(configuredWeight ?? weight)})`),
    )
    return `${title}: ${terms.join(' + ')} = ${calculationLabel(value)}${grade === null ? '' : ` → Note ${grade}`}`
}

function reportedWeightCalculation(report, title, grade = null) {
    if (report.status !== 'complete') return null
    const raw = report.trace?.contributors
    if (!Array.isArray(raw) || !raw.length) return null
    const contributors = raw.map((entry) => ({
        name: entry.name,
        value: reportDecimal(entry.value_exact),
        weight: reportDecimal(entry.weight_exact),
        configuredWeight: reportDecimal(entry.configured_weight_exact),
        fixedPercentage: reportDecimal(entry.fixed_percentage),
    }))
    if (contributors.some(({ name, value, weight }) => !name || !value || !weight || weight.numerator < 0n)
        || !contributors.some(({ weight }) => weight.numerator > 0n)) return null
    const value = reportDecimal(report.result_exact, report.result)
    return value ? weightedCalculationLabel(contributors, value, title, grade) : null
}

function reportDecimal(exact, approximate) {
    const ratio = /^(-?\d+)\/([1-9]\d*)$/.exec(String(exact ?? ''))
    return ratio ? fraction(BigInt(ratio[1]), BigInt(ratio[2])) : jsonDecimal(exact) ?? jsonDecimal(approximate)
}

function validPoints(achieved, maximum) {
    return achieved && maximum && maximum.numerator > 0n && achieved.numerator >= 0n
        && compare(achieved, maximum) <= 0 ? { achieved, maximum } : null
}

function pointsPercentage(points) {
    const maximum = sum(points.map((entry) => entry.maximum))
    if (maximum.numerator === 0n) return null

    const achieved = sum(points.map((entry) => entry.achieved))
    const exact = divide(multiply(achieved, hundred), maximum)
    const hundredths = 100n
    return Number((2n * exact.numerator * hundredths + exact.denominator) / (2n * exact.denominator)) / 100
}

function percentageLabel(points) {
    return `${pointsPercentage([points]).toLocaleString('de-AT')} %`
}

function pointsLabel(points) {
    return `${display(points.achieved)} / ${display(points.maximum)} Punkte (${percentageLabel(points)})`
}

function pointsAdjustmentLabel(before, after, source) {
    const change = add(after.achieved, fraction(-before.achieved.numerator, before.achieved.denominator))
    const sign = change.numerator > 0n ? '+' : ''
    return `Vorher: ${pointsLabel(before)} → Nachher: ${pointsLabel(after)}`
        + ` · Änderung: ${sign}${display(change)} Punkte${source ? ` durch ${source}` : ''}`
}

function draftWeight(draft) {
    const value = jsonDecimal(draft.weight)
    return value?.numerator > 0n && compare(value, fraction(1000n)) <= 0 ? value : fraction(1n)
}

function thresholdGrade(value, thresholds, strictPass = false) {
    const limits = [1, 2, 3, 4].map((grade) => jsonDecimal(thresholds?.[grade]))
    if (limits.some((limit, index) => !limit || (index > 0 && compare(limit, limits[index - 1]) >= 0))) return null

    const index = limits.findIndex((limit, index) => compare(value, limit) >= (strictPass && index === 3 ? 1 : 0))
    return fraction(BigInt(index === -1 ? 5 : index + 1))
}

function reportTypes(period) {
    return [...new Map([
        ...(period.parts ?? []).flatMap((part) => part.types ?? []),
        ...(period.unassigned_types ?? []),
    ].map((type) => [String(type.id), type])).values()]
}

function performanceLines(types) {
    return types.flatMap((type) => {
        const entries = type.entries ?? []
        if ([type.name, type.short_name].some(isExamName) && !entries.some(isRecordedAssessment)) return []
        const values = entries.map((entry) => {
            const points = type.config?.properties_mode === 'points' ? jsonDecimal(entry.raw_value) : null
            const raw = points ? display(points) : entry.raw_value ?? 'ohne Wert'
            return entry.status === 'ignored' ? `${raw} (nicht gewertet)` : String(raw)
        })
        return values.length ? [`${type.name || type.short_name || 'Leistungsart'}: ${values.join(' · ')}`] : []
    })
}

function isRecordedAssessment(entry) {
    return entry.status !== 'ignored' && String(entry.raw_value ?? '').trim() !== ''
}

function reportGrade(result) {
    return result?.status === 'complete' && Number.isFinite(result.result) ? Math.round(result.result) : null
}

function reportIssues(issues = []) {
    return [...new Set(issues.map(({ message }) => message).filter(Boolean))]
}

function excludedEntryIssues(entry) {
    return (entry.issues ?? []).flatMap((issue) => {
        if (issue.code === 'outside_period') return []
        if (issue.code !== 'unprocessed_work') return [issue]
        if ([entry.work_title, entry.type_name, entry.type].some(isExamName)) return []

        const type = entry.type_name || entry.type
        const date = /^\d{4}-\d{2}-\d{2}$/.test(entry.date ?? '') ? ` vom ${entry.date.split('-').reverse().join('.')}` : ''
        const label = entry.work_title ? `„${entry.work_title}“` : type ? `Ein Eintrag der Leistungsart „${type}“${date}` : 'Eine Arbeit'
        return [{ ...issue, message: `${label} ist noch nicht bewertet und zählt nicht zur Note.` }]
    })
}

function previousTracePoints(trace) {
    if (trace.points_adjustment?.status === 'incomplete') return null

    const adjustment = trace.points_adjustment?.status === 'complete' ? trace.points_adjustment : null
    const achieved = adjustment
        ? reportDecimal(adjustment.adjusted_exact, adjustment.adjusted) : reportDecimal(trace.sum_exact, trace.sum)
    return validPoints(achieved, reportDecimal(trace.maximum_exact, trace.maximum))
}

function previousPartPoints(part, definitions) {
    const trace = part.trace ?? {}
    if (['sum_percent', 'overall_points'].includes(trace.method)) {
        return part.status === 'complete' ? [previousTracePoints(trace)].filter(Boolean) : []
    }

    // Individually graded point assessments have a maximum per assessment, not per type.
    return (part.types ?? []).flatMap((type) => {
        const definition = type.config ?? definitions.get(String(type.id))
        if (definition?.properties_mode !== 'points') return []

        const maximum = jsonDecimal(definition.maximum_points)
        return (type.entries ?? []).flatMap((row) => {
            if (row.status !== 'included') return []
            const points = validPoints(jsonDecimal(row.raw_value) ?? jsonDecimal(row.numeric_value), maximum)
            return points ? [points] : []
        })
    })
}

function ancestors(groupId, groups) {
    const result = new Set()
    let parent = groups.get(String(groupId))?.parent_group_id
    while (parent != null && !result.has(String(parent))) {
        result.add(String(parent))
        parent = groups.get(String(parent))?.parent_group_id
    }
    return result
}

function previousPeriod(period, label, area, definitions) {
    const parts = period.parts ?? []
    const groups = period.groups ?? []
    const groupSettings = new Map((area.grading_part_groups ?? []).map((group) => [String(group.id), group]))
    const pointGroupIds = new Set(groups.filter(({ trace }) => trace?.method === 'group_points_sum').map(({ id }) => String(id)))
    const coveredByPointGroup = (groupId) => pointGroupIds.has(String(groupId))
        || [...ancestors(groupId, groupSettings)].some((id) => pointGroupIds.has(id))
    const calculation = reportedWeightCalculation(period, label === 'Schuljahr' ? 'Gesamtnote' : 'Semesternote', reportGrade(period))
    const calculations = calculation ? [calculation] : []
    const points = []
    const validPeriod = !(period.issues ?? []).some(({ code }) => invalidPeriodCodes.includes(code))

    function addCalculation(report, name, scores) {
        points.push(...scores)
        const maximum = sum(scores.map((entry) => entry.maximum))
        const achieved = sum(scores.map((entry) => entry.achieved))
        let quote = maximum.numerator > 0n
            ? `${display(achieved)} / ${display(maximum)} Punkte · ${percentageLabel({ achieved, maximum })}` : ''
        const trace = report.trace
        const adjustment = trace?.points_adjustment
        const before = adjustment?.status === 'complete' && validPoints(
            reportDecimal(adjustment.original_exact, adjustment.original) ?? reportDecimal(trace.sum_exact, trace.sum),
            maximum,
        )
        if (before) quote = pointsAdjustmentLabel(before, { achieved, maximum }, adjustment.source)

        const baseGrade = validPeriod && report.status === 'complete' ? reportDecimal(trace?.base_exact) : null
        const adjustedGrade = baseGrade ? reportDecimal(report.result_exact, report.result) : null
        const result = baseGrade && adjustedGrade
            ? `Notenwert vorher: ${display(baseGrade)} → nachher: ${display(adjustedGrade)}`
            : Number.isFinite(report.result)
                ? `Rechenwert${before ? ' vorher' : ''} ${report.result.toLocaleString('de-AT')}` : ''
        if (quote || result) calculations.push(`${name}: ${[quote, result].filter(Boolean).join(' · ')}`)
    }

    for (const part of parts) {
        const groupId = part.config?.grading_group_id
            ?? [...groupSettings.values()].find((group) => (group.part_ids ?? []).map(String).includes(String(part.id)))?.id
        if (coveredByPointGroup(groupId)) continue
        addCalculation(part, part.name || 'Benotungsteil', validPeriod ? previousPartPoints(part, definitions) : [])
    }
    for (const group of groups) {
        const id = String(group.id)
        if ([...ancestors(id, groupSettings)].some((parent) => pointGroupIds.has(parent))) continue
        const scores = validPeriod && pointGroupIds.has(id) && group.status === 'complete'
            ? [previousTracePoints(group.trace)].filter(Boolean) : []
        const name = groupSettings.get(id)?.name || group.name || 'Gruppennote'
        const groupCalculation = reportedWeightCalculation(group, name)
        if (groupCalculation) calculations.push(groupCalculation)
        else addCalculation(group, name, scores)
    }
    return {
        label,
        grade: reportGrade(period),
        calculation,
        points,
        details: [...calculations, ...performanceLines(reportTypes(period))],
        issues: reportIssues([
            ...(period.issues ?? []),
            ...parts.flatMap((part) => [...(part.issues ?? []), ...(part.types ?? []).flatMap((type) => type.issues ?? [])]),
            ...groups.flatMap((group) => group.issues ?? []),
            ...(period.excluded_entries ?? []).flatMap(excludedEntryIssues),
        ]),
    }
}

function previousYearCalculation(year, semesters) {
    if (year?.trace?.method !== 'semester_weighting' || year.status !== 'complete') return null
    const weights = year.trace.weights ?? []
    if (weights.length !== semesters.length) return null

    const contributors = semesters.map((semester, index) => ({
        name: `${semester.semester}. Semester`,
        value: reportDecimal(year.trace.values?.[index]),
        weight: reportDecimal(weights[index]),
    }))
    const value = reportDecimal(year.result_exact, year.result)
    if (!value || contributors.some(({ value, weight }) => !value || !weight || weight.numerator < 0n)
        || !contributors.some(({ weight }) => weight.numerator > 0n)) return null
    return weightedCalculationLabel(contributors, value, 'Jahresnote', reportGrade(year))
}

function availableRows(definitionId, typesById) {
    return (typesById.get(String(definitionId))?.entries ?? []).filter(({ status }) => status !== 'ignored')
}

function pointsForDraft(draft, definitions, rowsFor) {
    let achieved = zero
    let maximum = zero
    for (const id of draft.entry_definition_ids) {
        const definition = definitions.get(String(id))
        const limit = jsonDecimal(definition.maximum_points)
        for (const row of rowsFor(id)) {
            const value = jsonDecimal(row.raw_value)
            if (!limit || limit.numerator <= 0n || !value || value.numerator < 0n || compare(value, limit) > 0) return null
            achieved = add(achieved, value)
            maximum = add(maximum, limit)
        }
    }
    return { achieved, maximum }
}

function balanceForDraft(draft, definitions, rowsFor) {
    const entries = draft.entry_definition_ids.map((id) => definitions.get(String(id)))
    const valuesByEntry = Object.fromEntries(entries.map(({ id }) => [id, rowsFor(id).map((row) => row.raw_value)]))
    return simulationSignBalance({ entries }, valuesByEntry)
}

function proposedPeriod(period, label, drafts, definitions, examIds, hasRecordedExam) {
    const types = reportTypes(period)
    const typesById = new Map(types.map((type) => [String(type.id), type]))
    const rowsFor = (id) => availableRows(id, typesById)
    const periodIssues = (period.issues ?? []).filter(({ code }) => invalidPeriodCodes.includes(code))
    const issues = reportIssues(periodIssues)
    const details = []
    const available = []
    const changes = []
    const pointsById = new Map()
    const evaluatedPoints = []
    const pointDrafts = new Set(drafts.filter(({ mode }) => pointModes.includes(mode)).map(({ id }) => String(id)))

    for (const draft of drafts.filter(({ mode }) => mode !== 'draft_group')) {
        const entryIds = draft.entry_definition_ids ?? []
        if (!entryIds.length || entryIds.some((id) => !definitions.has(String(id)))) {
            issues.push(`${draft.name}: Die Zuordnung der Leistungsarten fehlt.`)
            continue
        }
        const rows = entryIds.flatMap(rowsFor)
        if (!rows.length) continue

        if (pointModes.includes(draft.mode)) {
            const points = pointsForDraft(draft, definitions, rowsFor)
            if (points) pointsById.set(String(draft.id), { draft, ...points })
            else issues.push(`${draft.name}: Punkte oder erreichbare Höchstwerte fehlen oder sind ungültig.`)
        } else if (draft.mode === 'sign_adjust') {
            const balance = balanceForDraft(draft, definitions, rowsFor)
            const percent = jsonDecimal(draft.adjustment_percent)
            const target = String(draft.target_partial_note_id)
            // Keep the stored method key for existing rules; adjustment_percent is now in percentage points.
            if (balance && percent?.numerator > 0n && compare(percent, hundred) <= 0
                && draft.adjustment_method === 'earned_points_percent' && pointDrafts.has(target)) {
                changes.push({ name: draft.name, target, maximumFraction: divide(multiply(balance, percent), hundred) })
            } else issues.push(`${draft.name}: Der Saldo oder die Anpassungsregel ist nicht auswertbar.`)
        } else {
            const balance = draft.mode === 'sign_grade' ? balanceForDraft(draft, definitions, rowsFor) : null
            const directGrade = draft.mode === 'direct_grade' && rows.length === 1
                ? String(rows[0].raw_value ?? '') : ''
            const grade = balance ? thresholdGrade(balance, draft.thresholds)
                : /^[1-5]$/.test(directGrade) ? jsonDecimal(directGrade) : null
            if (grade) {
                available.push({ draft, value: grade })
                details.push(`${draft.name}: ${balance ? `Saldo ${display(balance)} → ` : ''}Note ${display(grade)}`)
            } else {
                issues.push(draft.mode === 'direct_grade'
                    ? `${draft.name}: Für die direkte Note wird genau eine Standardnote benötigt.`
                    : `${draft.name}: Der Saldo oder die Notengrenzen sind nicht auswertbar.`)
            }
        }
    }

    for (const [id, { draft, achieved, maximum }] of pointsById) {
        const adjustments = changes.filter(({ target }) => target === id)
        const adjusted = add(achieved, sum(adjustments.map(({ maximumFraction }) => multiply(maximum, maximumFraction))))
        const bounded = compare(adjusted, zero) < 0 ? zero : compare(adjusted, maximum) > 0 ? maximum : adjusted
        const percentage = divide(multiply(bounded, hundred), maximum)
        const grade = thresholdGrade(
            draft.mode === 'custom_points' ? bounded : percentage,
            ['custom_points', 'custom_percent'].includes(draft.mode) ? draft.thresholds : presetThresholds,
            draft.mode === 'over_50',
        )
        if (!grade) {
            issues.push(`${draft.name}: Die Notengrenzen sind nicht auswertbar.`)
            continue
        }
        available.push({ draft, value: grade })
        if (!periodIssues.length) {
            evaluatedPoints.push({ achieved: bounded, maximum })
        }
        const after = { achieved: bounded, maximum }
        const quote = adjustments.length
            ? pointsAdjustmentLabel({ achieved, maximum }, after, adjustments.map(({ name }) => name).join(', '))
            : pointsLabel(after)
        details.push(`${draft.name}: ${quote} · Note ${display(grade)}`)
    }
    for (const { name, target } of changes) {
        if (!pointsById.has(target)) details.push(`${name}: Ohne Punkte in der Zielteilnote nicht angewandt.`)
    }

    const claimed = new Set()
    const root = []
    for (const group of drafts.filter(({ mode }) => mode === 'draft_group')) {
        const members = new Set((group.member_ids ?? []).map(String))
        const results = available.filter(({ draft }) => members.has(String(draft.id)) && !claimed.has(String(draft.id)))
        for (const { draft } of results) claimed.add(String(draft.id))
        const groupResult = weightedMean(results.map(({ draft, value }) => ({ value, weight: draftWeight(draft) })))
        if (groupResult) {
            root.push({ id: String(group.id), name: group.name, value: groupResult, weight: draftWeight(group) })
            details.push(`${group.name}: gewichteter Rechenwert ${display(groupResult)}`)
        }
    }
    for (const { draft, value } of available) {
        if (!claimed.has(String(draft.id))) root.push({ id: String(draft.id), name: draft.name, value, weight: draftWeight(draft) })
    }

    const assigned = new Set([...drafts.flatMap((draft) => draft.entry_definition_ids ?? []).map(String), ...examIds])
    for (const value of performanceLines(types.filter((type) => !assigned.has(String(type.id))))) {
        details.push(`${value} (keiner neuen Teilnote zugeordnet)`)
    }
    details.push(...performanceLines(types.filter((type) => assigned.has(String(type.id)))))
    if (drafts.length === 0 && !examIds.size) issues.push('Für diesen Eintragsbereich ist noch keine neue Berechnung eingerichtet.')

    const value = issues.length ? null : weightedMean(root)
    const grade = displayGrade(value)
    const rootById = new Map(root.map((contributor) => [contributor.id, contributor]))
    const arranged = [...new Set(drafts.map(({ id }) => String(id)))].map((id) => rootById.get(id)).filter(Boolean)
    const title = label === 'Schuljahr' ? 'Gesamtnote' : 'Semesternote'
    const calculation = value
        ? weightedCalculationLabel(arranged, value, hasRecordedExam ? 'Grundnote' : title, grade) : null
    if (calculation) details.unshift(calculation)
    return { label, grade, calculation, details, issues, value, points: evaluatedPoints }
}

function proposedYear(periods, area, splitYear, hasRecordedExam) {
    if (!splitYear) return { grade: periods[0]?.grade ?? null, calculationValue: calculationValue(periods[0]?.value), issues: [] }

    const weights = [area.semester_1_weight, area.semester_2_weight].map(jsonDecimal)
    const grades = periods.map(({ value }) => value)
    if (grades.length !== 2 || grades.some((value) => value === null)
        || weights.some((weight) => !weight || weight.numerator < 0n) || sum(weights).numerator === 0n) {
        return { grade: null, calculationValue: null, issues: ['Für die Gesamtnote werden zwei berechenbare Semester und gültige Semestergewichte benötigt.'] }
    }

    const contributors = grades.map((grade, index) => ({ name: periods[index].label, value: grade, weight: weights[index] }))
    const value = weightedMean(contributors)
    const grade = displayGrade(value)
    return {
        grade,
        calculationValue: calculationValue(value),
        calculation: weightedCalculationLabel(contributors, value, hasRecordedExam ? 'Jahresgrundnote' : 'Jahresnote', grade),
        issues: [],
    }
}

function courseExamRows(semesters, examIds) {
    if (!examIds.size) return []
    return semesters.flatMap((period) => reportTypes(period)
        .filter((type) => examIds.has(String(type.id)))
        .flatMap((type) => (type.entries ?? []).filter(isRecordedAssessment)))
}

function applyCourseExam(base, rows, points) {
    if (!rows.length) return base

    const unavailable = (message) => ({
        ...base, grade: null, calculationValue: null, issues: [...base.issues, message],
    })
    const raw = String(rows[0].raw_value ?? '').trim()
    if (rows.length !== 1 || !/^[1-5]$/.test(raw)) {
        return unavailable('Die Prüfungstabelle braucht genau eine gültige Prüfungsnote im Schuljahr.')
    }
    if (base.grade === null) return unavailable('Für die Prüfungstabelle fehlt eine berechenbare Grundnote.')

    const examGrade = Number(raw)
    let rule = courseExamGradingRows.find(({ key }) => key === String(base.grade))
    if (base.grade === 5) {
        const maximum = sum(points.map((entry) => entry.maximum))
        if (maximum.numerator > 0n) {
            const achieved = sum(points.map((entry) => entry.achieved))
            const key = compare(multiply(achieved, fraction(4n)), maximum) < 0 ? 'low-five' : 'five'
            rule = courseExamGradingRows.find((candidate) => candidate.key === key)
        } else {
            const [low, normal] = courseExamGradingRows
            if (low.grades[examGrade - 1] !== normal.grades[examGrade - 1]) {
                return unavailable('Für die Prüfungstabelle fehlt die Punktequote zur Unterscheidung der beiden Fünferstufen.')
            }
            rule = { ...normal, label: 'Note 5 (beide Stufen ergeben dieselbe Note)' }
        }
    }
    const grade = rule.grades[examGrade - 1]
    return {
        ...base,
        grade,
        calculationValue: null,
        examDecision: `Prüfungstabelle: ${rule.label} + Prüfungsnote ${examGrade} → Gesamtnote ${grade}. Die Prüfung wird nicht gewichtet.`,
    }
}

function visiblePeriod({ label, grade, calculation, details, issues, points }) {
    return { label, grade, calculation, details, issues, percentage: pointsPercentage(points) }
}

export function compareCourseGrading(report, area, definitions) {
    const splitYear = Number(report.semester_count) > 1
    const drafts = area.partial_note_drafts ?? []
    const areaDefinitions = new Map(definitions
        .filter((entry) => String(entry.teaching_entry_area_id) === String(area.id) && entry.category === 'Benotung')
        .map((entry) => [String(entry.id), entry]))
    const comparableDefinitions = [...areaDefinitions.values()]
    const examDrafts = new Set(drafts.filter((draft) => isCourseExamDraft(draft, comparableDefinitions)))
    const examIds = new Set([...examDrafts].flatMap((draft) => draft.entry_definition_ids).map(String))
    const baseDrafts = drafts.filter((draft) => !examDrafts.has(draft))
    const label = (period) => splitYear ? `${period.semester}. Semester` : 'Schuljahr'

    return (report.students ?? []).map((student) => {
        const semesters = [...(student.semesters ?? [])].sort((left, right) => left.semester - right.semester)
        const previous = semesters.map((period) => previousPeriod(period, label(period), area, areaDefinitions))
        const examRows = courseExamRows(semesters, examIds)
        const hasRecordedExam = examRows.length > 0
        const proposed = semesters.map((period) =>
            proposedPeriod(period, label(period), baseDrafts, areaDefinitions, examIds, hasRecordedExam),
        )
        const points = proposed.flatMap((period) => period.points)
        const proposedBase = proposedYear(proposed, area, splitYear, hasRecordedExam)
        return {
            courseStudentId: student.course_student_id,
            previous: {
                grade: reportGrade(student.year),
                calculationValue: reportGrade(student.year) === null ? null
                    : calculationValue(reportDecimal(student.year.result_exact, student.year.result)),
                calculation: splitYear ? previousYearCalculation(student.year, semesters) : null,
                percentage: pointsPercentage(previous.flatMap(({ points }) => points)),
                periods: previous.map(visiblePeriod),
                issues: reportIssues([...(report.issues ?? []), ...(splitYear ? student.year?.issues ?? [] : [])]),
            },
            proposed: {
                ...applyCourseExam(proposedBase, examRows, points),
                percentage: pointsPercentage(points),
                periods: proposed.map(visiblePeriod),
            },
        }
    })
}
