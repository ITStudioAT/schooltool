const integerRange = '−9.223.372.036.854.775.808 bis 9.223.372.036.854.775.807'
const finiteRealRange = 'ca. −1,798 × 10³⁰⁸ bis +1,798 × 10³⁰⁸ (endliche Werte)'

export const columnTypes = [
    { key: 'INTEGER', range: integerRange, description: 'Ganze Zahlen ohne Nachkommastellen, z. B. 24 Stück.' },
    {
        key: 'TINYINT', range: '−128 bis 127 mit Prüfregel',
        description: 'Kleine ganze Zahlen, z. B. 0 bis 10 Punkte. Die Werkstatt fügt neuen Feldern die Prüfregel hinzu.',
    },
    {
        key: 'SMALLINT', range: '−32.768 bis 32.767 mit Prüfregel',
        description: 'Ganze Zahlen, z. B. 240 Stück im Lager. Die Werkstatt fügt neuen Feldern die Prüfregel hinzu.',
    },
    {
        key: 'BIGINT', range: integerRange,
        description: 'Auch sehr große ganze Zahlen, z. B. 5120000000 als Dateigröße in Byte.',
    },
    { key: 'TEXT', description: 'Namen, Beschreibungen oder längere Notizen, z. B. „Lieferung am Montag“.' },
    {
        key: 'VARCHAR', args: '80',
        description: 'Text bis zur eingestellten Maximallänge, z. B. ein Name mit höchstens 80 Zeichen.',
    },
    { key: 'CHAR', args: '2', description: 'Text mit genau der eingestellten Länge, z. B. „AT“ bei zwei Zeichen.' },
    { key: 'REAL', range: finiteRealRange, description: 'Kommazahlen wie 21,5 °C. Der Wert kann gerundet sein.' },
    { key: 'FLOAT', range: finiteRealRange, description: 'Kommazahlen wie 12,75 m. Der Wert kann gerundet sein.' },
    { key: 'DOUBLE', range: finiteRealRange, description: 'Kommazahlen wie 48,208174. Der Wert kann gerundet sein.' },
    { key: 'NUMERIC', description: 'Ganze Zahlen oder Kommazahlen, z. B. 3 oder 2,75 als Menge in Kilogramm.' },
    {
        key: 'DECIMAL', args: '7,2',
        description: 'Kommazahlen wie 19,95. Bei 7,2 sind zwei Nachkommastellen vorgesehen. SQLite erzwingt die Stellenzahl nicht und kann runden.',
    },
    { key: 'BOOLEAN', description: 'Eine Ja/Nein-Antwort, z. B. ob eine Rechnung bezahlt ist. Ja = 1, Nein = 0.' },
    { key: 'DATE', description: 'Ein Kalendertag ohne Uhrzeit, z. B. 2025-09-10 als Geburtsdatum.' },
    { key: 'TIME', description: 'Eine Uhrzeit ohne Datum, z. B. 14:30:00 als Beginn eines Kurses.' },
    { key: 'DATETIME', description: 'Datum und Uhrzeit zusammen, z. B. 2025-09-10 14:30:00 für einen Termin.' },
    {
        key: 'TIMESTAMP',
        description: 'Zeitpunkt eines Ereignisses, z. B. 2025-09-10T14:30:00+02:00 für einen Upload. SQLite rechnet Zeitzonen nicht um.',
    },
    { key: 'YEAR', range: '1000 bis 9999 mit Prüfregel', description: 'Vierstellige Jahreszahl, z. B. 2025.' },
    { key: 'JSON', description: 'Listen oder Objekte in JSON-Schreibweise, z. B. ["de","en"] als Liste von Sprachen.' },
    {
        key: 'ENUM', args: 'Bild, Ton, Licht',
        description: 'Genau ein Wert aus einer festen Liste, z. B. „Ton“ aus der Auswahl „Bild, Ton, Licht“.',
    },
    {
        key: 'BLOB',
        description: 'Dateiinhalte wie Bilder oder PDFs. Im Formular gibst du die Bytes als Hex-Paare ein, z. B. 89 50 4E 47.',
    },
]

export const maxDatabaseSize = 16 * 1024 * 1024
export const maxTableRecords = 200
export const recordPageSize = 10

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
