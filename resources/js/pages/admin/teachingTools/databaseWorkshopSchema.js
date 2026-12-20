export const columnTypes = [
    { key: 'INTEGER', description: 'Ganze Zahl von −2⁶³ bis 2⁶³ − 1.' },
    { key: 'TINYINT', description: 'Kleine ganze Zahl von −128 bis 127. Ein CHECK prüft den Bereich.' },
    { key: 'SMALLINT', description: 'Ganze Zahl von −32.768 bis 32.767. Ein CHECK prüft den Bereich.' },
    { key: 'BIGINT', description: 'Ganze Zahl im selben 64-Bit-Wertebereich wie INTEGER.' },
    { key: 'TEXT', description: 'Text beliebiger Länge.' },
    { key: 'VARCHAR', args: '80', description: 'Text mit Zeichenlimit. Ein CHECK prüft die Länge.' },
    { key: 'CHAR', args: '2', description: 'Text mit genau dieser Anzahl an Zeichen.' },
    { key: 'REAL', description: 'Fließkommazahl, etwa für Messwerte.' },
    { key: 'FLOAT', description: 'Fließkommazahl. SQLite behandelt FLOAT wie REAL.' },
    { key: 'DOUBLE', description: 'Fließkommazahl. SQLite behandelt DOUBLE wie REAL.' },
    { key: 'NUMERIC', description: 'SQLite speichert passende Eingaben als Ganz- oder Kommazahl.' },
    { key: 'DECIMAL', args: '7,2', description: 'Zahlenfeld mit numerischer Affinität. SQLite erzwingt Stellenzahl und Nachkommastellen nicht.' },
    { key: 'BOOLEAN', description: '0 für Nein, 1 für Ja. Ein CHECK erlaubt diese beiden Werte.' },
    { key: 'DATE', description: 'Ein Datum als Text, etwa 2025-09-10.' },
    { key: 'TIME', description: 'Eine Uhrzeit als Text, etwa 14:30:00.' },
    { key: 'DATETIME', description: 'Datum und Uhrzeit als Text, etwa 2025-09-10 14:30:00.' },
    { key: 'TIMESTAMP', description: 'Zeitpunkt als Text, etwa 2025-09-10 14:30:00. SQLite rechnet die Zeitzone nicht automatisch um.' },
    { key: 'YEAR', description: 'Eine vierstellige Jahreszahl von 1000 bis 9999.' },
    { key: 'JSON', description: 'Strukturierter Text, etwa ["de","en"]. SQLite prüft die JSON-Schreibweise.' },
    { key: 'ENUM', args: 'Bild, Ton, Licht', description: 'Text mit einer festen Auswahl. Trenne die erlaubten Werte durch Kommas.' },
    { key: 'BLOB', description: 'Binärdaten. Im Formular gibst du die Bytes als Hexadezimaltext ein, etwa 89504E47.' },
]

export const maxDatabaseSize = 16 * 1024 * 1024
export const recordPageSize = 30

export function quoteIdentifier(value) {
    if (typeof value !== 'string' || value.length === 0 || value.includes('\0')) {
        throw new Error('Der Tabellen- oder Feldname fehlt oder enthält ein ungültiges Zeichen.')
    }
    return `"${value.replaceAll('"', '""')}"`
}

function quoteText(value) {
    return `'${value.replaceAll("'", "''")}'`
}

export function columnType(column, identifier) {
    const type = column.type
    if (type === 'VARCHAR' || type === 'CHAR') {
        const size = Number(column.args.trim())
        if (!/^\d+$/.test(column.args.trim()) || !Number.isSafeInteger(size) || size < 1) {
            throw new Error(`Gib für ${column.name} eine positive Zeichenanzahl ein.`)
        }
        const comparison = type === 'CHAR' ? '=' : '<='
        return `${type}(${size}) CHECK (length(${identifier}) ${comparison} ${size})`
    }
    if (type === 'DECIMAL') {
        const parameters = /^(\d{1,2})\s*,\s*(\d{1,2})$/.exec(column.args.trim())
        if (!parameters || Number(parameters[1]) < 1 || Number(parameters[2]) > Number(parameters[1])) {
            throw new Error(`Gib für ${column.name} Gesamtstellen und Nachkommastellen an, etwa 7,2.`)
        }
        return `DECIMAL(${Number(parameters[1])},${Number(parameters[2])})`
    }
    if (type === 'ENUM') {
        const choices = [...new Set(column.args.split(',').map(choice => choice.trim()).filter(Boolean))]
        if (choices.length === 0 || choices.some(choice => choice.includes('\0'))) {
            throw new Error(`Gib mindestens einen erlaubten Wert für ${column.name} an.`)
        }
        return `ENUM TEXT CHECK (${identifier} IN (${choices.map(quoteText).join(', ')}))`
    }
    if (type === 'BOOLEAN') return `BOOLEAN CHECK (${identifier} IN (0, 1))`
    if (type === 'JSON') return `JSON TEXT CHECK (${identifier} IS NULL OR json_valid(${identifier}))`
    if (['DATE', 'TIME', 'DATETIME', 'TIMESTAMP'].includes(type)) return `${type} TEXT`
    const range = { TINYINT: [-128, 127], SMALLINT: [-32_768, 32_767], YEAR: [1000, 9999] }[type]
    if (range) {
        const [minimum, maximum] = range
        return `${type === 'YEAR' ? 'YEAR INTEGER' : type} CHECK (${identifier} IS NULL OR (typeof(${identifier}) = 'integer' AND ${identifier} BETWEEN ${minimum} AND ${maximum}))`
    }
    if (columnTypes.some(item => item.key === type)) return type
    throw new Error(`Wähle einen Datentyp für ${column.name}.`)
}

