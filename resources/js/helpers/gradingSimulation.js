import { standardPercentageGrades } from './gradeCalculation'

export { add, compare, display, fraction, jsonDecimal, sum }

function fraction(numerator, denominator = 1n) {
    let left = numerator < 0n ? -numerator : numerator
    let right = denominator
    while (right) [left, right] = [right, left % right]
    return { numerator: numerator / (left || 1n), denominator: denominator / (left || 1n) }
}

function decimal(value) {
    const text = String(value ?? '').trim().replace(',', '.')
    if (!/^-?\d+(?:\.\d+)?$/.test(text)) return null
    const decimals = text.split('.')[1]?.length || 0
    return fraction(BigInt(text.replace('.', '')), 10n ** BigInt(decimals))
}

function jsonDecimal(value) {
    if (typeof value !== 'number' && typeof value !== 'string') return null
    if (typeof value === 'number' && !Number.isFinite(value)) return null
    const text = String(value).trim().replace(',', '.')
    const match = /^(-?)(\d+)(?:\.(\d+))?(?:e([+-]?\d+))?$/i.exec(text)
    if (!match) return null
    const exponent = match[4] ? Number(match[4]) : 0
    if (!Number.isSafeInteger(exponent) || Math.abs(exponent) > 10000) return null
    const decimals = match[3]?.length || 0
    const scale = decimals - exponent
    const digits = BigInt(`${match[2]}${match[3] || ''}`) * (match[1] === '-' ? -1n : 1n)
    return scale >= 0
        ? fraction(digits, 10n ** BigInt(scale))
        : fraction(digits * 10n ** BigInt(-scale), 1n)
}

function add(left, right) {
    return fraction(left.numerator * right.denominator + right.numerator * left.denominator,
        left.denominator * right.denominator)
}

function sum(values) {
    return values.reduce(add, fraction(0n))
}

function compare(left, right) {
    const difference = left.numerator * right.denominator - right.numerator * left.denominator
    return difference < 0n ? -1 : difference > 0n ? 1 : 0
}

function display(value) {
    if (value.numerator < 0n) return `−${display(fraction(-value.numerator, value.denominator))}`
    let denominator = value.denominator
    while (denominator % 2n === 0n) denominator /= 2n
    while (denominator % 5n === 0n) denominator /= 5n
    if (denominator !== 1n) return `${value.numerator}/${value.denominator}`
    let remainder = value.numerator % value.denominator
    let result = String(value.numerator / value.denominator)
    if (remainder) result += ','
    while (remainder) {
        remainder *= 10n
        result += String(remainder / value.denominator)
        remainder %= value.denominator
    }
    return result
}

export function simulationPropertyMode(entry) {
    if (entry.properties_mode !== 'fixed') return entry.properties_mode
    return entry.fixed_properties?.length === 5 && ['1', '2', '3', '4', '5'].every((grade) => entry.fixed_properties.includes(grade))
        ? 'grades' : 'free'
}

export function isStoredSimulationValue(entry, value) {
    if (typeof value !== 'string' || !value.trim() || value.length > 50) return false
    if (!entry.has_properties) return value === 'Eintrag'
    const mode = simulationPropertyMode(entry)
    if (mode === 'grades') return /^[1-5]$/.test(value)
    if (mode === 'points') return /^\d+(?:[.,]\d+)?$/.test(value)
    if (mode === 'plus') return /^\+{1,50}$/.test(value)
    if (mode === 'plus_minus') return simulationSignValue(entry, value) !== null
    const options = entry.fixed_properties || []
    return options.length ? options.map(String).includes(value) : true
}

