import { columnType, quoteIdentifier } from './databaseWorkshopSchema'

const sqlToken = /--[^\r\n]*|\/\*[\s\S]*?\*\/|'(?:''|[^'])*'|"(?:""|[^"])*"|`(?:``|[^`])*`|\[[^\]]*\]|[\p{L}_][\p{L}\p{N}_$]*|[^\s]/gu

function tokens(sql) {
    return [...sql.matchAll(sqlToken)].filter(([text]) => !text.startsWith('--') && !text.startsWith('/*'))
        .map(({ 0: text, index }) => ({
            text, word: /^[a-z_]+$/i.test(text) ? text.toUpperCase() : '',
            start: index, end: index + text.length,
        }))
}

function identifierText({ text }) {
    if (text.startsWith('[')) return text.slice(1, -1)
    if (/^["'`]/.test(text)) return text.slice(1, -1).replaceAll(text[0].repeat(2), text[0])
    return text
}

function tableDefinition(sql) {
    const parts = tokens(sql)
    const opening = parts.findIndex(token => token.text === '(')
    if (opening < 0 || parts[0]?.word !== 'CREATE' || parts[1]?.word !== 'TABLE') return null
    const definitions = []
    let depth = 1
    let start = parts[opening].end
    for (const token of parts.slice(opening + 1)) {
        if (token.text === '(') depth++
        if (token.text === ')') depth--
        if (depth === 0 || (depth === 1 && token.text === ',')) {
            definitions.push(sql.slice(start, token.start).trim())
            start = token.end
        }
        if (depth === 0) {
            const suffix = sql.slice(token.end).trim().replace(/;$/, '')
            if (!/^(?:(?:STRICT|WITHOUT\s+ROWID)(?:\s*,\s*(?:STRICT|WITHOUT\s+ROWID))?)?$/i.test(suffix)) return null
            return { definitions, suffix }
        }
    }
    return null
}

function topLevel(definition) {
    const result = []
    let depth = 0
    for (const token of tokens(definition)) {
        if (token.text === ')') {
            depth--
            if (depth === 0) {
                const group = result.at(-1)
                group.end = token.end
                group.text = definition.slice(group.start, token.end)
            }
            continue
        }
        if (depth === 0) result.push(token)
        if (token.text === '(') depth++
    }
    return result
}

function matchWords(parts, words, start = 1) {
    return parts.findIndex((_, index) => index >= start && words.every((word, offset) => parts[index + offset]?.word === word))
}

function primaryDefinitions(definitions) {
    return definitions.flatMap((definition, part) => {
        const parts = topLevel(definition)
        const start = parts[0]?.word === 'CONSTRAINT' ? 2 : 0
        const tableKey = matchWords(parts, ['PRIMARY', 'KEY'], start) === start
        const index = tableKey ? start : matchWords(parts, ['PRIMARY', 'KEY'])
        if (index < 0) return []
        const group = tableKey ? parts[index + 2] : null
        const keyParts = group ? tokens(group.text).slice(1, -1) : parts.slice(index + 2)
        let length = group ? keyParts.length : 0
        if (!group) {
            if (['ASC', 'DESC'].includes(keyParts[length]?.word)) length++
            if (matchWords(keyParts, ['ON', 'CONFLICT'], 0) === length) length += 3
            if (keyParts[length]?.word === 'AUTOINCREMENT') length++
        }
        const automatic = keyParts.slice(0, length).find(token => token.word === 'AUTOINCREMENT')
        return [{ part, parts, index, group, keyParts, length, automatic }]
    })
}

export function hasAutoIncrement(sql) {
    const definition = tableDefinition(sql ?? '')
    return Boolean(definition && primaryDefinitions(definition.definitions).some(key => key.automatic))
}

export function sqlReferences(sql, names) {
    return tokens(sql).some(token => !token.text.startsWith("'") && names.has(identifierText(token).toLowerCase()))
}

export function hasImplicitJoin(sql) {
    const parts = tokens(sql)
    return parts.some((token, index) => (token.word === 'USING' && parts[index + 1]?.text === '(') ||
        (token.word === 'NATURAL' && parts.slice(index + 1, index + 4).some(part => part.word === 'JOIN')))
}

function replaceSpan(text, start, end, replacement = '') {
    return `${text.slice(0, start)}${replacement}${text.slice(end)}`
}

function defaultClause(parts) {
    const index = parts.findIndex((token, position) => position > 0 && token.word === 'DEFAULT' && parts[position - 1].word !== 'SET')
    if (index < 0) return null
    return { start: parts[index].start, valueStart: parts[index + 1]?.start }
}

function validDefault(value) {
    return /^(?:NULL|TRUE|FALSE|CURRENT_(?:DATE|TIME|TIMESTAMP)|'(?:''|[^'])*'|X'(?:[\da-f]{2})*'|[+-]?(?:\d+(?:\.\d*)?|\.\d+)(?:E[+-]?\d+)?)$/i.test(value)
}

function changeDefault(definition, field, fallback) {
    if (fallback !== '' && !validDefault(fallback)) {
        throw new Error("Gib einen einfachen Standardwert ein, etwa 0, 'Offen', NULL oder CURRENT_DATE.")
    }
    const parts = topLevel(definition)
    if (field.fallback === null) return `${definition}\n DEFAULT ${fallback}`
    const clause = defaultClause(parts)
    if (!clause || !definition.startsWith(field.fallback, clause.valueStart)) {
        throw new Error('Der vorhandene Standardausdruck lässt sich hier nicht sicher ersetzen.')
    }
    const end = clause.valueStart + field.fallback.length
    const clauseIndex = parts.findIndex(token => token.start === clause.start)
    const name = parts[clauseIndex - 2]?.word === 'CONSTRAINT' ? parts[clauseIndex - 2] : null
    return fallback ? replaceSpan(definition, clause.valueStart, end, fallback)
        : replaceSpan(definition, name?.start ?? clause.start, end)
}

function changeUnique(definition, unique) {
    if (unique) return `${definition}\n UNIQUE`
    const parts = topLevel(definition)
    const index = matchWords(parts, ['UNIQUE'])
    if (index < 0) throw new Error('Die Eindeutigkeit wird durch eine separate Regel oder einen Index festgelegt.')
    const start = parts[index - 2]?.word === 'CONSTRAINT' ? parts[index - 2] : parts[index]
    const end = matchWords(parts, ['ON', 'CONFLICT'], index + 1) === index + 1 ? parts[index + 3] : parts[index]
    return replaceSpan(definition, start.start, end.end)
}

function workshopTypeCheck(definition, field) {
    const [base] = /^[A-Z]*/.exec(field.type.toUpperCase())
    if (!['VARCHAR', 'CHAR', 'BOOLEAN', 'JSON', 'TINYINT', 'SMALLINT', 'YEAR', 'ENUM'].includes(base)) return null
    const parts = topLevel(definition)
    const identifier = quoteIdentifier(field.name)
    for (let index = 1; index < parts.length - 1; index++) {
        if (parts[index].word !== 'CHECK' || parts[index - 2]?.word === 'CONSTRAINT') continue
        const group = parts[index + 1]
        let args = field.type.match(/\(([^)]+)\)/)?.[1] ?? ''
        if (base === 'ENUM') {
            const values = tokens(group.text).slice(4, -2).filter(token => token.text !== ',')
            if (!values.length || values.some(token => !token.text.startsWith("'"))) continue
            args = values.map(identifierText).join(',')
        }
        let check
        try {
            check = topLevel(columnType({ ...field, type: base, args }, identifier)).at(-1)?.text
        } catch { continue }
        if (group.text === check) return { start: parts[index].start, end: group.end }
    }
    return null
}

