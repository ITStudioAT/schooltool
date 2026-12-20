import { devices, locations } from './databaseLearningLabData'
import { festivalColumns, films } from './festivalFilmLabData'
import { createTableSql, maxDatabaseSize, quoteIdentifier, recordPageSize, recordValue } from './databaseWorkshopSchema'

const sqliteHeader = 'SQLite format 3\0'
const resultRowLimit = 100

function readRows(database, sql, parameters = []) {
    const statement = database.prepare(sql, parameters)
    try {
        const rows = []
        while (statement.step()) rows.push(statement.get(null, { useBigInt: true }))
        return rows
    } finally {
        statement.free()
    }
}

function getObjects(database) {
    const objectTypes = new Map(readRows(database, 'PRAGMA main.table_list').map(row => [row[1], row[2]]))
    return readRows(database, `
        SELECT name, type, sql FROM main.sqlite_schema
        WHERE type IN ('table', 'view') AND name NOT GLOB 'sqlite_*' ORDER BY name COLLATE NOCASE
    `).filter(([name]) => objectTypes.get(name) !== 'shadow')
        .map(([name, type, sql]) => ({ name, type, sql, virtual: objectTypes.get(name) === 'virtual' }))
}

function getStructure(database, name) {
    const fields = readRows(database, 'SELECT * FROM pragma_table_xinfo(?, \'main\')', [name])
        .filter(row => row[6] !== 1n).map(row => ({
            name: row[1], type: row[2] ?? '', required: Boolean(row[3]), fallback: row[4],
            primary: Number(row[5]), generated: row[6] > 1n,
        }))
    const listEntry = readRows(database, 'PRAGMA main.table_list').find(row => row[1] === name)
    const columnNames = new Set(fields.map(field => field.name.toLowerCase()))
    const rowAlias = listEntry?.[2] === 'table' && listEntry[4] === 0n
        ? ['rowid', '_rowid_', 'oid'].find(candidate => !columnNames.has(candidate)) : null
    const primary = fields.filter(field => field.primary).sort((a, b) => a.primary - b.primary)
    const keys = rowAlias ? [rowAlias] : primary.map(field => field.name)
    const automatic = Boolean(rowAlias && primary.length === 1 && primary[0].type.toUpperCase() === 'INTEGER'
        && !readRows(database, 'SELECT origin FROM pragma_index_list(?, \'main\')', [name]).some(([origin]) => origin === 'pk'))
    return {
        fields: fields.map(field => ({ ...field, automatic: automatic && field.primary === 1 })), keys,
    }
}

function inspect(database, table, offset) {
    const objects = getObjects(database)
    const selected = objects.find(object => object.name === table) ?? objects[0]
    if (!selected) return { objects, table: null }

    const { fields, keys } = getStructure(database, selected.name)
    const target = `main.${quoteIdentifier(selected.name)}`
    const fieldsSql = [...keys, ...fields.map(field => field.name)].map(quoteIdentifier).join(', ')
    const order = keys.length ? ` ORDER BY ${keys.map(quoteIdentifier).join(', ')}` : ''
    const records = readRows(database, `SELECT ${fieldsSql} FROM ${target}${order} LIMIT ? OFFSET ?`,
        [recordPageSize + 1, offset])
    return {
        objects, table: { ...selected, fields, editable: selected.type === 'table' && !selected.virtual,
            records: records.slice(0, recordPageSize).map(row => ({
                key: selected.type === 'table' && !selected.virtual && keys.length
                    && row.slice(0, keys.length).every(value => value !== null) ? row.slice(0, keys.length) : null,
                values: row.slice(keys.length),
            })), more: records.length > recordPageSize, offset },
    }
}

function changeRecord(database, { table, operation, key, inputs }) {
    const object = getObjects(database).find(candidate => candidate.name === table)
    if (object?.type !== 'table' || object.virtual) throw new Error('Diese Tabelle kann im SQL-Bereich bearbeitet werden.')
    const { keys, fields } = getStructure(database, table)
    const target = `main.${quoteIdentifier(table)}`
    const fieldsByName = new Map(fields.filter(field => !field.generated).map(field => [field.name, field]))
    const columns = []
    const values = []
    for (const { name, mode, value } of inputs) {
        const field = fieldsByName.get(name)
        if (!field) throw new Error('Das Tabellenfeld ist nicht mehr verfügbar.')
        if (mode === 'omit') continue
        columns.push(quoteIdentifier(name))
        values.push(mode === 'null' ? null : recordValue(field, value))
    }
    if (operation === 'insert') {
        if (columns.length === 0) database.run(`INSERT INTO ${target} DEFAULT VALUES`)
        else database.run(`INSERT INTO ${target} (${columns.join(', ')}) VALUES (${columns.map(() => '?').join(', ')})`, values)
        return
    }
    if (!key?.length || key.length !== keys.length) throw new Error('Der Datensatz lässt sich nicht eindeutig auswählen.')
    const condition = keys.map((name, index) =>
        `${quoteIdentifier(name)} IS ${typeof key[index] === 'bigint' ? 'CAST(? AS INTEGER)' : '?'}`).join(' AND ')
    if (operation === 'delete') database.run(`DELETE FROM ${target} WHERE ${condition}`, key)
    else if (columns.length) {
        database.run(`UPDATE ${target} SET ${columns.map(column => `${column} = ?`).join(', ')} WHERE ${condition}`,
            [...values, ...key])
    } else return
    if (database.getRowsModified() !== 1) throw new Error('Der Datensatz wurde nicht eindeutig gefunden.')
}