export function simulationPointsResult(entries, valuesByEntry) {
    const values = []
    let maximum = fraction(0n)
    for (const entry of entries) {
        const rawValues = valuesByEntry[entry.id] || []
        if (!rawValues.length) continue
        if (entry.properties_mode !== 'points') return null
        const entryMaximum = decimal(entry.maximum_points)
        if (!entryMaximum || entryMaximum.numerator <= 0n) return null
        for (const raw of rawValues) {
            const value = decimal(raw)
            if (!value || value.numerator < 0n || compare(value, entryMaximum) > 0) return null
            values.push(value)
            maximum = add(maximum, entryMaximum)
        }
    }
    if (!values.length) return null
    const achieved = sum(values)
    // Compare exact ratios against the shared fixed percentage scale.
    const percent = fraction(achieved.numerator * maximum.denominator * 100n,
        achieved.denominator * maximum.numerator)
    const percentage = display(percent)
    return { achieved: display(achieved), maximum: display(maximum), percentage: percentage.includes('/') ? `≈ ${displayRounded(percent)}` : percentage, grade: String(standardPercentageGrades.find((band) => compare(percent, decimal(band.min)) >= 0)?.grade ?? 5) }
}

function pointsResult(entries, valuesByEntry) {
    return simulationPointsResult(entries, valuesByEntry)?.grade ?? null
}

function displayRounded(value) {
    return display(fraction((value.numerator * 10000n * 2n + value.denominator) / (value.denominator * 2n), 10000n))
}

function displayExpansion(value) {
    const exact = display(value)
    if (!exact.includes('/')) return exact
    let remainder = value.numerator % value.denominator
    let result = `${value.numerator / value.denominator},`
    for (let index = 0; index < 6; index++) {
        remainder *= 10n
        result += String(remainder / value.denominator)
        remainder %= value.denominator
    }
    return `${result}…`
}

function parseResult(value) {
    if (value === null) return null
    if (/^\d+\/\d+$/.test(value)) {
        const [numerator, denominator] = value.split('/').map(BigInt)
        return fraction(numerator, denominator)
    }
    return decimal(value)
}

function simulationSignValue(entry, raw) {
    const property = String(raw ?? '').trim()
    const signs = property.replaceAll('−', '-')
    if (signs === '+') return fraction(1n)
    if (signs === '-') return fraction(-1n)
    if (entry.properties_mode === 'plus_minus' && Array.isArray(entry.sign_scale)) {
        const level = entry.sign_scale.find((option) => option.property === property)
        if (level) return decimal(level.evaluation)
    }

    if (signs === '0') return fraction(0n)
    if (signs === '~') return fraction(1n, 2n)
    if (/^\+{1,50}$/.test(signs)) return fraction(BigInt(signs.length))
    if (/^-{1,50}$/.test(signs)) return fraction(-BigInt(signs.length))
    return null
}

export function simulationSignBalance(part, valuesByEntry) {
    const values = []
    for (const entry of part.entries || []) {
        for (const raw of valuesByEntry[entry.id] || []) {
            const value = simulationSignValue(entry, raw)
            if (!value) return null
            values.push(value)
        }
    }
    return values.length ? sum(values) : null
}

function relevantPointsEntries(part) {
    return (part.entries || []).filter((entry) => entry && (entry.category === undefined || entry.category === 'Benotung'))
}

function groupSubtreeParts(context, parts, groups) {
    const visitedGroups = new Set()
    const seenPartIds = new Set()
    const collected = []
    const visit = (current) => {
        if (visitedGroups.has(current)) return
        visitedGroups.add(current)
        for (const part of parts) {
            const id = part.gradingPartId ?? part.id
            const owner = groups.find((group) => (group.part_ids || []).includes(id))?.id ?? 'root'
            if (owner === current && !seenPartIds.has(id)) {
                seenPartIds.add(id)
                collected.push(part)
            }
        }
        for (const group of groups) {
            if ((group.parent_group_id ?? 'root') === current) visit(group.id)
        }
    }
    visit(context)
    return collected
}

function isPurePointsSubtree(subtreeParts) {
    if (subtreeParts.some((part) => ['sign_adjust', 'sign_points'].includes(part.points_assessment_mode))) return false
    const entries = subtreeParts.flatMap(relevantPointsEntries)
    return entries.length > 0 && entries.every((entry) => entry.properties_mode === 'points')
}

