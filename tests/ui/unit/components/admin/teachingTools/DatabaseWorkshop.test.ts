import { beforeAll, describe, expect, it } from 'vitest'
import initSqlJs from 'sql.js'
import { mount } from '@vue/test-utils'
import DatabaseWorkshopRecordForm from '@/pages/admin/teachingTools/DatabaseWorkshopRecordForm.vue'
import DatabaseWorkshopTableForm from '@/pages/admin/teachingTools/DatabaseWorkshopTableForm.vue'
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
    it('fügt direkt eingegebene Werte ein und unterscheidet Leertext, NULL, Standardwert und Auto-ID', async () => {
        const created = run({ action: 'sql', table: 'probe', sql: `
            CREATE TABLE probe (id INTEGER PRIMARY KEY, titel TEXT NOT NULL, leer TEXT, fehlt TEXT,
                status TEXT DEFAULT 'Offen', erlaubt BOOLEAN, nummer INTEGER, daten JSON TEXT, bild BLOB);
        ` })
        const form = mount(DatabaseWorkshopRecordForm, { props: { fields: created.workspace.table.fields } })
        const field = (name: string) => form.findAll('[role="group"]').find(group => group.get('label').text() === name)!
        const value = (name: string) => field(name).get('input, textarea, select')
        expect(form.findAll('select')).toHaveLength(1)
        expect(field('titel').find('button').exists()).toBe(false)
        expect(field('id').get('button').attributes('aria-pressed')).toBe('true')
        expect(field('fehlt').get('button').attributes('aria-pressed')).toBe('true')
        expect(field('status').findAll('button')[1].attributes('aria-pressed')).toBe('true')
        await value('titel').setValue('Testlauf')
        await field('leer').get('button').trigger('click')
        await value('erlaubt').setValue('0')
        await value('nummer').setValue('9223372036854775807')
        await value('daten').setValue('{"erlaubt":false}')
        await value('bild').setValue('89504E47')
        await form.get('form').trigger('submit')
        const inserted = run({ action: 'record', operation: 'insert', table: 'probe', bytes: created.bytes,
            inputs: form.emitted('save')?.[0][0] })
        expect(inserted.workspace.table.records[0].values).toEqual([
            1n, 'Testlauf', '', null, 'Offen', 0n, 9223372036854775807n, '{"erlaubt":false}', new Uint8Array([0x89, 0x50, 0x4e, 0x47]),
        ])
        form.unmount()
    })

    it('bearbeitet nur gewählte Werte und unterscheidet Abbrechen von Speichern', async () => {
        const existing = run({ action: 'sql', table: 'probe', sql: `
            CREATE TABLE probe (id INTEGER PRIMARY KEY, notiz VARCHAR(80), fehlt TEXT, nummer INTEGER);
            INSERT INTO probe VALUES (10, 'Erste Zeile' || char(10) || 'Zweite Zeile', NULL, 0);
        ` })
        const { fields, records } = existing.workspace.table
        const form = mount(DatabaseWorkshopRecordForm, { props: { fields, record: records[0] } })
        const field = (name: string) => form.findAll('[role="group"]').find(group => group.get('label').text() === name)!
        expect(field('notiz').get('textarea').element.value).toBe('Erste Zeile\nZweite Zeile')
        expect(field('id').find('button').exists()).toBe(false)
        expect(field('nummer').get('input').element.value).toBe('0')
        await field('fehlt').get('textarea').setValue('Entwurf')
        await field('fehlt').get('button').trigger('click')
        await field('nummer').get('button').trigger('click')
        await form.findAll('button').find(button => button.text() === 'Abbrechen')!.trigger('click')
        expect(form.emitted('cancel')).toHaveLength(1)
        expect(form.emitted('save')).toBeUndefined()
        await form.get('form').trigger('submit')
        const changes = form.emitted('save')?.[0][0]
        expect(changes).toEqual([{ name: 'nummer', mode: 'null', value: '0' }])
        const updated = run({ action: 'record', operation: 'update', table: 'probe', bytes: existing.bytes,
            key: records[0].key, inputs: changes })
        expect(updated.workspace.table.records[0].values).toEqual([10n, 'Erste Zeile\nZweite Zeile', null, null])
        form.unmount()
    })

    it('legt eine Tabelle aus dem Formular an, vergibt IDs automatisch und bearbeitet genau den gewählten Datensatz', () => {
        const sql = createTableSql('festival', [
            { name: 'id', type: 'INTEGER', args: '', primary: true, autoIncrement: true },
            { name: 'titel', type: 'VARCHAR', args: '12', required: true },
            { name: 'untertitel', type: 'BOOLEAN', args: '' },
        ])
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
        const highestDeleted = run({ action: 'record', operation: 'delete', bytes: deleted.bytes, table: 'festival', key: [2n], inputs: [] })
        expect(insert(highestDeleted.bytes, 'Premiere').workspace.table.records[0].values[0]).toBe(3n)
    })

    it('bindet Auto-Increment an das gewählte INTEGER-Feld und übernimmt es nicht in einen anderen Schlüssel', async () => {
        const form = mount(DatabaseWorkshopTableForm)
        await form.get('input[placeholder]').setValue('kunden')
        const fields = form.findAll('fieldset')
        await fields[1].get('input:not([type])').setValue('name')
        const automaticId = fields[0].findAll<HTMLInputElement>('input[type="checkbox"]')[1]
        const automaticName = fields[1].findAll<HTMLInputElement>('input[type="checkbox"]')[1]
        expect(automaticId.element.checked).toBe(true)
        expect(automaticName.element.disabled).toBe(true)
        expect(form.get('pre').text()).toContain('"id" INTEGER PRIMARY KEY AUTOINCREMENT')
        await automaticId.setValue(false)
        expect(form.get('pre').text()).not.toContain('AUTOINCREMENT')
        await automaticId.setValue(true)
        await fields[1].get('select').setValue('INTEGER')
        await fields[1].findAll('input[type="checkbox"]')[0].setValue(true)
        expect(automaticId.element.checked).toBe(false)
        expect(automaticId.element.disabled).toBe(true)
        expect(form.get('pre').text()).toContain('PRIMARY KEY ("id", "name")')
        await fields[0].findAll('input[type="checkbox"]')[0].setValue(false)
        expect(automaticName.element.checked).toBe(false)
        expect(automaticName.element.disabled).toBe(false)
        expect(form.get('pre').text()).toContain('"name" INTEGER PRIMARY KEY')
        expect(form.get('pre').text()).not.toContain('AUTOINCREMENT')
        form.unmount()
    })

    it('ändert Felder mit Beziehungen und bewahrt Daten, Indizes, Trigger und Regeln', () => {
        const initial = run({ action: 'sql', sql: `
            CREATE TABLE protokoll (wert TEXT);
            CREATE TABLE kunden (id INTEGER PRIMARY KEY, name TEXT DEFAULT 'Unbekannt' CHECK(length(name) > 0));
            CREATE TABLE bestellungen (kunde INTEGER REFERENCES kunden(id) ON DELETE CASCADE);
            CREATE INDEX kunden_name ON kunden (name);
            CREATE VIEW kundenliste AS SELECT name FROM kunden;
            CREATE TRIGGER kunden_insert AFTER INSERT ON kunden BEGIN INSERT INTO protokoll VALUES (NEW.name); END;
            INSERT INTO kunden (id, name) VALUES (2, 'Ada'), (5, 'Tom');
            INSERT INTO bestellungen VALUES (5);
        ` })
        const rename = run({ action: 'structure', bytes: initial.bytes, table: 'kunden', column: 'id', changes: { name: 'kundennummer' } })
        const edit = run({ action: 'structure', bytes: rename.bytes, table: 'kunden', column: 'name',
            changes: { type: 'VARCHAR', args: '20', required: true, unique: true, fallback: "'Offen'" } })
        const on = run({ action: 'structure', bytes: edit.bytes, table: 'kunden', column: 'kundennummer', changes: { autoIncrement: true } })
        expect(on.workspace.table.fields[0]).toMatchObject({ name: 'kundennummer', autoIncrement: true })
        expect(on.workspace.table.records.map(record => record.values)).toEqual([[2n, 'Ada'], [5n, 'Tom']])
        const created = run({ action: 'sql', bytes: on.bytes, table: 'kunden', sql: `
            INSERT INTO kunden (name) VALUES ('Lin');
            DELETE FROM kunden WHERE kundennummer = 6;
            SELECT kunde FROM bestellungen;
            SELECT name FROM kundenliste ORDER BY name;
            SELECT "to" FROM pragma_foreign_key_list('bestellungen');
            SELECT name FROM pragma_index_list('kunden') WHERE name = 'kunden_name';
        ` })
        expect(created.query.results.map(result => result.rows)).toEqual([[[5n]], [['Ada'], ['Tom']], [['kundennummer']], [['kunden_name']]])
        const updated = run({ action: 'structure', bytes: created.bytes, table: 'kunden', column: 'name', changes: { fallback: "'Neu'" } })
        const inserted = run({ action: 'sql', bytes: updated.bytes, sql: `
            INSERT INTO kunden DEFAULT VALUES;
            SELECT kundennummer, name FROM kunden WHERE name = 'Neu';
            SELECT wert FROM protokoll ORDER BY rowid;
        ` })
        expect(inserted.query.results.map(result => result.rows)).toEqual([[[7n, 'Neu']], [['Ada'], ['Tom'], ['Lin'], ['Neu']]])
        expect(() => run({ action: 'sql', bytes: inserted.bytes, sql: "INSERT INTO kunden (name) VALUES ('');" })).toThrow('CHECK')
        const off = run({ action: 'structure', bytes: inserted.bytes, table: 'kunden', column: 'kundennummer', changes: { autoIncrement: false } })
        expect(off.workspace.table.fields[0]).toMatchObject({ autoIncrement: false, automatic: true })
        const reused = run({ action: 'sql', bytes: off.bytes, sql: `
            DELETE FROM kunden WHERE kundennummer = 7;
            INSERT INTO kunden (name) VALUES ('Eva');
            SELECT kundennummer FROM kunden WHERE name = 'Eva';
        ` })
        expect(reused.query.results[0].rows).toEqual([[6n]])
    })

    it('verwirft unvereinbare Änderungen samt Umbenennung und lässt beide Laborbeispiele bearbeiten', () => {
        const created = run({ action: 'sql', sql: `
            CREATE TABLE kunden (id INTEGER PRIMARY KEY, name TEXT COLLATE NOCASE);
            INSERT INTO kunden (name) VALUES ('123'), ('123'), (NULL);
        ` })
        const edit = { action: 'structure', bytes: created.bytes, table: 'kunden', column: 'name' }
        expect(() => run({ ...edit, changes: { name: 'firma', unique: true } })).toThrow('Struktur unverändert')
        expect(() => run({ ...edit, changes: { required: true } })).toThrow('NULL-Werte')
        expect(() => run({ ...edit, changes: { type: 'INTEGER' } })).toThrow('Werte oder Zeilennummern umwandeln')
        const original = run({ action: 'inspect', bytes: created.bytes, table: 'kunden' })
        expect(original.workspace.table.fields.map(field => field.name)).toEqual(['id', 'name'])
        expect(original.workspace.table.records.map(record => record.values)).toEqual([[1n, '123'], [2n, '123'], [3n, null]])
        for (const [action, table, column] of [['example', 'geraet', 'name'], ['festival', 'festivalfilme', 'titel']]) {
            const existing = run({ action })
            const altered = run({ action: 'structure', bytes: existing.bytes, table, column, changes: { fallback: "'Offen'" } })
            expect(altered.workspace.table.records).toEqual(existing.workspace.table.records)
        }
    })

    it('ersetzt ein bisheriges Typenlimit und schützt eine inzwischen geänderte Struktur', () => {
        const sql = createTableSql('beitrag', [
            { name: 'id', type: 'INTEGER', args: '', primary: true },
            { name: 'name', type: 'VARCHAR', args: '5' },
        ])
        const before = run({ action: 'sql', table: 'beitrag', sql: `${sql} INSERT INTO beitrag (name) VALUES ('Ada');` })
        const request = { action: 'structure', table: 'beitrag', column: 'name', expectedSql: before.workspace.table.sql }
        const after = run({ ...request, bytes: before.bytes, changes: { type: 'VARCHAR', args: '10' } })
        expect(() => run({ ...request, bytes: after.bytes, changes: { unique: true } })).toThrow('inzwischen geändert')
        const inserted = run({ action: 'sql', bytes: after.bytes, table: 'beitrag', sql: "INSERT INTO beitrag (name) VALUES ('Antonino');" })
        expect(inserted.workspace.table.records.map(record => record.values)).toEqual([[1n, 'Ada'], [2n, 'Antonino']])
        expect(() => run({ action: 'sql', bytes: inserted.bytes, sql: "INSERT INTO beitrag (name) VALUES ('Name der zu lang ist');" })).toThrow('CHECK')
    })

    it('ändert SQLite-Tabellenschlüssel und lässt nicht sicher umbenennbare Felder unverändert', () => {
        const original = run({ action: 'sql', sql: `
            CREATE TABLE kunden (id INTEGER, name TEXT DEFAULT 'Offen', CONSTRAINT kunden_pk PRIMARY KEY (id), UNIQUE(name));
            CREATE TABLE adressen (id INTEGER, name TEXT);
            CREATE VIEW kundenadressen AS SELECT * FROM kunden NATURAL JOIN adressen;
            INSERT INTO kunden (id, name) VALUES (10, 'Ada');
        ` })
        const edit = { action: 'structure', table: 'kunden', bytes: original.bytes }
        expect(() => run({ ...edit, column: 'name', changes: { name: 'kontakt' } })).toThrow('NATURAL oder USING')
        const on = run({ ...edit, column: 'id', changes: { autoIncrement: true } })
        const after = run({ ...edit, bytes: on.bytes, column: 'name', changes: { unique: false, fallback: '' } })
        expect(after.workspace.table.fields[1]).toMatchObject({ unique: false, fallback: null })
        expect(after.workspace.table.fields[0].autoIncrement).toBe(true)
        const off = run({ ...edit, bytes: after.bytes, column: 'id', changes: { autoIncrement: false } })
        expect(off.workspace.table.fields[0].autoIncrement).toBe(false)
        const inserted = run({ action: 'sql', bytes: off.bytes, table: 'kunden', sql: "INSERT INTO kunden (name) VALUES ('Ada');" })
        expect(inserted.workspace.table.records.map(record => record.values)).toEqual([[10n, 'Ada'], [11n, 'Ada']])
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