function runSql(database, sql) {
    if (typeof sql !== 'string' || sql.length > 200_000) throw new Error('Das SQL-Skript ist zu lang.')
    const results = []
    let statements = 0
    let omitted = 0
    const [[before]] = readRows(database, 'SELECT total_changes()')
    for (const statement of database.iterateStatements(sql)) {
        statements++
        const columns = statement.getColumnNames()
        const rows = []
        let more = false
        while (statement.step()) {
            if (results.length < 10 && rows.length < resultRowLimit) {
                rows.push(statement.get(null, { useBigInt: true }).map(value => {
                    if (value instanceof Uint8Array) return { blobLength: value.length }
                    return typeof value === 'string' && value.length > 1000 ? `${value.slice(0, 1000)}…` : value
                }))
            } else more = true
        }
        if (columns.length === 0) continue
        if (results.length < 10) results.push({ statement: statements, columns, rows, more })
        else omitted++
    }
    if (statements === 0) throw new Error('Gib mindestens eine SQL-Anweisung ein.')
    try {
        database.run('BEGIN; ROLLBACK;')
    } catch {
        throw new Error('Schließe eine Transaktion im selben Skript mit COMMIT oder ROLLBACK ab.')
    }
    const [[after]] = readRows(database, 'SELECT total_changes()')
    return { statements, changed: after - before, results, omitted }
}

function loadExample(database) {
    database.run(`
        CREATE TABLE standort (id INTEGER PRIMARY KEY, raum TEXT NOT NULL);
        CREATE TABLE geraet (
            id INTEGER PRIMARY KEY, inventarnummer VARCHAR(20) NOT NULL UNIQUE,
            name TEXT NOT NULL, kategorie TEXT NOT NULL, gewicht_g INTEGER CHECK (gewicht_g >= 0),
            seit DATE TEXT, verfuegbar BOOLEAN CHECK (verfuegbar IN (0, 1)), leihgebuehr NUMERIC,
            standort_id INTEGER REFERENCES standort(id)
        );
    `)
    for (const { id, raum } of locations) database.run('INSERT INTO standort VALUES (?, ?)', [id, raum])
    for (const device of devices) {
        const { id, inventarnummer, name, kategorie, gewicht_g, seit, verfuegbar, leihgebuehr, standort_id } = device
        database.run('INSERT INTO geraet VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)',
            [id, inventarnummer, name, kategorie, gewicht_g, seit, verfuegbar, leihgebuehr, standort_id])
    }
}

function loadFestival(database) {
    const categories = [...new Set(films.map(film => film.kategorie))].join(', ')
    const fields = festivalColumns.map(({ key, type }) => {
        const [base] = /^[A-Z]+/.exec(type)
        const args = base === 'ENUM' ? categories : type.match(/\(([^)]+)\)/)?.[1] ?? ''
        return { name: key, type: base === 'INT' ? 'INTEGER' : base, args, primary: key === 'id', required: key === 'titel' }
    })
    database.run(createTableSql('festivalfilme', fields, true))
    const names = fields.map(field => quoteIdentifier(field.name)).join(', ')
    const placeholders = fields.map(() => '?').join(', ')
    for (const film of films) {
        const values = fields.map(({ name }) => {
            if (name === 'vorschaubild') return null
            if (name === 'untertitel_sprachen') return JSON.stringify(film[name])
            return film[name]
        })
        database.run(`INSERT INTO festivalfilme (${names}) VALUES (${placeholders})`, values)
    }
}

function validateImport(bytes) {
    if (!(bytes instanceof Uint8Array) || bytes.byteLength < 100 || bytes.byteLength > maxDatabaseSize
        || String.fromCharCode(...bytes.subarray(0, sqliteHeader.length)) !== sqliteHeader) {
        throw new Error('Wähle eine gültige SQLite-Datenbankdatei bis 16 MiB.')
    }
}

export function processWorkshopRequest(SQLite, request) {
    const { action, bytes, table = null, offset = 0 } = request
    if (action === 'import') validateImport(bytes)
    const database = new SQLite.Database(bytes ?? undefined)
    try {
        database.run('PRAGMA trusted_schema = OFF; PRAGMA foreign_keys = ON;')
        let query = null
        let selected = table
        if (action === 'import' && readRows(database, 'PRAGMA quick_check(1)')[0]?.[0] !== 'ok') {
            throw new Error('Die SQLite-Datei ist beschädigt.')
        }
        if (action === 'example') {
            loadExample(database)
            selected = 'geraet'
        }
        if (action === 'festival') {
            loadFestival(database)
            selected = 'festivalfilme'
        }
        if (action === 'sql' || action === 'create') query = runSql(database, request.sql)
        if (action === 'record') changeRecord(database, request)
        database.run('PRAGMA trusted_schema = OFF; PRAGMA foreign_keys = ON;')
        const refreshedTable = action === 'create' ? request.createdTable : selected
        const workspace = inspect(database, refreshedTable, offset)
        if (action === 'inspect') return { workspace }

        if (action === 'reset') database.run('PRAGMA user_version = 0')
        const updated = database.export()
        if (updated.byteLength > maxDatabaseSize) throw new Error('Die Datenbank überschreitet 16 MiB. Dieser Schritt wurde verworfen.')
        return { workspace, query, bytes: updated }
    } finally {
        database.close()
    }
}