export function explicitPointsGroupRule(group) {
    const calculationType = group.calculation_type ?? 'preset'
    if (calculationType === 'preset') {
        if (!['at_50', 'over_50'].includes(group.preset_pass_threshold)) return null
        return { type: 'preset', passThreshold: group.preset_pass_threshold }
    }
    if (calculationType !== 'custom') return null
    const thresholds = group.custom_grade_thresholds
    if (!thresholds || typeof thresholds !== 'object' || Array.isArray(thresholds)) return null
    const keys = Object.keys(thresholds).sort()
    if (keys.length !== 4 || keys.some((key, index) => key !== String(index + 1))) return null
    const values = [1, 2, 3, 4].map((grade) => jsonDecimal(thresholds[grade]))
    if (values.some((value) => value === null)) return null
    if (compare(values[0], fraction(100n)) > 0 || compare(values[3], fraction(0n)) <= 0) return null
    if (values.slice(1).some((value, index) => compare(values[index], value) <= 0)) return null
    return { type: 'custom', thresholds: values }
}

function pointsGroupTotals(subtreeParts, valuesByEntry) {
    const seenEntries = new Set()
    const values = []
    let maximum = fraction(0n)
    let hasValues = false
    for (const part of subtreeParts) {
        const entries = relevantPointsEntries(part).filter((entry) => {
            const key = entry.id ?? entry
            if (seenEntries.has(key)) return false
            seenEntries.add(key)
            return true
        })
        const partHasValues = entries.some((entry) => (valuesByEntry[entry.id] || []).length > 0)
        if (!partHasValues) {
            if (part.is_required ?? false) return null
            continue
        }
        hasValues = true
        for (const entry of entries) {
            const rawValues = valuesByEntry[entry.id] || []
            if (!rawValues.length) continue
            const entryMaximum = jsonDecimal(entry.maximum_points)
            if (!entryMaximum || entryMaximum.numerator <= 0n) return null
            for (const raw of rawValues) {
                const value = jsonDecimal(raw)
                if (!value || value.numerator < 0n || compare(value, entryMaximum) > 0) return null
                values.push(value)
                maximum = add(maximum, entryMaximum)
            }
        }
    }
    if (!hasValues) return { absent: true }
    return { absent: false, achieved: sum(values), maximum }
}

function pointsGroupGrade(percent, rule) {
    if (rule.type === 'custom') {
        return [1, 2, 3, 4].find((grade) => compare(percent, rule.thresholds[grade - 1]) >= 0) ?? 5
    }
    if (compare(percent, decimal('87.5')) >= 0) return 1
    if (compare(percent, fraction(75n)) >= 0) return 2
    if (compare(percent, decimal('62.5')) >= 0) return 3
    const passed = rule.passThreshold === 'over_50'
        ? compare(percent, fraction(50n)) > 0
        : compare(percent, fraction(50n)) >= 0
    return passed ? 4 : 5
}

