export const textProfiles = {
    first_name: 'Vorname', last_name: 'Nachname', name: 'Vollständiger Name', email: 'Beispiel-E-Mail',
    street: 'Straße und Hausnummer', postcode: 'Postleitzahl', city: 'Ort', company: 'Firma', word: 'Wort', sentence: 'Kurzer Text',
}

const valueProfiles = {
    integer: 'Ganze Zahl', decimal: 'Kommazahl', boolean: 'Ja / Nein', date: 'Datum', time: 'Uhrzeit',
    datetime: 'Datum und Uhrzeit', year: 'Jahreszahl', hex: 'Binärwert (Hex)',
}

const commonProfiles = { fixed: 'Fester Wert', choices: 'Aus eigener Liste wählen' }
const inferredTextProfiles = [
    [/mail/, 'email'], [/vorname|first.?name|given.?name/, 'first_name'], [/nachname|last.?name|surname/, 'last_name'],
    [/firma|company|unternehmen/, 'company'], [/name/, 'name'], [/ort|stadt|city/, 'city'],
    [/strasse|straße|street|adresse|address/, 'street'], [/plz|post.?code|zip/, 'postcode'],
    [/notiz|beschreibung|note|description/, 'sentence'],
]

export function sampleField(field) {
    const type = field.type.trim().toUpperCase()
    const typeName = /^[A-Z]+/.exec(type)?.[0] ?? ''
    const length = /^(VAR)?CHAR\s*\(\s*(\d+)\s*\)/.exec(type)
    const maxLength = length ? Number(length[2]) : 120
    const exactLength = length && !length[1] ? maxLength : null
    let options = textProfiles
    let kind = inferredTextProfiles.find(([pattern]) => pattern.test(field.name.toLowerCase()))?.[1] ?? 'word'
    let minimum = 0
    let maximum = 1000
    if (typeName !== 'YEAR' && type.includes('INT')) {
        options = { integer: valueProfiles.integer, sequence: 'Fortlaufende Zahl' }
        kind = field.primary ? 'sequence' : 'integer'
        if (typeName === 'TINYINT') maximum = 127
    } else if (['REAL', 'FLOAT', 'DOUBLE', 'NUMERIC', 'DECIMAL'].includes(typeName)) {
        options = { decimal: valueProfiles.decimal, integer: valueProfiles.integer }
        kind = 'decimal'
    } else if (Object.hasOwn(valueProfiles, typeName.toLowerCase()) || typeName === 'TIMESTAMP' || typeName === 'BLOB') {
        kind = ({ TIMESTAMP: 'datetime', BLOB: 'hex' })[typeName] ?? typeName.toLowerCase()
        options = { [kind]: valueProfiles[kind] }
        if (kind === 'year') {
            minimum = 1950
            maximum = new Date().getFullYear()
        }
    } else if (typeName === 'ENUM' || typeName === 'JSON' || (exactLength ?? 0) > 240) {
        options = {}
        kind = typeName === 'ENUM' ? 'choices' : 'fixed'
    }

    const usesDefault = field.automatic || field.generated || field.fallback !== null && field.fallback !== undefined
    return {
        field, kind: usesDefault ? 'omit' : kind,
        min: minimum, max: maximum, start: 1, fixed: '', choices: '', maxLength, exactLength,
        options: {
            ...options, ...commonProfiles, omit: field.automatic ? 'SQLite vergibt die ID' : 'Nicht befüllen / SQL-Standard',
            ...(!field.required && !field.primary && !field.automatic ? { null: 'NULL setzen' } : {}),
        },
    }
}

export function buildSamplePlan(columns, count) {
    const profiles = []
    const entries = columns.map(column => {
        const name = column.field.name
        const entry = { name, kind: column.kind, field: column.field }
        if (column.kind === 'omit' || column.kind === 'null') return entry
        if (column.kind === 'fixed') return { ...entry, value: column.fixed }
        if (column.kind === 'sequence') {
            if (!Number.isSafeInteger(column.start) || !Number.isSafeInteger(column.start + count - 1)) {
                throw new Error(`„${name}“ braucht einen ganzzahligen Startwert.`)
            }
            return { ...entry, start: column.start }
        }
        if (column.kind === 'choices') {
            const choices = [...new Set(column.choices.split('\n').map(value => value.trim()).filter(Boolean))]
            if (choices.length === 0) throw new Error(`Gib mindestens einen Auswahlwert für „${name}“ ein.`)
            const profileIndex = profiles.push({ kind: 'integer', min: 0, max: choices.length - 1 }) - 1
            return { ...entry, choices, profileIndex }
        }

        const profile = { kind: column.kind }
        if (Object.hasOwn(textProfiles, column.kind)) profile.limit = Math.min(column.maxLength, 240)
        if (['integer', 'decimal', 'year'].includes(column.kind)) {
            if (![column.min, column.max].every(value => Number.isInteger(value) && Math.abs(value) <= 2147483647)
                || column.min > column.max) {
                throw new Error(`Prüfe Unter- und Obergrenze für „${name}“.`)
            }
            profile.min = column.min
            profile.max = column.max
        }
        const profileIndex = profiles.push(profile) - 1
        return { ...entry, profileIndex, exactLength: column.exactLength }
    })
    return { profiles, entries }
}

export function assembleSampleRows(entries, generatedRows, count) {
    return Array.from({ length: count }, (_, rowIndex) => entries.map(entry => {
        const { name, kind } = entry
        if (kind === 'omit' || kind === 'null') return { name, mode: kind }
        if (kind === 'fixed') return { name, mode: 'value', value: entry.value }
        if (kind === 'sequence') return { name, mode: 'value', value: String(entry.start + rowIndex) }
        const generated = generatedRows[rowIndex]?.[entry.profileIndex]
        if (typeof generated !== 'string') throw new Error('Die Antwort enthält nicht alle Beispielwerte.')
        const value = kind === 'choices'
            ? entry.choices[Number(generated)]
            : generated + (entry.exactLength ? ' '.repeat(Math.max(0, entry.exactLength - [...generated].length)) : '')
        if (typeof value !== 'string') throw new Error('Die Antwort enthält einen ungültigen Auswahlwert.')
        return { name, mode: 'value', value }
    }))
}
