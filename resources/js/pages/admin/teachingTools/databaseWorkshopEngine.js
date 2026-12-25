import { devices, locations } from './databaseLearningLabData'
import { festivalColumns, films } from './festivalFilmLabData'
import { columnType, createTableSql, maxDatabaseSize, maxTableRecords, quoteIdentifier, recordPageSize, recordValue } from './databaseWorkshopSchema'
import { hasAutoIncrement, hasImplicitJoin, rebuildDefinition, sqlReferences } from './databaseWorkshopStructure'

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

function getStructure(database, name, sql = '') {
    const fields = readRows(database, 'SELECT * FROM pragma_table_xinfo(?, \'main\')', [name])
        .filter(row => row[6] !== 1n).map(row => ({
            name: row[1], type: row[2] ?? '', required: Boolean(row[3]), fallback: row[4],
            primary: Number(row[5]), generated: row[6] > 1n,
        }))
    const listEntry = readRows(database, 'SELECT * FROM main.pragma_table_list(?)', [name]).find(row => row[1] === name)
    const columnNames = new Set(fields.map(field => field.name.toLowerCase()))
    const withoutRowid = listEntry?.[4] === 1n
    const rowAlias = listEntry?.[2] === 'table' && !withoutRowid
        ? ['rowid', '_rowid_', 'oid'].find(candidate => !columnNames.has(candidate)) : null
    const primary = fields.filter(field => field.primary).sort((a, b) => a.primary - b.primary)
    const keys = rowAlias ? [rowAlias] : primary.map(field => field.name)
    const indexes = readRows(database, `SELECT name, "unique", origin, partial FROM pragma_index_list(?, 'main')`, [name])
    const automatic = Boolean(listEntry?.[2] === 'table' && !withoutRowid && primary.length === 1
        && primary[0].type.toUpperCase() === 'INTEGER' && !indexes.some(index => index[2] === 'pk'))
    const autoIncrement = automatic && hasAutoIncrement(sql)
    const uniqueFields = new Set(indexes.filter(index => index[1] && index[2] !== 'pk' && !index[3]).flatMap(([index]) => {
        const columns = readRows(database, `SELECT name FROM pragma_index_info(?, 'main')`, [index])
        return columns.length === 1 ? [columns[0][0]] : []
    }))
    return {
        fields: fields.map(field => ({ ...field, automatic: automatic && field.primary === 1,
            autoIncrement: Boolean(autoIncrement && field.primary === 1), unique: uniqueFields.has(field.name) })),
        keys, rowAlias, withoutRowid, primaryCount: primary.length,
    }
}

function inspect(database, table, offset) {
    const objects = getObjects(database)
    const selected = objects.find(object => object.name === table) ?? objects[0]
    if (!selected) return { objects, table: null }

    const { fields, keys, primaryCount, withoutRowid } = getStructure(database, selected.name, selected.sql)
    const target = `main.${quoteIdentifier(selected.name)}`
    const fieldsSql = [...keys, ...fields.map(field => field.name)].map(quoteIdentifier).join(', ')
    const order = keys.length ? ` ORDER BY ${keys.map(quoteIdentifier).join(', ')}` : ''
    const records = readRows(database, `SELECT ${fieldsSql} FROM ${target}${order} LIMIT ? OFFSET ?`,
        [recordPageSize + 1, offset])
    const recordCount = selected.type === 'table' ? tableRecordCount(database, selected.name) : null
    return {
        objects, table: { ...selected, fields, primaryCount, withoutRowid, recordCount, editable: selected.type === 'table' && !selected.virtual,
            records: records.slice(0, recordPageSize).map(row => ({
                key: selected.type === 'table' && !selected.virtual && keys.length
                    && row.slice(0, keys.length).every(value => value !== null) ? row.slice(0, keys.length) : null,
                values: row.slice(keys.length),
            })), more: records.length > recordPageSize, offset },
    }
}