export function simulationStructure(parts, groups, rootWeights, valuesByEntry) {
    const absentOptional = Symbol('absent optional part')
    const partResults = Object.fromEntries(parts.map((part) => [part.gradingPartId ?? part.id,
        !(part.is_required ?? false)
            && (part.entries || []).every((entry) => !(valuesByEntry[entry.id] || []).length)
            ? absentOptional : parseResult(simulationPartGrade(part, valuesByEntry))]))
    const groupResults = {}
    const groupSteps = {}
    const partSteps = {}
    const pointSummaries = {}
    let rootStep = ''
    let singleRootResult = false
    const resolve = (context, visited = []) => {
        if (visited.includes(context)) return null
        const children = new Map()
        for (const group of groups.filter((group) => (group.parent_group_id ?? 'root') === context)) {
            children.set(`group:${group.id}`, resolve(group.id, [...visited, context]))
        }
        const direct = parts.filter((part) => (groups.find((group) => group.part_ids.includes(part.gradingPartId ?? part.id))?.id ?? 'root') === context)
        for (const part of direct) children.set(`part:${part.gradingPartId ?? part.id}`, partResults[part.gradingPartId ?? part.id])
        if (children.size && [...children.values()].every((value) => value === absentOptional)) {
            if (context !== 'root') {
                groupResults[context] = null
                groupSteps[context] = ''
            }
            return absentOptional
        }
        const adjustments = direct.filter((part) => ['sign_adjust', 'sign_points'].includes(part.points_assessment_mode))
        let result = null
        let step = ''
        if (adjustments.length) {
            if (adjustments.length === 1 && children.size === 2) {
                const part = adjustments[0]
                const id = part.gradingPartId ?? part.id
                children.delete(`part:${id}`)
                const base = [...children.values()][0]
                const balance = simulationSignBalance(part, valuesByEntry)
                    ?? (!part.is_required && (part.entries || []).every((entry) => !(valuesByEntry[entry.id] || []).length) ? fraction(0n) : null)
                const configuration = part.sign_adjustment
                if (part.points_assessment_mode === 'sign_points') {
                    const target = direct.find((candidate) => candidate !== part)
                    const optionalEmpty = partResults[id] === absentOptional
                    const newRule = configuration && Object.hasOwn(configuration, 'mode')
                    const fields = newRule ? ['value'] : ['improvement_factor', 'deterioration_factor']
                    const valid = configuration && Object.keys(configuration).length === 2 && (!newRule || ['fixed', 'percentage'].includes(configuration.mode)) && fields.every((field) => {
                        const value = decimal(configuration[field])
                        return value && value.numerator >= 0n
                    })
                    let points = target?.points_assessment_mode === 'sum_percent' ? simulationPointsResult(target.entries || [], valuesByEntry) : null
                    if (target?.points_assessment_mode === 'overall' && target.entries?.length && target.entries.every((entry) => entry.properties_mode === 'points' && (valuesByEntry[entry.id] || []).length === 1)) {
                        points = simulationPointsResult(target.entries, valuesByEntry)
                    }
                    if (balance && points && (valid || optionalEmpty) && target && base !== absentOptional) {
                        const achieved = decimal(points.achieved)
                        const maximum = decimal(points.maximum)
                        let factor = optionalEmpty ? fraction(0n) : decimal(newRule ? configuration.value : configuration[balance.numerator >= 0n ? 'improvement_factor' : 'deterioration_factor'])
                        if (newRule && configuration.mode === 'percentage') {
                            factor = fraction(maximum.numerator * factor.numerator, maximum.denominator * factor.denominator * 100n)
                        }
                        const delta = fraction(balance.numerator * factor.numerator, balance.denominator * factor.denominator)
                        const raw = add(achieved, delta)
                        const adjusted = compare(raw, fraction(0n)) < 0 ? fraction(0n) : compare(raw, maximum) > 0 ? maximum : raw
                        const percent = fraction(adjusted.numerator * maximum.denominator * 100n, adjusted.denominator * maximum.numerator)
                        let grade = null
                        if (target.points_assessment_mode === 'sum_percent' && base) {
                            grade = standardPercentageGrades.find((band) => compare(percent, decimal(band.min)) >= 0)?.grade ?? 5
                        } else if (target.points_assessment_mode === 'overall') {
                            const thresholds = [1, 2, 3, 4].map((number) => decimal(target.overall_points_grade_thresholds?.[number]))
                            if (thresholds.every((value, index) => value && value.numerator >= 0n && compare(value, maximum) <= 0 && (index === 0 || compare(thresholds[index - 1], value) > 0))) {
                                grade = thresholds.findIndex((value) => compare(adjusted, value) >= 0) + 1 || 5
                            }
                        }
                        if (grade !== null) {
                            result = decimal(grade)
                            partResults[id] = result
                            const targetId = target.gradingPartId ?? target.id
                            partResults[targetId] = result
                            const formattedPercent = display(percent)
                            pointSummaries[targetId] = `${display(adjusted)} / ${display(maximum)} Punkte · ${formattedPercent.includes('/') ? `≈ ${displayRounded(percent)}` : formattedPercent} % · Note ${grade}`
                            partSteps[targetId] = 'Nach Anpassung durch den Plus-Minus-Saldo'
                            step = `${display(achieved)} / ${display(maximum)} Punkte; Saldo ${display(balance)} × ${display(factor)} = ${display(delta)}; angepasst ${display(adjusted)} / ${display(maximum)} Punkte → Note ${display(result)}`
                            partSteps[id] = step
                        }
                    }
                } else {
                    const fields = ['improvement_factor', 'max_improvement', 'deterioration_factor', 'max_deterioration']
                    const valid = configuration && Object.keys(configuration).length === 4 && fields.every((field) => {
                        const value = decimal(configuration[field])
                        return value && value.numerator >= 0n
                    })
                    if (base && base !== absentOptional && balance && valid && compare(base, fraction(1n)) >= 0 && compare(base, fraction(5n)) <= 0) {
                        const positive = balance.numerator >= 0n
                        const factor = decimal(configuration[positive ? 'improvement_factor' : 'deterioration_factor'])
                        const cap = decimal(configuration[positive ? 'max_improvement' : 'max_deterioration'])
                        const amount = fraction((balance.numerator < 0n ? -balance.numerator : balance.numerator) * factor.numerator, balance.denominator * factor.denominator)
                        const limited = compare(amount, cap) > 0 ? cap : amount
                        const raw = add(base, fraction(limited.numerator * (positive ? -1n : 1n), limited.denominator))
                        result = compare(raw, fraction(1n)) < 0 ? fraction(1n) : compare(raw, fraction(5n)) > 0 ? fraction(5n) : raw
                        partResults[id] = result
                        step = `Basisnote ${display(base)}; Saldo ${display(balance)} × ${display(factor)} = ${display(amount)}${compare(amount, limited) !== 0 ? `; angewandt ${display(limited)}` : ''}. ${display(base)} ${positive ? '−' : '+'} ${display(limited)} = ${display(raw)}${compare(raw, result) !== 0 ? ` → Note ${display(result)}` : ''}`
                        partSteps[id] = step
                    } else if (base && base !== absentOptional && partResults[id] === absentOptional) {
                        result = base
                        partResults[id] = base
                        partSteps[id] = `Basisnote ${display(base)}; Saldo 0 → Note ${display(base)}`
                    }
                }
            }
        } else {
            const currentGroup = context === 'root' ? null : groups.find((group) => group.id === context)
            const groupRule = currentGroup ? explicitPointsGroupRule(currentGroup) : null
            const subtreeParts = groupRule ? groupSubtreeParts(context, parts, groups) : []
            if (groupRule && isPurePointsSubtree(subtreeParts)) {
                const totals = pointsGroupTotals(subtreeParts, valuesByEntry)
                if (totals?.absent) {
                    groupResults[context] = null
                    groupSteps[context] = ''
                    return absentOptional
                }
                if (totals) {
                    const percent = fraction(totals.achieved.numerator * totals.maximum.denominator * 100n,
                        totals.achieved.denominator * totals.maximum.numerator)
                    const grade = pointsGroupGrade(percent, groupRule)
                    result = fraction(BigInt(grade))
                    const percentage = display(percent)
                    step = `${display(totals.achieved)} / ${display(totals.maximum)} Punkte · ${percentage.includes('/') ? `≈ ${displayRounded(percent)}` : percentage} % → Note ${grade}`
                }
            } else {
                const weights = context === 'root' ? rootWeights : groups.find((group) => group.id === context)?.weights
                if (context === 'root' && !weights && children.size === 1) {
                    result = [...children.values()][0]
                    singleRootResult = true
                }
                else if (weights?.length === children.size && children.size) {
                    const seen = new Set()
                    const terms = []
                    const factors = []
                    for (const row of weights) {
                        const key = row.group_id ? `group:${row.group_id}` : `part:${row.part_id}`
                        const grade = children.get(key)
                        const weight = decimal(row.weight)
                        if (seen.has(key) || !grade || !weight || weight.numerator <= 0n) return null
                        seen.add(key)
                        if (grade === absentOptional) continue
                        factors.push(weight)
                        terms.push(fraction(grade.numerator * weight.numerator, grade.denominator * weight.denominator))
                    }
                    if (!terms.length) {
                        if (context !== 'root') {
                            groupResults[context] = null
                            groupSteps[context] = ''
                        }
                        return absentOptional
                    }
                    const usedWeights = weights.filter((row) => children.get(row.group_id ? `group:${row.group_id}` : `part:${row.part_id}`) !== absentOptional)
                    const total = sum(terms)
                    const weightsTotal = sum(factors)
                    result = fraction(total.numerator * weightsTotal.denominator, total.denominator * weightsTotal.numerator)
                    if (usedWeights.length === 1) {
                        step = `Einziger Bewertungsbaustein: ${display(result)}`
                        if (context === 'root') singleRootResult = true
                    } else {
                        step = `(${usedWeights.map((row) => `${display(children.get(row.group_id ? `group:${row.group_id}` : `part:${row.part_id}`))} × ${display(decimal(row.weight))}`).join(' + ')}) / ${display(weightsTotal)} = ${display(result)}`
                    }
                    if (context === 'root' && usedWeights.length > 1) {
                        const operands = usedWeights.map((row) => {
                            const grade = display(children.get(row.group_id ? `group:${row.group_id}` : `part:${row.part_id}`))
                            return `${display(decimal(row.weight))} × ${grade.includes('/') ? `(${grade})` : grade}`
                        })
                        const numerator = display(total)
                        step = `(${operands.join(' + ')}) / ${display(weightsTotal)} = ${numerator.includes('/') ? `(${numerator})` : numerator} / ${display(weightsTotal)} ${display(result).includes('/') ? '≈' : '='} ${displayExpansion(result)}`
                    }
                }
            }
        }
        if (context !== 'root') {
            groupResults[context] = result ? compare(decimal(displayRounded(result)), result) === 0 ? displayRounded(result) : `≈ ${displayRounded(result)}` : null
            groupSteps[context] = adjustments.length ? '' : step
        } else {
            rootStep = step
        }
        return result
    }
    const roundGrade = (value) => String((value.numerator * 2n + value.denominator) / (value.denominator * 2n))
    const resolvedTotal = resolve('root')
    const total = resolvedTotal === absentOptional ? null : resolvedTotal
    return { parts: Object.fromEntries(parts.map((part) => {
        const id = part.gradingPartId ?? part.id
        const value = partResults[id]
        return [id, value && value !== absentOptional ? display(value) : null]
    })), groups: groupResults, groupSteps, partSteps, pointSummaries, total: total ? roundGrade(total) : null,
    totalStep: total && !(singleRootResult && total.denominator === 1n) ? `${rootStep || `Rechenwert ${display(total)}`}; kaufmännisch → Note ${roundGrade(total)}` : '' }
}