function changeType(definition, field, type, args) {
    const previousCheck = workshopTypeCheck(definition, field)
    if (previousCheck) definition = replaceSpan(definition, previousCheck.start, previousCheck.end)
    const parts = topLevel(definition)
    const firstConstraint = parts.findIndex((token, index) => index > 0 &&
        ['CONSTRAINT', 'PRIMARY', 'NOT', 'NULL', 'UNIQUE', 'CHECK', 'DEFAULT', 'COLLATE', 'REFERENCES', 'GENERATED', 'AS'].includes(token.word))
    const end = firstConstraint < 0 ? parts.at(-1).end : parts[firstConstraint - 1].end
    return replaceSpan(definition, parts[0].end, end, ` ${columnType({ name: field.name, type, args }, quoteIdentifier(field.name))}`)
}

function changeKey(definitions, index, field, changes, enableAutomatic) {
    const [existing] = primaryDefinitions(definitions)
    if (changes.primary === false) {
        if (existing.group) {
            definitions.splice(existing.part, 1)
        } else {
            const { parts, index: start, length } = existing
            const first = parts[start - 2]?.word === 'CONSTRAINT' ? parts[start - 2] : parts[start]
            definitions[index] = replaceSpan(definitions[index], first.start, parts[start + 1 + length].end)
        }
    } else if (changes.primary === true) {
        const newType = changes.type ?? field.type.toUpperCase()
        definitions[index] += `\n PRIMARY KEY${enableAutomatic ? ' AUTOINCREMENT' : ''}`
        if (newType !== 'INTEGER' && !field.required) definitions[index] += ' NOT NULL'
    } else if (changes.autoIncrement !== undefined && changes.autoIncrement !== field.autoIncrement) {
        const { parts, index: start, group, automatic, length, part } = existing
        if (group) {
            const position = group.end - 1
            definitions[part] = enableAutomatic ? replaceSpan(definitions[part], position, position, ' AUTOINCREMENT')
                : replaceSpan(definitions[part], group.start + automatic.start, group.start + automatic.end)
        } else if (enableAutomatic) {
            const position = parts[start + 1 + length].end
            definitions[part] = replaceSpan(definitions[part], position, position, ' AUTOINCREMENT')
        } else {
            definitions[part] = replaceSpan(definitions[part], automatic.start, automatic.end)
        }
    }
}

