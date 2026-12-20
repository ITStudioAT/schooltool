import { beforeAll, describe, expect, it } from 'vitest'
import initSqlJs from 'sql.js'
import { processWorkshopRequest } from '@/pages/admin/teachingTools/databaseWorkshopEngine'
import { createTableSql } from '@/pages/admin/teachingTools/databaseWorkshopSchema'

let SQLite: Awaited<ReturnType<typeof initSqlJs>>

beforeAll(async () => {
    SQLite = await initSqlJs()
})

function run(request: Record<string, unknown>) {
    return processWorkshopRequest(SQLite, request)
}

describe('SQLite-Datenbank-Werkstatt', () => {
    it('legt eine Tabelle aus dem Formular an, vergibt IDs automatisch und bearbeitet genau den gewählten Datensatz', () => {
        const sql = createTableSql('festival', [
            { name: 'id', type: 'INTEGER', args: '', primary: true },
            { name: 'titel', type: 'VARCHAR', args: '12', required: true },
            { name: 'untertitel', type: 'BOOLEAN', args: '' },
        ], true)
        const created = run({ action: 'create', sql, createdTable: 'festival' })
        const insert = (bytes: Uint8Array, title: string) => run({ action: 'record', operation: 'insert', bytes, table: 'festival',
            inputs: [{ name: 'titel', mode: 'value', value: title }, { name: 'untertitel', mode: 'value', value: '1' }],
        })
        const first = insert(created.bytes, 'Hoflicht')
        const second = insert(first.bytes, 'Spätschicht')
        expect(second.workspace.table.records.map(record => record.values)).toEqual([[1n, 'Hoflicht', 1n], [2n, 'Spätschicht', 1n]])
        expect(() => insert(second.bytes, 'Dieser Titel ist zu lang')).toThrow('CHECK')

        const updated = run({ action: 'record', operation: 'update', bytes: second.bytes, table: 'festival', key: [2n],
            inputs: [{ name: 'untertitel', mode: 'null', value: '' }],
        })
        const deleted = run({ action: 'record', operation: 'delete', bytes: updated.bytes, table: 'festival', key: [1n], inputs: [] })
        expect(deleted.workspace.table.records.map(record => record.values)).toEqual([[2n, 'Spätschicht', null]])
    })

    it('erhält NULL, leeren Text, BLOB und große Ganzzahlen über Export und Import', () => {
        const created = run({ action: 'sql', sql: `
            CREATE TABLE werte (id INTEGER PRIMARY KEY, leer TEXT, fehlt TEXT, bild BLOB);
            INSERT INTO werte VALUES (9223372036854775807, '', NULL, x'89504e47');
        ` })
        const imported = run({ action: 'import', bytes: created.bytes })
        expect(imported.workspace.table.records[0].values).toEqual([
            9223372036854775807n, '', null, new Uint8Array([0x89, 0x50, 0x4e, 0x47]),
        ])
        expect(() => run({ action: 'import', bytes: new Uint8Array(100) })).toThrow('SQLite-Datenbankdatei')
    })

    it('führt mehrere SQLite-Anweisungen mit JOIN, Fensterfunktion, CTE, JSON und einer Ansicht aus', () => {
        const example = run({ action: 'example' })
        const response = run({ action: 'sql', bytes: example.bytes, sql: `
            CREATE VIEW geraete_mit_raum AS SELECT g.name, s.raum FROM geraet g JOIN standort s ON s.id=g.standort_id;
            WITH anzahl AS (SELECT raum, COUNT(*) AS n FROM geraete_mit_raum GROUP BY raum)
            SELECT raum, n, RANK() OVER (ORDER BY n DESC), json_extract('{"ok":true}', '$.ok')
            FROM anzahl ORDER BY n DESC;
            SELECT id FROM geraet WHERE id < 0;
        ` })
        expect(response.query.results.map(result => result.rows)).toEqual([
            [['Studio', 3n, 1n, 1n], ['Medienraum', 2n, 2n, 1n]], [],
        ])
        expect(response.workspace.objects).toContainEqual(expect.objectContaining({ name: 'geraete_mit_raum', type: 'view' }))
    })

    it('belässt die Ausgangsdatei bei einem SQL-Fehler und akzeptiert abgeschlossene Transaktionen', () => {
        const before = run({ action: 'example' })
        expect(() => run({ action: 'sql', bytes: before.bytes, sql: 'DELETE FROM geraet; BAD SQL;' })).toThrow()
        expect(() => run({ action: 'sql', bytes: before.bytes, sql: 'BEGIN; DELETE FROM geraet;' })).toThrow('Transaktion')
        expect(run({ action: 'inspect', bytes: before.bytes, table: 'geraet' }).workspace.table.records).toHaveLength(5)
        expect(run({ action: 'sql', bytes: before.bytes, sql: 'BEGIN; DELETE FROM geraet; COMMIT;' }).workspace.table.records).toHaveLength(0)
    })

    it('bearbeitet Tabellen mit zusammengesetztem Primärschlüssel ohne rowid und prüft Fremdschlüssel', () => {
        const before = run({ action: 'sql', sql: `
            CREATE TABLE raum (name TEXT PRIMARY KEY) WITHOUT ROWID;
            INSERT INTO raum VALUES ('Studio');
            CREATE TABLE termin (raum TEXT REFERENCES raum(name), tag INTEGER, film TEXT, PRIMARY KEY (raum, tag)) WITHOUT ROWID;
            INSERT INTO termin VALUES ('Studio', 1, 'A'), ('Studio', 2, 'B');
        ` })
        const records = run({ action: 'inspect', bytes: before.bytes, table: 'termin' }).workspace.table.records
        const edit = { action: 'record', operation: 'update', table: 'termin', key: records[1].key, bytes: before.bytes }
        const after = run({ ...edit, inputs: [{ name: 'film', mode: 'value', value: 'C' }] })
        expect(after.workspace.table.records.map(record => record.values[2])).toEqual(['A', 'C'])
        expect(() => run({ ...edit, inputs: [{ name: 'raum', mode: 'value', value: 'Fehlt' }] })).toThrow('FOREIGN KEY')
    })

    it('lädt das Schulkino-Festival mit 18 Feldern, offenen Terminen und großen Dateigrößen', () => {
        const festival = run({ action: 'festival' })
        expect(festival.workspace.table.fields).toHaveLength(18)
        const result = run({ action: 'sql', bytes: festival.bytes, sql: `
            SELECT titel, dateigroesse_bytes, vorfuehrdatum, json_array_length(untertitel_sprachen)
            FROM festivalfilme WHERE id = 2;
        ` })
        expect(result.query.results[0].rows).toEqual([['Spuren am Fluss', 5120000000n, null, 0n]])
    })

    it('begrenzt die Vorschau langer Abfragen und zeigt die Größe der BLOBs im SQL-Ergebnis', () => {
        const result = run({ action: 'sql', sql: `
            WITH RECURSIVE n(i) AS (VALUES(1) UNION ALL SELECT i+1 FROM n WHERE i < 110)
            SELECT i, zeroblob(2048), hex(zeroblob(1024)) FROM n;
        ` }).query.results[0]
        expect(result.more).toBe(true)
        expect(result.rows).toHaveLength(100)
        expect(result.rows[0]).toEqual([1n, { blobLength: 2048 }, `${'0'.repeat(1000)}…`])
    })
})