export function simulationPartExplanation(part, valuesByEntry) {
    const grade = simulationPartGrade(part, valuesByEntry)
    if (grade === null) return ''
    if (part.points_assessment_mode === 'sum_percent') {
        const points = simulationPointsResult(part.entries || [], valuesByEntry)
        const band = standardPercentageGrades.find((item) => String(item.grade) === points.grade)
        return `${band?.min > 0 ? `ab ${String(band.min).replace('.', ',')} %` : 'unter 50 %'} → Note ${points.grade}`
    }
    if (part.points_assessment_mode === 'sign_grade') {
        const balance = simulationSignBalance(part, valuesByEntry)
        return `Saldo ${display(balance)}; ${grade === '5' ? `unter Grenze ${part.sign_grade_thresholds[4]} für Note 4` : `Grenze ${part.sign_grade_thresholds[grade]} erreicht`} → Note ${grade}`
    }
    const entry = part.entries?.[0]
    const values = valuesByEntry[entry?.id] || []
    const configuration = entry?.standard_grade_occurrences
    if (configuration?.mode === 'single') return `Einzelübernahme: ${values[0]} → Note ${grade}`
    if (configuration?.mean?.mode === 'equal') return `(${values.join(' + ')}) / ${values.length} = ${grade}`
    if (configuration?.mean?.mode === 'weighted') return `(${values.map((value, index) => `${value} × ${display(decimal(configuration.mean.weights[index]))}`).join(' + ')}) / 100 = ${grade}`
    return ''
}