function changeRecord(database, { table, operation, key, inputs }, insertPolicy) {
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
        const verb = insertPolicy === 'ABORT' ? 'INSERT OR ABORT' : 'INSERT'
        if (columns.length === 0) database.run(`${verb} INTO ${target} DEFAULT VALUES`)
        else database.run(`${verb} INTO ${target} (${columns.join(', ')}) VALUES (${columns.map(() => '?').join(', ')})`, values)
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

function tableReference(table) {
    return `main.${quoteIdentifier(table)}`
}

function schemaSql(database, table) {
    return readRows(database, "SELECT sql FROM main.sqlite_schema WHERE name = ? AND type = 'table'", [table])[0]?.[0]
}

function sequenceValue(database, table) {
    if (!schemaSql(database, 'sqlite_sequence')) return null
    return readRows(database, 'SELECT MAX(seq) FROM main.sqlite_sequence WHERE name = ?', [table])[0][0]
}

function dependentObjects(database, table) {
    const candidates = readRows(database, "SELECT name, tbl_name, type, sql FROM main.sqlite_schema WHERE type IN ('view', 'trigger')")
    const names = new Set([table.toLowerCase()])
    const dependents = new Set()
    let size
    do {
        size = names.size
        for (const object of candidates) {
            const [name, owner, type, sql] = object
            if (names.has(owner.toLowerCase()) || sqlReferences(sql, names)) {
                dependents.add(object)
                if (type === 'view') names.add(name.toLowerCase())
            }
        }
    } while (names.size !== size)
    return [...dependents]
}

function copyTableData(database, table, temporaryName, original, replacement) {
    const contents = original.fields.filter(field => !field.generated).map(field => quoteIdentifier(field.name))
    const source = tableReference(table)
    const destination = tableReference(temporaryName)
    const originalAlias = original.rowAlias ?? original.fields.find(field => field.automatic)?.name
    const replacementKey = replacement.fields.find(field => field.automatic)?.name
    const replacementAlias = replacement.rowAlias ?? replacementKey
    if (!original.withoutRowid && (!originalAlias || !replacementAlias)) {
        throw new Error('Die internen Zeilennummern dieser Tabelle sind durch Feldnamen verdeckt.')
    }
    const insertColumns = [...contents]
    const selectColumns = [...contents]
    if (!original.withoutRowid && !replacementKey) {
        insertColumns.unshift(quoteIdentifier(replacementAlias))
        selectColumns.unshift(quoteIdentifier(originalAlias))
    }
    database.run(`INSERT OR ABORT INTO ${destination} (${insertColumns.join(', ')}) SELECT ${selectColumns.join(', ')} FROM ${source}`)

    const names = original.fields.map(field => quoteIdentifier(field.name))
    const values = names.flatMap(name => [`typeof(${name})`, `${name} COLLATE BINARY`])
    const oldIdentity = original.withoutRowid ? [] : [quoteIdentifier(originalAlias)]
    const newIdentity = original.withoutRowid ? [] : [quoteIdentifier(replacementAlias)]
    const oldRows = `SELECT ${[...oldIdentity, ...values].join(', ')} FROM ${source}`
    const newRows = `SELECT ${[...newIdentity, ...values].join(', ')} FROM ${destination}`
    const [[oldCount, newCount, changed]] = readRows(database, `SELECT (SELECT count(*) FROM ${source}),
        (SELECT count(*) FROM ${destination}), EXISTS (${oldRows} EXCEPT ${newRows})`)
    if (oldCount !== newCount || changed) {
        throw new Error('Die Änderung würde vorhandene Werte oder Zeilennummern umwandeln.')
    }
}

function rebuildTable(database, table, sql, original, field, changes) {
    let temporaryName = '__werkstatt_neue_tabelle'
    while (readRows(database, 'SELECT 1 FROM main.sqlite_schema WHERE name = ? COLLATE NOCASE', [temporaryName]).length) {
        temporaryName += '_'
    }
    const objects = readRows(database, `SELECT sql FROM main.sqlite_schema
        WHERE tbl_name = ? AND type IN ('index', 'trigger') AND sql IS NOT NULL ORDER BY type`, [table])
    const sequence = sequenceValue(database, table)
    const definition = rebuildDefinition(sql, original, field, changes, temporaryName)
    database.run(definition)
    const replacement = getStructure(database, temporaryName, definition)
    copyTableData(database, table, temporaryName, original, replacement)

    database.run(`DROP TABLE ${tableReference(table)}`)
    // Keep references in external views, triggers and self-referencing foreign keys on the original name.
    database.run('PRAGMA legacy_alter_table = ON')
    try {
        database.run(`ALTER TABLE ${tableReference(temporaryName)} RENAME TO ${quoteIdentifier(table)}`)
    } finally {
        database.run('PRAGMA legacy_alter_table = OFF')
    }
    for (const [statement] of objects) {
        const prepared = database.prepare(statement)
        try { prepared.step() } finally { prepared.free() }
    }
    if (sequence !== null && replacement.fields.some(column => column.autoIncrement)) {
        database.run('UPDATE main.sqlite_sequence SET seq = MAX(seq, CAST(? AS INTEGER)) WHERE name = ?', [sequence, table])
        database.run(`INSERT INTO main.sqlite_sequence (name, seq)
            SELECT ?, CAST(? AS INTEGER) WHERE NOT EXISTS (SELECT 1 FROM main.sqlite_sequence WHERE name = ?)`,
        [table, sequence, table])
    }
}

function changeStructure(database, { table, column, changes, expectedSql }) {
    const object = getObjects(database).find(candidate => candidate.name === table)
    if (object?.type !== 'table' || object.virtual) throw new Error('Diese Struktur ist im SQL-Editor verfügbar.')
    if (expectedSql !== undefined && object.sql !== expectedSql) {
        throw new Error('Das Schema wurde inzwischen geändert. Schließe das Formular und öffne das Feld erneut.')
    }
    const { name, required, ...rebuild } = changes
    const needsRebuild = Object.keys(rebuild).length > 0
    database.run(`PRAGMA foreign_keys = ${needsRebuild ? 'OFF' : 'ON'}; BEGIN;`)
    try {
        const target = tableReference(table)
        let currentName = column
        const current = getStructure(database, table, object.sql).fields.find(field => field.name === column)
        if (!current) throw new Error('Das Tabellenfeld ist nicht mehr verfügbar.')
        if (name !== undefined && name !== column) {
            if (dependentObjects(database, table).some(([, , , sql]) => hasImplicitJoin(sql))) {
                throw new Error('Eine Ansicht oder ein Trigger verwendet NATURAL oder USING. Prüfe diese Verknüpfungen im SQL-Editor vor der Umbenennung.')
            }
            if (!name.trim()) throw new Error('Gib dem Feld einen Namen.')
            database.run(`ALTER TABLE ${target} RENAME COLUMN ${quoteIdentifier(column)} TO ${quoteIdentifier(name)}`)
            currentName = name
        }
        if (required !== undefined && required !== current.required) {
            if (required && readRows(database, `SELECT 1 FROM ${target} WHERE ${quoteIdentifier(currentName)} IS NULL LIMIT 1`).length) {
                throw new Error('Das Feld enthält NULL-Werte und kann deshalb noch kein Pflichtfeld werden.')
            }
            database.run(`ALTER TABLE ${target} ALTER COLUMN ${quoteIdentifier(currentName)} ${required ? 'SET' : 'DROP'} NOT NULL`)
        }
        if (needsRebuild) {
            const sql = schemaSql(database, table)
            const original = getStructure(database, table, sql)
            const field = original.fields.find(candidate => candidate.name === currentName)
            if (field.generated && (rebuild.type !== undefined || rebuild.fallback !== undefined || rebuild.primary !== undefined)) {
                throw new Error('Der Typ, Schlüssel oder Standardwert eines berechneten Feldes muss im SQL-Editor geändert werden.')
            }
            rebuildTable(database, table, sql, original, field, rebuild)
            const updated = getStructure(database, table, schemaSql(database, table)).fields.find(candidate => candidate.name === currentName)
            if (rebuild.unique !== undefined && updated.unique !== rebuild.unique) {
                throw new Error('Ein weiterer Index oder eine Tabellenregel erzwingt die Eindeutigkeit dieses Feldes.')
            }
            if (rebuild.autoIncrement !== undefined && updated.autoIncrement !== rebuild.autoIncrement) {
                throw new Error('SQLite konnte Auto-Increment für dieses Feld nicht wie gewünscht ändern.')
            }
        }
        const updated = getStructure(database, table, schemaSql(database, table)).fields.find(candidate => candidate.name === currentName)
        if (required !== undefined && updated.required !== required && !rebuild.primary) {
            throw new Error('Eine weitere Tabellenregel legt fest, ob dieses Feld ein Pflichtfeld ist.')
        }
        if (readRows(database, 'SELECT 1 FROM pragma_foreign_key_check LIMIT 1').length) {
            throw new Error('Ein Fremdschlüssel würde nach der Änderung auf einen fehlenden Datensatz zeigen.')
        }
        for (const [view, , type] of dependentObjects(database, table)) {
            if (type === 'view') database.run(`SELECT * FROM ${tableReference(view)} LIMIT 0`)
        }
        database.run('COMMIT')
    } catch (error) {
        database.run('ROLLBACK')
        throw new Error(`Struktur unverändert. ${error.message}`)
    } finally {
        database.run('PRAGMA foreign_keys = ON')
    }
}

function validateTableName(database, table) {
    const name = typeof table === 'string' ? table.trim() : ''
    if (!name) throw new Error('Gib der Tabelle einen Namen.')
    if (name.length > 80) throw new Error('Der Tabellenname darf höchstens 80 Zeichen lang sein.')
    quoteIdentifier(name)
    if (name.toLowerCase().startsWith('sqlite_')) {
        throw new Error('Tabellennamen dürfen nicht mit „sqlite_“ beginnen. Dieses Präfix ist für SQLite reserviert.')
    }
    const collision = readRows(database, `
        SELECT type FROM main.sqlite_schema
        WHERE type IN ('table', 'view', 'index') AND name = ? COLLATE NOCASE LIMIT 1
    `, [name])[0]?.[0]
    if (collision === 'table') throw new Error(`Eine Tabelle namens „${name}“ existiert bereits. Wähle einen anderen Tabellennamen.`)
    if (collision === 'view') throw new Error(`Eine Ansicht namens „${name}“ existiert bereits. Wähle einen anderen Tabellennamen.`)
    if (collision === 'index') throw new Error(`Der Name „${name}“ ist bereits durch einen Index vergeben. Wähle einen anderen Tabellennamen.`)
    return name
}

function addField(database, { table, column, expectedSql }) {
    if (!column || typeof column !== 'object') throw new Error('Gib die Angaben für das neue Feld an.')
    const name = typeof column.name === 'string' ? column.name.trim() : ''
    if (!name) throw new Error('Gib dem Feld einen Namen.')
    if (name.length > 80) throw new Error('Der Feldname darf höchstens 80 Zeichen lang sein.')
    const identifier = quoteIdentifier(name)
    const field = {
        name, type: column.type, args: typeof column.args === 'string' ? column.args : '',
        primary: Boolean(column.primary), autoIncrement: Boolean(column.autoIncrement),
        required: Boolean(column.required), unique: Boolean(column.unique),
    }
    if (field.autoIncrement && (!field.primary || field.type !== 'INTEGER')) {
        throw new Error('Auto-Increment ist nur für ein einzelnes INTEGER-Feld als Primärschlüssel möglich.')
    }
    const typeSql = columnType(field, identifier)

    const object = getObjects(database).find(candidate => candidate.name === table)
    if (object?.type !== 'table' || object.virtual) throw new Error('Diese Struktur ist im SQL-Editor verfügbar.')
    if (expectedSql !== undefined && object.sql !== expectedSql) {
        throw new Error('Das Schema wurde inzwischen geändert. Schließe das Formular und öffne das Feld erneut.')
    }
    if (readRows(database, "SELECT 1 FROM pragma_table_xinfo(?, 'main') WHERE name = ? COLLATE NOCASE LIMIT 1", [object.name, name]).length) {
        throw new Error(`Das Feld „${name}“ gibt es in dieser Tabelle bereits.`)
    }

    const needsRebuild = field.primary || field.unique || field.autoIncrement
    if (field.primary || field.required) {
        const [[count]] = readRows(database, `SELECT count(*) FROM ${tableReference(object.name)}`)
        if (count > 0n && field.primary) {
            throw new Error(`Das neue Primärschlüsselfeld „${name}“ wäre in den ${count} vorhandenen Datensätzen leer (NULL). `
                + 'Ein Primärschlüssel braucht eindeutige, nicht leere Werte. Lege das Feld zuerst ohne Primärschlüssel an, '
                + 'fülle die vorhandenen Zeilen und setze den Schlüssel danach – oder nutze den SQL-Editor.')
        }
        if (count > 0n && field.required) {
            throw new Error(`Das neue Pflichtfeld „${name}“ wäre in den ${count} vorhandenen Datensätzen leer (NULL). `
                + 'Lege das Feld zuerst ohne Pflichtfeld-Regel an und fülle die Werte danach, oder nutze den SQL-Editor mit einem Standardwert.')
        }
    }

    const target = tableReference(object.name)
    if (!needsRebuild) {
        database.run(`ALTER TABLE ${target} ADD COLUMN ${identifier} ${typeSql}${field.required ? ' NOT NULL' : ''}`)
    } else {
        database.run(`ALTER TABLE ${target} ADD COLUMN ${identifier} ${typeSql}`)
        changeStructure(database, {
            table: object.name, column: name,
            changes: {
                ...(field.primary ? { primary: true } : {}),
                ...(field.autoIncrement ? { autoIncrement: true } : {}),
                ...(field.unique ? { unique: true } : {}),
                ...(field.required ? { required: true } : {}),
            },
        })
    }
    return object.name
}

function dropTable(database, { table, expectedSql }) {
    const objects = getObjects(database)
    const object = objects.find(candidate => candidate.name === table) ?? objects.find(candidate =>
        typeof table === 'string'
        && readRows(database, 'SELECT 1 WHERE ? = ? COLLATE NOCASE', [candidate.name, table]).length > 0)
    if (object?.type !== 'table' || object.virtual) {
        throw new Error('Diese Tabelle kann nicht gelöscht werden. Hier lassen sich nur vorhandene gewöhnliche Tabellen löschen, '
            + 'keine Ansichten, virtuellen Tabellen oder Systemtabellen.')
    }
    if (expectedSql !== undefined && object.sql !== expectedSql) {
        throw new Error('Das Schema wurde inzwischen geändert. Schließe den Dialog und prüfe die Tabelle erneut, bevor du sie löschst.')
    }

    const referencingTables = objects
        .filter(candidate => candidate.type === 'table' && !candidate.virtual && candidate.name !== object.name)
        .filter(candidate => readRows(database,
            "SELECT 1 FROM pragma_foreign_key_list(?, 'main') WHERE \"table\" = ? COLLATE NOCASE LIMIT 1",
            [candidate.name, object.name]).length > 0)
        .map(candidate => candidate.name)
    if (referencingTables.length) {
        const names = referencingTables.map(name => `„${name}“`).join(', ')
        throw new Error(`Die Tabelle „${object.name}“ kann nicht gelöscht werden, weil andere Tabellen per Fremdschlüssel auf sie verweisen: ${names}. `
            + 'Entferne zuerst diese Fremdschlüssel oder die verweisenden Tabellen im SQL-Editor. '
            + 'Das gilt auch für ON DELETE CASCADE und leere Tabellen.')
    }

    const ownTriggerNames = new Set(readRows(database,
        "SELECT name FROM main.sqlite_schema WHERE type = 'trigger' AND tbl_name = ? COLLATE NOCASE", [object.name])
        .map(([name]) => name))
    const dependents = dependentObjects(database, object.name)
        .filter(([name, , type]) => type === 'view' || !ownTriggerNames.has(name))
    if (dependents.length) {
        const views = dependents.filter(([, , type]) => type === 'view').map(([name]) => `„${name}“`)
        const triggers = dependents.filter(([, , type]) => type === 'trigger').map(([name]) => `„${name}“`)
        const groups = []
        if (views.length) groups.push(`Ansichten (${views.join(', ')})`)
        if (triggers.length) groups.push(`Trigger (${triggers.join(', ')})`)
        throw new Error(`Die Tabelle „${object.name}“ wird möglicherweise noch von folgenden Objekten verwendet: ${groups.join(' und ')}. `
            + 'Prüfe diese Ansichten oder Trigger und entferne oder passe sie zuerst im SQL-Editor an.')
    }

    database.run('PRAGMA foreign_keys = ON')
    database.run('BEGIN')
    try {
        database.run(`DROP TABLE ${tableReference(object.name)}`)
        database.run('COMMIT')
    } catch (error) {
        try {
            database.run('ROLLBACK')
        } catch {
            // SQLite hat die Transaktion bereits selbst zurückgerollt.
        }
        throw error
    }
    return null
}

function dropField(database, { table, column, expectedSql }) {
    database.run('PRAGMA foreign_keys = ON')
    database.run('BEGIN')
    try {
        const objects = getObjects(database)
        const object = objects.find(candidate => candidate.name === table) ?? objects.find(candidate =>
            typeof table === 'string'
            && readRows(database, 'SELECT 1 WHERE ? = ? COLLATE NOCASE', [candidate.name, table]).length > 0)
        if (object?.type !== 'table' || object.virtual) {
            throw new Error('Diese Tabelle kann nicht geändert werden. Hier lassen sich nur gewöhnliche Tabellen bearbeiten, '
                + 'keine Ansichten, virtuellen Tabellen oder Systemtabellen.')
        }
        if (expectedSql !== undefined && object.sql !== expectedSql) {
            throw new Error('Das Schema wurde inzwischen geändert. Schließe den Dialog und prüfe das Feld erneut, bevor du es löschst.')
        }
        if (typeof column !== 'string' || !column) throw new Error('Gib das Feld an, das gelöscht werden soll.')

        const fieldName = readRows(database,
            "SELECT name FROM pragma_table_xinfo(?, 'main') WHERE name = ? COLLATE NOCASE LIMIT 1", [object.name, column])[0]?.[0]
        const structure = getStructure(database, object.name, object.sql)
        const field = fieldName === undefined ? undefined : structure.fields.find(candidate => candidate.name === fieldName)
        if (!field) throw new Error(`Das Feld „${column}“ ist in dieser Tabelle nicht vorhanden.`)

        if (field.primary > 0) {
            throw new Error(`Das Feld „${field.name}“ ist Teil des Primärschlüssels und kann hier nicht gelöscht werden. `
                + 'Passe den Primärschlüssel bei Bedarf im SQL-Editor an oder lege die Tabelle neu an.')
        }
        const remainingFields = structure.fields.filter(candidate => candidate.name !== field.name)
        if (remainingFields.length === 0 || remainingFields.every(candidate => candidate.generated)) {
            throw new Error(`Das letzte Feld „${field.name}“ kann nicht gelöscht werden, weil SQLite mindestens eine Spalte (ein Feld) pro Tabelle braucht. `
                + 'Wenn du die Tabelle nicht mehr brauchst, lösche stattdessen die ganze Tabelle.')
        }

        const referencingTables = objects
            .filter(candidate => candidate.type === 'table' && !candidate.virtual)
            .filter(candidate => {
                const self = candidate.name === object.name
                const sql = self
                    ? "SELECT 1 FROM pragma_foreign_key_list(?, 'main') WHERE \"table\" = ? COLLATE NOCASE AND \"to\" = ? COLLATE NOCASE AND \"from\" != ? COLLATE NOCASE LIMIT 1"
                    : "SELECT 1 FROM pragma_foreign_key_list(?, 'main') WHERE \"table\" = ? COLLATE NOCASE AND \"to\" = ? COLLATE NOCASE LIMIT 1"
                const parameters = self
                    ? [candidate.name, object.name, field.name, field.name]
                    : [candidate.name, object.name, field.name]
                return readRows(database, sql, parameters).length > 0
            })
            .map(candidate => candidate.name)
        if (referencingTables.length) {
            const names = referencingTables.map(name => `„${name}“`).join(', ')
            throw new Error(`Das Feld „${field.name}“ kann nicht gelöscht werden, weil Fremdschlüssel in folgenden Tabellen darauf verweisen: ${names}. `
                + 'Entferne oder passe diese Fremdschlüssel zuerst im SQL-Editor an. Das gilt auch für ON DELETE CASCADE und leere Tabellen.')
        }

        database.run(`ALTER TABLE ${tableReference(object.name)} DROP COLUMN ${quoteIdentifier(field.name)}`)
        database.run('COMMIT')
        return object.name
    } catch (error) {
        try {
            database.run('ROLLBACK')
        } catch {
            // SQLite hat die Transaktion bereits selbst zurückgerollt.
        }
        const message = error instanceof Error ? error.message : String(error)
        if (message.startsWith('Struktur unverändert')) throw new Error(message)
        if (/after drop column|cannot drop|foreign key mismatch/i.test(message)) {
            let hint = 'Eine weitere Tabellenregel oder ein anderes Objekt verwendet dieses Feld noch.'
            if (/foreign key/i.test(message)) hint = 'Ein Fremdschlüssel oder eine Fremdschlüsselregel verweist noch auf dieses Feld.'
            else if (/index|unique/i.test(message)) hint = 'Ein Index oder eine Eindeutigkeitsregel (UNIQUE) verwendet dieses Feld noch.'
            else if (/view/i.test(message)) hint = 'Eine Ansicht (View) verwendet dieses Feld noch.'
            else if (/trigger/i.test(message)) hint = 'Ein Trigger verwendet dieses Feld noch.'
            else if (/generated|non-generated/i.test(message)) hint = 'Ein berechnetes (erzeugtes) Feld oder die Regel für berechnete Felder verhindert das Löschen.'
            throw new Error(`Struktur unverändert. ${hint} (${message})`)
        }
        throw new Error(`Struktur unverändert. ${message}`)
    } finally {
        database.run('PRAGMA foreign_keys = ON')
    }
}

function seedInsertErrorMessage(message) {
    if (/UNIQUE constraint failed/i.test(message)) return `Ein Wert verstößt gegen eine Eindeutigkeitsregel (UNIQUE): ${message}`
    if (/FOREIGN KEY constraint failed/i.test(message)) return `Ein Fremdschlüssel verweist auf keinen vorhandenen Datensatz (FOREIGN KEY): ${message}`
    if (/NOT NULL constraint failed/i.test(message)) return `Ein Pflichtfeld darf nicht leer (NULL) sein (NOT NULL): ${message}`
    if (/CHECK constraint failed/i.test(message)) return `Ein Wert verletzt eine Prüfregel (CHECK): ${message}`
    return message
}

function seedRecords(database, { table, expectedSql, rows }) {
    const objects = getObjects(database)
    const object = objects.find(candidate => candidate.name === table) ?? objects
        .find(candidate => typeof table === 'string'
            && readRows(database, 'SELECT 1 WHERE ? = ? COLLATE NOCASE', [candidate.name, table]).length > 0)
    if (object?.type !== 'table' || object.virtual) {
        throw new Error('Diese Tabelle kann nicht mit Datensätzen gefüllt werden. Hier lassen sich nur gewöhnliche Tabellen bearbeiten, '
            + 'keine Ansichten, virtuellen Tabellen oder Systemtabellen.')
    }
    if (expectedSql !== undefined && object.sql !== expectedSql) {
        throw new Error('Das Schema wurde inzwischen geändert. Schließe den Dialog und öffne ihn erneut, bevor du Datensätze einfügst.')
    }
    if (!Array.isArray(rows) || rows.length < 1 || rows.length > 100) {
        throw new Error('Gib zwischen 1 und 100 Zeilen zum Einfügen an.')
    }

    const editableNames = new Set(getStructure(database, object.name, object.sql).fields
        .filter(field => !field.generated).map(field => field.name))

    database.run('PRAGMA foreign_keys = ON')
    database.run('BEGIN')
    try {
        for (let index = 0; index < rows.length; index++) {
            const row = rows[index]
            const rowNumber = index + 1
            if (!Array.isArray(row)) throw new Error(`Zeile ${rowNumber}: Die Feldangaben für diese Zeile fehlen oder sind ungültig.`)
            if (row.length > 64) throw new Error(`Zeile ${rowNumber}: Es sind höchstens 64 Felder pro Zeile erlaubt.`)

            const seen = new Set()
            for (const item of row) {
                if (!item || typeof item !== 'object' || Array.isArray(item) || typeof item.name !== 'string' || !item.name) {
                    throw new Error(`Zeile ${rowNumber}: Eine Feldangabe ist ungültig oder hat keinen Namen.`)
                }
                if (seen.has(item.name)) throw new Error(`Zeile ${rowNumber}: Das Feld „${item.name}“ kommt mehrfach vor.`)
                seen.add(item.name)
                if (!['value', 'omit', 'null'].includes(item.mode)) {
                    throw new Error(`Zeile ${rowNumber}: Ungültiger Modus für das Feld „${item.name}“ (erlaubt: value, omit, null).`)
                }
                if (item.mode === 'value' && typeof item.value !== 'string') {
                    throw new Error(`Zeile ${rowNumber}: Für das Feld „${item.name}“ fehlt ein Textwert (value).`)
                }
                if (!editableNames.has(item.name)) {
                    throw new Error(`Zeile ${rowNumber}: Das Feld „${item.name}“ gibt es in dieser Tabelle nicht oder es wird berechnet.`)
                }
            }

            try {
                changeRecord(database, { table: object.name, operation: 'insert', inputs: row }, 'ABORT')
            } catch (error) {
                const message = error instanceof Error ? error.message : String(error)
                throw new Error(`Zeile ${rowNumber}: ${seedInsertErrorMessage(message)}`)
            }
        }
        database.run('COMMIT')
        return object.name
    } catch (error) {
        try {
            database.run('ROLLBACK')
        } catch {
            // SQLite hat die Transaktion bereits selbst zurückgerollt.
        }
        const message = error instanceof Error ? error.message : String(error)
        throw new Error(message.startsWith('Zeile ') ? message : `Keine Datensätze eingefügt. ${message}`)
    } finally {
        database.run('PRAGMA foreign_keys = ON')
    }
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
        return { name: key, type: base === 'INT' ? 'INTEGER' : base, args, primary: key === 'id', autoIncrement: key === 'id', required: key === 'titel' }
    })
    database.run(createTableSql('festivalfilme', fields))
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