export function eligibleAutoIncrementColumn(primaryKeys) {
    return primaryKeys.length === 1 && primaryKeys[0].type === 'INTEGER' ? primaryKeys[0] : null
}

export function createTableSql(name, columns) {
    const table = quoteIdentifier(name.trim())
    if (columns.length === 0) throw new Error('Füge mindestens ein Feld hinzu.')
    const keys = columns.filter(column => column.primary)
    const autoIncrementColumn = eligibleAutoIncrementColumn(keys)
    if (columns.some(column => column.autoIncrement && column !== autoIncrementColumn)) {
        throw new Error('Auto-Increment ist nur für ein einzelnes INTEGER-Feld als Primärschlüssel möglich.')
    }
    const definitions = columns.map(column => {
        const identifier = quoteIdentifier(column.name.trim())
        const type = columnType(column, identifier)
        const primary = column.primary && keys.length === 1 ? ' PRIMARY KEY' : ''
        const autoIncrement = column.autoIncrement ? ' AUTOINCREMENT' : ''
        const required = column.required || (column.primary && !(primary && type === 'INTEGER')) ? ' NOT NULL' : ''
        return `${identifier} ${type}${primary}${autoIncrement}${required}${column.unique ? ' UNIQUE' : ''}`
    })
    if (keys.length > 1) definitions.push(`PRIMARY KEY (${keys.map(column => quoteIdentifier(column.name.trim())).join(', ')})`)
    return `CREATE TABLE ${table} (\n    ${definitions.join(',\n    ')}\n);`
}

export function recordValue(field, input) {
    const type = field.type.toUpperCase()
    if (type.includes('BLOB')) {
        const hex = input.replace(/\s/g, '')
        if (!/^(?:[\da-f]{2})*$/i.test(hex)) throw new Error(`${field.name}: Gib jeweils zwei Hex-Zeichen pro Byte ein.`)
        return Uint8Array.from(hex.match(/../g) ?? [], byte => Number.parseInt(byte, 16))
    }
    if (type === 'BOOLEAN') {
        if (input === '0' || input === '1') return Number(input)
        throw new Error(`${field.name}: Wähle Ja oder Nein.`)
    }
    if (type.includes('INT')) {
        if (/^[+-]?\d+$/.test(input.trim())) {
            const integer = BigInt(input.trim())
            if (integer >= -(2n ** 63n) && integer < 2n ** 63n) return integer
        }
        throw new Error(`${field.name}: Gib eine ganze Zahl im 64-Bit-Wertebereich ein.`)
    }
    if (/^(REAL|FLOAT|DOUBLE|NUMERIC|DECIMAL)/.test(type)) {
        const number = input.trim().replace(',', '.')
        if (!/^[+-]?(?:\d+(?:\.\d*)?|\.\d+)(?:e[+-]?\d+)?$/i.test(number) || !Number.isFinite(Number(number))) {
            throw new Error(`${field.name}: Gib eine gültige Zahl ein.`)
        }
        return number
    }
    return input
}

export function cellText(value) {
    if (value === null) return 'NULL'
    if (value instanceof Uint8Array) return `BLOB · ${value.length} Byte`
    if (typeof value === 'object' && 'blobLength' in value) return `BLOB · ${value.blobLength} Byte`
    const text = String(value)
    return text.length > 1000 ? `${text.slice(0, 1000)}…` : text
}

export function fieldText(value) {
    if (value === null) return ''
    if (value instanceof Uint8Array) return Array.from(value, byte => byte.toString(16).padStart(2, '0')).join('')
    return String(value)
}
