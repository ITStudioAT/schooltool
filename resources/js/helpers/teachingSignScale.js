const SPECIAL_SIGN_PROPERTIES = ['NA', 'VL', 'F']

function numericEvaluation(value) {
    if (value === null || value === undefined || typeof value === 'boolean') return null
    if (typeof value === 'string' && value.trim() === '') return null
    const parsed = Number(String(value).replace(',', '.'))
    return Number.isFinite(parsed) ? parsed : null
}

export function hasFixedSignScale(definition) {
    if (!definition || typeof definition !== 'object') return false
    if (definition.category !== undefined && definition.category !== 'Benotung') return false
    if (definition.has_properties === false) return false

    return definition.properties_mode === 'plus_minus' && Array.isArray(definition.sign_scale)
}

export function teachingSignScaleItems(signScale) {
    const steps = (Array.isArray(signScale) ? signScale : [])
        .map((item, index) => ({
            property: String(item?.property ?? '').trim(),
            evaluation: numericEvaluation(item?.evaluation),
            index,
        }))
        .filter((step) => step.property
            && step.evaluation !== null
            && !['+', '-', ...SPECIAL_SIGN_PROPERTIES].includes(step.property))
        .sort((left, right) => right.evaluation - left.evaluation || left.index - right.index)

    const seenProperties = new Set()
    const uniqueSteps = steps.filter((step) => {
        if (seenProperties.has(step.property)) return false
        seenProperties.add(step.property)
        return true
    })

    return [
        { property: '+', evaluation: 1 },
        ...uniqueSteps,
        { property: '-', evaluation: -1 },
    ]
        .sort((left, right) => right.evaluation - left.evaluation)
        .map((step) => ({ title: step.property, value: step.property }))
}

export function hasUnlistedGradeValue(value, items = [], specialItems = []) {
    const grade = String(value ?? '').trim()
    if (!grade) return false

    const listedValues = [...items, ...specialItems].map((item) => String(item?.value ?? '').trim())

    return !listedValues.includes(grade)
}