function tableRecordCount(database, name) {
    return Number(readRows(database, `SELECT count(*) FROM ${tableReference(name)}`)[0][0])
}

function exceedsTableRecordLimit(database, name) {
    return readRows(database, `SELECT 1 FROM ${tableReference(name)} LIMIT 1 OFFSET ?`, [maxTableRecords]).length > 0
}

function tableRecordLimitError(name, count, previousCount = null) {
    const growthHint = previousCount !== null && previousCount > maxTableRecords
        ? ` Der vorhandene Bestand von ${previousCount} Datensätzen über der Grenze von ${maxTableRecords} darf nicht weiter wachsen.`
        : ''
    return new Error(`Die Tabelle „${name}“ darf höchstens ${maxTableRecords} Datensätze enthalten, nicht ${count} Datensätze.${growthHint} `
        + 'Dieser Schritt wurde verworfen.')
}

function assertTableRecordLimits(SQLite, database, previousBytes) {
    const oversized = []
    for (const object of getObjects(database)) {
        if (object.type !== 'table') continue
        try {
            if (exceedsTableRecordLimit(database, object.name)) oversized.push(object.name)
        } catch (error) {
            // Virtuelle Tabellen ohne eingebautes Modul (z. B. FTS5) sind nicht lesbar und auch nicht befüllbar.
            const message = error instanceof Error ? error.message : String(error)
            if (!object.virtual || !/no such module/i.test(message)) throw error
        }
    }
    if (oversized.length === 0) return

    if (!previousBytes?.byteLength) {
        throw tableRecordLimitError(oversized[0], tableRecordCount(database, oversized[0]))
    }

    const previousDatabase = new SQLite.Database(previousBytes)
    try {
        const previousNames = new Map(getObjects(previousDatabase)
            .filter(object => object.type === 'table')
            .map(object => [object.name.replace(/[A-Z]/g, character => character.toLowerCase()), object.name]))
        for (const name of oversized) {
            const previousName = previousNames.get(name.replace(/[A-Z]/g, character => character.toLowerCase()))
            if (!previousName) throw tableRecordLimitError(name, tableRecordCount(database, name))
            const previousCount = tableRecordCount(previousDatabase, previousName)
            const count = tableRecordCount(database, name)
            if (count > previousCount) throw tableRecordLimitError(name, count, previousCount)
        }
    } finally {
        previousDatabase.close()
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
        if (action === 'checkTableName') validateTableName(database, table)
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
        if (action === 'structure') changeStructure(database, request)
        if (action === 'addField') selected = addField(database, request)
        if (action === 'dropTable') selected = dropTable(database, request)
        if (action === 'dropField') selected = dropField(database, request)
        if (action === 'seedRecords') selected = seedRecords(database, request)
        database.run('PRAGMA trusted_schema = OFF; PRAGMA foreign_keys = ON;')
        if (!['inspect', 'restore', 'checkTableName'].includes(action)) {
            assertTableRecordLimits(SQLite, database, action === 'import' ? null : bytes)
        }
        const refreshedTable = action === 'create' ? request.createdTable : selected
        const workspace = inspect(database, refreshedTable, action === 'dropTable' ? 0 : offset)
        if (action === 'restore') {
            if (bytes && workspace.objects.length === 1 && workspace.objects[0].name === 'festivalfilme') {
                const original = processWorkshopRequest(SQLite, { action: 'festival' }).bytes
                if (original.length === bytes.length && original.every((byte, index) => byte === bytes[index])) {
                    return { workspace, obsoleteFestivalExample: true }
                }
            }

            return { workspace }
        }
        if (action === 'inspect' || action === 'checkTableName') return { workspace }

        if (action === 'reset') database.run('PRAGMA user_version = 0')
        const updated = database.export()
        if (updated.byteLength > maxDatabaseSize) throw new Error('Die Datenbank überschreitet 16 MiB. Dieser Schritt wurde verworfen.')
        return { workspace, query, bytes: updated }
    } finally {
        database.close()
    }
}