export function simulationPartSummary(part, valuesByEntry, grade = simulationPartGrade(part, valuesByEntry)) {
    if (part.points_assessment_mode === 'sum_percent') {
        const points = simulationPointsResult(part.entries || [], valuesByEntry)
        return points ? `${points.achieved} / ${points.maximum} Punkte · ${points.percentage} % · Note ${points.grade}` : '–'
    }
    if (['plus_minus', 'sign_grade', 'sign_adjust', 'sign_points'].includes(part.points_assessment_mode)) {
        const balance = simulationSignBalance(part, valuesByEntry)
        const saldo = balance ? `Saldo ${balance.numerator > 0n ? '+' : ''}${display(balance)}` : 'Saldo –'
        return ['sign_adjust', 'sign_points'].includes(part.points_assessment_mode) ? saldo : `${saldo} · Note ${grade ?? '–'}`
    }
    return grade ?? '–'
}

export function simulationEntryGrade(entry, part, valuesByEntry) {
    const values = valuesByEntry[entry.id] || []
    if (!values.length || !entry.has_properties) return null
    if (entry.properties_mode === 'points' && part?.points_assessment_mode === 'sum_percent') {
        return pointsResult([entry], valuesByEntry)
    }
    if (simulationPropertyMode(entry) !== 'grades' || values.some((value) => !/^[1-5]$/.test(value))) return null
    const configuration = entry.standard_grade_occurrences
    if (!configuration && part?.points_assessment_mode === 'individual') {
        return display(fraction(values.reduce((total, value) => total + BigInt(value), 0n), BigInt(values.length)))
    }
    if (configuration?.mode === 'single') return values.length === 1 ? values[0] : null
    if (part?.points_assessment_mode !== 'grade_mean' || configuration?.mode !== 'fixed'
        || !Number.isSafeInteger(configuration.count) || configuration.count < 2 || values.length !== configuration.count) return null
    if (configuration.mean?.mode === 'equal') {
        return display(fraction(values.reduce((total, value) => total + BigInt(value), 0n), BigInt(values.length)))
    }
    if (configuration.mean?.mode !== 'weighted' || configuration.mean.weights?.length !== values.length) return null
    const weights = configuration.mean.weights.map(decimal)
    if (weights.some((weight) => !weight || weight.numerator < 0n || compare(weight, fraction(100n)) > 0)
        || compare(sum(weights), fraction(100n)) !== 0) return null
    const weighted = sum(values.map((value, index) => fraction(BigInt(value) * weights[index].numerator, weights[index].denominator)))
    return display(fraction(weighted.numerator, weighted.denominator * 100n))
}

export function simulationPartGrade(part, valuesByEntry) {
    const entries = part.entries || []
    if (part.points_assessment_mode === 'sum_percent') return pointsResult(entries, valuesByEntry)
    if (entries.length === 1 && simulationPropertyMode(entries[0]) === 'grades') {
        return simulationEntryGrade(entries[0], part, valuesByEntry)
    }
    if (part.points_assessment_mode !== 'sign_grade') return null
    const thresholds = part.sign_grade_thresholds
    if (!thresholds || Object.keys(thresholds).length !== 4
        || [4, 3, 2, 1].some((grade) => !Number.isSafeInteger(thresholds[grade])
            || (grade < 4 && thresholds[grade] <= thresholds[grade + 1]))) return null
    const balance = simulationSignBalance(part, valuesByEntry)
    if (!balance) return null
    return String([1, 2, 3, 4].find((grade) => compare(balance, fraction(BigInt(thresholds[grade]))) >= 0) ?? 5)
}