export function rebuildDefinition(sql, snapshot, field, changes, temporaryName) {
    const definition = tableDefinition(sql)
    if (!definition) throw new Error('Diese SQL-Tabellendefinition lässt sich im Formular nicht sicher umbauen.')
    const { definitions, suffix } = definition
    const index = definitions.findIndex(part => identifierText(tokens(part)[0]) === field.name)
    if (index < 0) throw new Error('Das Feld wurde in der SQL-Definition nicht eindeutig gefunden.')

    const primary = changes.primary ?? Boolean(field.primary)
    const type = changes.type ?? field.type.toUpperCase()
    const autoIncrement = changes.autoIncrement ?? field.autoIncrement
    if (changes.primary !== undefined && snapshot.primaryCount > Number(Boolean(field.primary))) {
        throw new Error('Diese Tabelle hat einen weiteren Primärschlüssel. Änderungen an solchen Schlüsseln gehören in den SQL-Editor.')
    }
    if (autoIncrement && (!primary || type !== 'INTEGER' || snapshot.withoutRowid ||
        snapshot.primaryCount > Number(Boolean(field.primary)) || (field.primary && !changes.type && !field.automatic))) {
        throw new Error('Auto-Increment ist nur für ein einzelnes INTEGER-Feld als Primärschlüssel möglich.')
    }
    if (changes.type !== undefined) definitions[index] = changeType(definitions[index], field, changes.type, changes.args ?? '')
    if (changes.unique === false && matchWords(topLevel(definitions[index]), ['UNIQUE']) < 0) {
        const tableUnique = definitions.findIndex(part => {
            const parts = topLevel(part)
            const start = parts[0]?.word === 'CONSTRAINT' ? 2 : 0
            if (parts[start]?.word !== 'UNIQUE' || !parts[start + 1]?.text.startsWith('(')) return false
            const columns = tokens(parts[start + 1].text).slice(1, -1)
            return columns.length === 1 && identifierText(columns[0]) === field.name
        })
        if (tableUnique < 0) throw new Error('Die Eindeutigkeit wird durch eine separate Regel oder einen Index festgelegt.')
        definitions.splice(tableUnique, 1)
    } else if (changes.unique !== undefined) {
        definitions[index] = changeUnique(definitions[index], changes.unique)
    }
    if (changes.fallback !== undefined) definitions[index] = changeDefault(definitions[index], field, changes.fallback)
    if (changes.primary !== undefined || changes.autoIncrement !== undefined) {
        if (field.primary && !primaryDefinitions(definitions).length) throw new Error('Diese Primärschlüsselregel lässt sich nicht sicher bearbeiten.')
        changeKey(definitions, index, field, changes, autoIncrement)
    }
    return `CREATE TABLE main.${quoteIdentifier(temporaryName)} (\n${definitions.join('\n, ')}\n) ${suffix}`
}
