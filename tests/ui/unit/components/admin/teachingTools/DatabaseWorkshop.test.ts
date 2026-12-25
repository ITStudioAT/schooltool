import { afterEach, beforeAll, describe, expect, it, vi } from 'vitest'
import initSqlJs from 'sql.js'
import { defineComponent, h } from 'vue'
import { mount } from '@vue/test-utils'
import type { DOMWrapper, VueWrapper } from '@vue/test-utils'
import DatabaseWorkshop from '@/pages/admin/teachingTools/DatabaseWorkshop.vue'
import DatabaseWorkshopRecordForm from '@/pages/admin/teachingTools/DatabaseWorkshopRecordForm.vue'
import DatabaseWorkshopTableForm from '@/pages/admin/teachingTools/DatabaseWorkshopTableForm.vue'
import { processWorkshopRequest } from '@/pages/admin/teachingTools/databaseWorkshopEngine'
import { createTableSql } from '@/pages/admin/teachingTools/databaseWorkshopSchema'

const workshopSnapshots = vi.hoisted(
    () => new Map<string, {
        revision: number, bytes: Uint8Array | null, name?: string | null, draftTables?: string[],
        savedQueries?: { name: string, sql: string }[], festivalExampleChecked?: boolean,
    }>(),
)

vi.mock('@/pages/admin/teachingTools/databaseWorkshopStorage', () => ({
    openWorkshopStorage: async () => ({ close() {} }),
    readWorkshopSnapshot: async (_storage: unknown, account: string) =>
        workshopSnapshots.get(account) ?? { revision: 0, bytes: null },
    saveWorkshopSnapshot: async (
        _storage: unknown,
        account: string,
        revision: number,
        bytes: Uint8Array | null,
        name: string | null = null,
        draftTables: string[] = [],
        savedQueries: { name: string, sql: string }[] = [],
    ) => {
        if ((workshopSnapshots.get(account)?.revision ?? 0) !== revision) return null
        workshopSnapshots.set(account, {
            revision: revision + 1,
            bytes: bytes === null ? null : new Uint8Array(bytes),
            name: bytes === null ? null : name,
            festivalExampleChecked: true,
            ...(draftTables.length ? { draftTables: [...draftTables] } : {}),
            ...(savedQueries.length ? { savedQueries: savedQueries.map(query => ({ ...query })) } : {}),
        })
        return revision + 1
    },
}))

let SQLite: Awaited<ReturnType<typeof initSqlJs>>

beforeAll(async () => {
    SQLite = await initSqlJs()
})

function run(request: Record<string, unknown>) {
    return processWorkshopRequest(SQLite, request)
}

class WorkshopWorkerDouble {
    onmessage: ((event: { data: unknown }) => void) | null = null
    postMessage(message: Record<string, unknown>) {
        const request = 'workshopModule' in message ? message.request as Record<string, unknown> : message
        queueMicrotask(() => {
            try {
                this.onmessage?.({ data: run(request) })
            } catch (error) {
                this.onmessage?.({ data: { error: error instanceof Error ? error.message : String(error) } })
            }
        })
    }

    terminate() {
        this.onmessage = null
    }
}

function findExactButton(wrapper: VueWrapper | DOMWrapper<Element>, label: string) {
    return wrapper.findAll('button').find(button => button.text().replace(/\s+/g, ' ').trim() === label)
}

const WorkshopDialogStub = defineComponent({
    name: 'VDialog',
    inheritAttrs: false,
    props: {
        modelValue: { type: Boolean, default: false },
        persistent: { type: Boolean, default: false },
    },
    emits: ['update:modelValue', 'after-leave'],
    setup(props, { attrs, slots }) {
        return () => props.modelValue
            ? h('section', { ...attrs, role: 'dialog' }, slots.default?.())
            : null
    },
})

const WorkshopTextFieldStub = defineComponent({
    name: 'VTextField',
    inheritAttrs: false,
    props: {
        id: { type: String, default: undefined },
        modelValue: { type: String, default: '' },
        label: { type: String, default: '' },
        disabled: { type: Boolean, default: false },
    },
    emits: ['update:modelValue'],
    setup(props, { emit }) {
        return () => h('div', { class: 'workshop-text-field-stub' }, [
            h('label', { for: props.id }, props.label),
            h('input', {
                id: props.id,
                type: 'text',
                value: props.modelValue,
                disabled: props.disabled,
                onInput: (event: Event) => emit('update:modelValue', (event.target as HTMLInputElement).value),
            }),
        ])
    },
})

const WorkshopButtonStub = defineComponent({
    name: 'VBtn',
    props: {
        type: { type: String, default: 'button' },
        disabled: { type: Boolean, default: false },
        loading: { type: Boolean, default: false },
    },
    setup(props, { slots }) {
        return () => h('button', {
            type: props.type,
            disabled: props.disabled || props.loading,
        }, slots.default?.())
    },
})

const WorkshopFormStub = defineComponent({
    name: 'VForm',
    inheritAttrs: false,
    setup(_, { attrs, slots }) {
        return () => h('form', attrs, slots.default?.())
    },
})

function expectEmptyWorkshop(wrapper: VueWrapper) {
    const main = wrapper.get('[aria-label="Arbeitsbereich"]')
    expect(main.find('#workshop-database-name').exists()).toBe(false)
    expect(main.findAll('input')).toHaveLength(0)
    expect(main.findAll('form')).toHaveLength(0)
    expect(wrapper.find('#workshop-database-name').exists()).toBe(false)
    expect(wrapper.find('[role="dialog"]').exists()).toBe(false)
    const launcher = findExactButton(wrapper, 'Datenbank anlegen')
    expect(launcher).toBeDefined()
    expect(launcher!.element).not.toBeDisabled()
    expect(findExactButton(wrapper, 'Anlegen')).toBeUndefined()
    expect(findExactButton(wrapper, 'Importieren')!.element).not.toBeDisabled()
    expect(findExactButton(wrapper, 'Datenbank löschen')).toBeUndefined()
    expect(findExactButton(wrapper, 'Leere Datenbank starten')).toBeUndefined()
    expect(wrapper.findAll('aside h2').map(heading => heading.text())).toEqual(['Datenbank'])
    expect(wrapper.get('aside').text()).not.toContain('Tabellen')
    expect(wrapper.find('aside ul').exists()).toBe(false)
    expect(wrapper.find('#workshop-table-heading').exists()).toBe(false)
    expect(wrapper.text()).not.toContain('Neue Tabelle')
    expect(wrapper.text()).not.toContain('Beispieldatenbanken')
    expect(wrapper.text()).not.toContain('Noch keine Tabellen')
    expect(wrapper.text()).not.toContain('Keine Tabellen in der Liste')
    for (const label of ['Datensätze', 'Struktur', 'SQL', 'Exportieren', 'Tabelle anlegen', 'Tabelle löschen']) {
        expect(findExactButton(wrapper, label)).toBeUndefined()
    }
}

describe('SQLite-Datenbank-Werkstatt', () => {
    it('begrenzt auch SQL und Beispieldaten auf 200 Datensätze je Tabelle', () => {
        const before = run({ action: 'sql', table: 'probe', sql: `
            CREATE TABLE probe (id INTEGER PRIMARY KEY);
            WITH RECURSIVE n(i) AS (VALUES(1) UNION ALL SELECT i+1 FROM n WHERE i < 199)
            INSERT INTO probe SELECT i FROM n;
        ` })
        expect(before.workspace.table.recordCount).toBe(199)
        const request = { bytes: before.bytes, table: 'probe' }
        expect(() => run({ ...request, action: 'seedRecords', rows: [[], []] })).toThrow(/200/)
        const full = run({ ...request, action: 'record', operation: 'insert', inputs: [] })
        expect(full.workspace.table.recordCount).toBe(200)
        expect(() => run({ ...request, bytes: full.bytes, action: 'record', operation: 'insert', inputs: [] }))
            .toThrow(/200/)
        expect(() => run({ ...request, bytes: full.bytes, action: 'sql', sql: 'INSERT INTO probe DEFAULT VALUES;' }))
            .toThrow(/200/)
        const updated = run({ ...request, bytes: full.bytes, action: 'sql', sql: 'UPDATE probe SET id = 1000 WHERE id = 1;' })
        expect(updated.workspace.table.recordCount).toBe(200)
        const linked = run({ ...request, bytes: updated.bytes, action: 'sql', sql: `
            CREATE TABLE eingang (id INTEGER);
            CREATE TRIGGER protokoll AFTER INSERT ON eingang BEGIN INSERT INTO probe (id) VALUES (NEW.id); END;
        ` })
        expect(() => run({ bytes: linked.bytes, action: 'sql', sql: 'INSERT INTO eingang VALUES (301);' })).toThrow(/200/)
        expect(run({ bytes: linked.bytes, action: 'inspect', table: 'eingang' }).workspace.table.records).toEqual([])
    })

    it('weist zu große Importtabellen zurück und erlaubt den Abbau älterer Bestände', () => {
        const database = new SQLite.Database()
        const oversized = database.run(`
            CREATE TABLE "alte notizen" (id INTEGER PRIMARY KEY);
            WITH RECURSIVE n(i) AS (VALUES(1) UNION ALL SELECT i+1 FROM n WHERE i < 202)
            INSERT INTO "alte notizen" SELECT i FROM n;
        `).export()
        database.close()
        expect(() => run({ action: 'import', bytes: oversized })).toThrow(/alte notizen.*200|200.*alte notizen/)
        const inspect = (bytes: Uint8Array) => run({ action: 'inspect', bytes, table: 'alte notizen' }).workspace.table
        expect(inspect(oversized).recordCount).toBe(202)
        const query = run({ action: 'sql', bytes: oversized, sql: 'SELECT count(*) FROM "alte notizen";' })
        expect(query.query.results[0].rows).toEqual([[202n]])
        expect(() => run({ action: 'sql', bytes: oversized, sql: 'INSERT INTO "alte notizen" DEFAULT VALUES;' })).toThrow(/200/)
        const reduced = run({ action: 'sql', bytes: oversized, sql: 'DELETE FROM "alte notizen" WHERE id = 202;' })
        expect(inspect(reduced.bytes).recordCount).toBe(201)
    })

    it('fügt bis zu 100 Beispielzeilen hinzu und verwirft bei einem Fehler die ganze Serie', () => {
        const before = run({ action: 'sql', table: 'probe', sql: `
            CREATE TABLE probe (id INTEGER PRIMARY KEY, code TEXT NOT NULL UNIQUE ON CONFLICT REPLACE);
            INSERT INTO probe (code) VALUES ('bestanden');
        ` })
        const input = (value: string) => [{ name: 'code', mode: 'value', value }]
        const request = { action: 'seedRecords', bytes: before.bytes, table: 'probe', expectedSql: before.workspace.table.sql }
        expect(() => run({ ...request, rows: [input('neu'), input('bestanden')] })).toThrow(/Zeile 2/)
        expect(run({ action: 'inspect', bytes: before.bytes, table: 'probe' }).workspace.table.records.map(record => record.values))
            .toEqual([[1n, 'bestanden']])
        expect(() => run({ ...request, rows: Array.from({ length: 101 }, (_, index) => input(String(index))) }))
            .toThrow(/100/)

        const saved = run({ ...request, rows: Array.from({ length: 100 }, (_, index) => input(String(index))) })
        const output = run({ action: 'sql', bytes: saved.bytes, sql: 'SELECT count(*), max(id) FROM probe;' })
        expect(output.query.results[0].rows).toEqual([[101n, 101n]])
    })

    it('schützt Primärschlüssel, referenzierte Felder, die letzte Spalte und ein inzwischen geändertes Schema', () => {
        const before = run({ action: 'sql', table: 'kunden', sql: `
            CREATE TABLE kunden (id INTEGER PRIMARY KEY, nummer INTEGER, name TEXT);
            CREATE UNIQUE INDEX kundennummer ON kunden (nummer);
            CREATE TABLE bestellungen (kunde INTEGER REFERENCES KUNDEN(NUMMER));
            CREATE TABLE aktiv (status TEXT);
            INSERT INTO kunden VALUES (1, 123, 'Ada');
            INSERT INTO bestellungen VALUES (123);
        ` })
        const request = { action: 'dropField', bytes: before.bytes, table: 'kunden' }
        expect(() => run({ ...request, column: 'id' })).toThrow(/Primärschlüssel/i)
        expect(() => run({ ...request, column: 'nummer' })).toThrow(/bestellungen/i)
        expect(() => run({ ...request, table: 'aktiv', column: 'status' })).toThrow(/letzte|mindestens/i)
        const changed = run({ action: 'sql', bytes: before.bytes, sql: 'ALTER TABLE kunden ADD COLUMN notiz TEXT;' })
        expect(() => run({ ...request, bytes: changed.bytes, column: 'name', expectedSql: before.workspace.table.sql }))
            .toThrow(/inzwischen/i)
        expect(run({ action: 'inspect', bytes: before.bytes, table: 'bestellungen' }).workspace.table.records[0].values).toEqual([123n])
    })

    it('verhindert das Löschen einer referenzierten Tabelle und lässt die verknüpften Daten erhalten', () => {
        const before = run({ action: 'sql', table: 'kunden', sql: `
            CREATE TABLE kunden (id INTEGER PRIMARY KEY);
            CREATE TABLE bestellungen (kunde INTEGER REFERENCES KUNDEN(id) ON DELETE CASCADE);
            INSERT INTO kunden VALUES (1);
            INSERT INTO bestellungen VALUES (1);
        ` })
        expect(() => run({ action: 'dropTable', bytes: before.bytes, table: 'kunden' })).toThrow('bestellungen')
        const stillThere = run({ action: 'inspect', bytes: before.bytes, table: 'bestellungen' }).workspace.table
        expect(stillThere.records.map(record => record.values)).toEqual([[1n]])
    })

    it('schützt abhängige Ansichten und löscht eine Tabelle erst auf dem bestätigten Schema', () => {
        const before = run({ action: 'sql', table: 'probe', sql: `
            CREATE TABLE probe (titel TEXT);
            CREATE VIEW liste AS SELECT titel FROM probe;
        ` })
        expect(() => run({ action: 'dropTable', bytes: before.bytes, table: 'liste' })).toThrow()
        expect(() => run({ action: 'dropTable', bytes: before.bytes, table: 'probe' })).toThrow('liste')

        const prepared = run({ action: 'sql', bytes: before.bytes, sql: 'DROP VIEW liste; ALTER TABLE probe ADD COLUMN notiz TEXT;' })
        const request = { action: 'dropTable', bytes: prepared.bytes, table: 'probe' }
        expect(() => run({ ...request, expectedSql: before.workspace.table.sql })).toThrow('inzwischen')
        expect(run({ ...request, expectedSql: prepared.workspace.table.sql }).workspace.objects).toEqual([])
    })

    it('prüft einen geplanten Tabellennamen, ohne eine SQLite-Tabelle anzulegen', () => {
        const before = run({ action: 'sql', sql: 'CREATE TABLE probe (titel TEXT); CREATE INDEX titel_index ON probe (titel);' })
        const request = { action: 'checkTableName', bytes: before.bytes }
        for (const table of ['PROBE', 'titel_index', 'sqlite_geplant']) {
            expect(() => run({ ...request, table })).toThrow()
        }
        const checked = run({ ...request, table: 'katalog' })
        expect(checked.workspace.objects.map(object => object.name)).toEqual(['probe'])
        expect(checked.bytes).toBeUndefined()
    })

    it('fügt einer befüllten Tabelle ein leeres Feld hinzu und lehnt unvereinbare Pflichtfelder ab', () => {
        const before = run({ action: 'sql', table: 'probe', sql: `
            CREATE TABLE probe (titel TEXT);
            INSERT INTO probe (rowid, titel) VALUES (10, 'Erster Eintrag');
        ` })
        const request = { action: 'addField', table: 'probe', bytes: before.bytes, expectedSql: before.workspace.table.sql }
        const field = { name: 'notiz', type: 'TEXT', args: '' }
        expect(() => run({ ...request, column: { ...field, required: true } })).toThrow()
        const saved = run({ ...request, column: { ...field, unique: true } })
        expect(saved.workspace.table.fields.map(item => item.name)).toEqual(['titel', 'notiz'])
        expect(saved.workspace.table.fields[1].unique).toBe(true)
        expect(saved.workspace.table.records).toEqual([{ key: [10n], values: ['Erster Eintrag', null] }])
        expect(() => run({ ...request, bytes: saved.bytes, column: { ...field, name: 'spaeter' } })).toThrow('inzwischen')
    })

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

    it('beginnt ohne Felder und legt nur ausdrücklich hinzugefügte Felder an', async () => {
        const form = mount(DatabaseWorkshopTableForm, { props: { tableName: 'notizen' } })
        const submit = form.get('button[type="submit"]')
        expect(form.findAll('fieldset')).toHaveLength(0)
        expect(submit.element).toBeDisabled()
        await form.get('form').trigger('submit')
        expect(form.emitted('create')).toBeUndefined()

        await findExactButton(form, 'Feld hinzufügen')!.trigger('click')
        const name = form.get<HTMLInputElement>('fieldset input[required]')
        expect(name.element.value).toBe('')
        await name.setValue('titel')
        expect(submit.element).not.toBeDisabled()
        await form.get('form').trigger('submit')
        const [sql, createdTable] = form.emitted('create')![0]
        const table = run({ action: 'create', sql, createdTable }).workspace.table
        expect(table.fields.map(field => field.name)).toEqual(['titel'])

        await findExactButton(form, 'Entfernen')!.trigger('click')
        expect(form.findAll('fieldset')).toHaveLength(0)
        expect(submit.element).toBeDisabled()
        form.unmount()
    })

    it('bindet Auto-Increment an das gewählte INTEGER-Feld und übernimmt es nicht in einen anderen Schlüssel', async () => {
        const form = mount(DatabaseWorkshopTableForm, { props: { tableName: 'kunden' } })
        await findExactButton(form, 'Feld hinzufügen')!.trigger('click')
        await findExactButton(form, 'Feld hinzufügen')!.trigger('click')
        const fields = form.findAll('fieldset')
        await fields[0].get('input[required]').setValue('id')
        await fields[0].get('select').setValue('INTEGER')
        await fields[1].get('input:not([type])').setValue('name')
        const primaryId = fields[0].findAll<HTMLInputElement>('input[type="checkbox"]')[0]
        const primaryName = fields[1].findAll<HTMLInputElement>('input[type="checkbox"]')[0]
        const automaticId = fields[0].findAll<HTMLInputElement>('input[type="checkbox"]')[1]
        const automaticName = fields[1].findAll<HTMLInputElement>('input[type="checkbox"]')[1]
        expect(primaryId.element.checked).toBe(false)
        expect(primaryName.element.checked).toBe(false)
        expect(automaticId.element.checked).toBe(false)
        expect(automaticId.element.disabled).toBe(true)
        expect(automaticName.element.checked).toBe(false)
        expect(automaticName.element.disabled).toBe(true)
        expect(form.get('pre').text()).not.toContain('PRIMARY KEY')
        expect(form.get('pre').text()).not.toContain('AUTOINCREMENT')

        await primaryId.setValue(true)
        expect(automaticId.element.checked).toBe(false)
        expect(automaticId.element.disabled).toBe(false)
        expect(automaticName.element.disabled).toBe(true)
        expect(form.get('pre').text()).toContain('"id" INTEGER PRIMARY KEY')
        expect(form.get('pre').text()).not.toContain('AUTOINCREMENT')
        await automaticId.setValue(true)
        expect(form.get('pre').text()).toContain('"id" INTEGER PRIMARY KEY AUTOINCREMENT')

        await fields[1].get('select').setValue('INTEGER')
        await primaryName.setValue(true)
        expect(automaticId.element.checked).toBe(false)
        expect(automaticId.element.disabled).toBe(true)
        expect(form.get('pre').text()).toContain('PRIMARY KEY ("id", "name")')
        await primaryId.setValue(false)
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

describe('DatabaseWorkshop mit lokalem Konto', () => {
    let workshop: VueWrapper | undefined
    let restoreDownloadCapture: (() => void) | undefined

    function openWorkshop(accountId: string, fakerEnabled = false) {
        workshop?.unmount()
        workshop = mount(DatabaseWorkshop, {
            props: { accountId, fakerEnabled },
            global: {
                stubs: {
                    'v-dialog': WorkshopDialogStub,
                    VDialog: WorkshopDialogStub,
                    'v-text-field': WorkshopTextFieldStub,
                    VTextField: WorkshopTextFieldStub,
                    'v-btn': WorkshopButtonStub,
                    VBtn: WorkshopButtonStub,
                    'v-form': WorkshopFormStub,
                    VForm: WorkshopFormStub,
                },
            },
        })
        return workshop
    }

    function getCreateDialogComponent(wrapper: VueWrapper) {
        return wrapper.getComponent(WorkshopDialogStub)
    }

    async function waitForEmptyWorkshop(wrapper: VueWrapper) {
        await vi.waitFor(() => {
            const launcher = findExactButton(wrapper, 'Datenbank anlegen')
            expect(launcher).toBeDefined()
            expect(launcher!.element).not.toBeDisabled()
        })
    }

    async function openDatabaseCreateDialog(wrapper: VueWrapper) {
        const launcher = findExactButton(wrapper, 'Datenbank anlegen')
        expect(launcher).toBeDefined()
        await launcher!.trigger('click')
        await vi.waitFor(() => expect(wrapper.find('#workshop-database-name').exists()).toBe(true))
        return wrapper.get('[role="dialog"]')
    }

    function listedTableNames(wrapper: VueWrapper) {
        return wrapper.findAll('aside ul button code').map(code => code.text())
    }

    async function openListedTable(wrapper: VueWrapper, name: string) {
        const button = wrapper.findAll('aside ul button').find(candidate => candidate.find('code').text() === name)
        expect(button).toBeDefined()
        await button!.trigger('click')
        await vi.waitFor(() => expect(wrapper.get('#workshop-table-heading').text()).toBe(name))
    }

    async function submitDatabaseName(wrapper: VueWrapper, name: string) {
        await wrapper.get('#workshop-database-name').setValue(name)
        const form = wrapper.findAll('form').find(candidate => candidate.find('#workshop-database-name').exists())
        expect(form).toBeDefined()
        await form!.trigger('submit')
    }

    async function createNamedDatabase(wrapper: VueWrapper, name: string) {
        await waitForEmptyWorkshop(wrapper)
        await openDatabaseCreateDialog(wrapper)
        await submitDatabaseName(wrapper, name)
        await vi.waitFor(() => {
            expect(wrapper.find('#workshop-database-name').exists()).toBe(false)
            expect(wrapper.find('[role="dialog"]').exists()).toBe(false)
            expect(findExactButton(wrapper, 'Datenbank löschen')).toBeDefined()
        })
        expect(findExactButton(wrapper, 'Datenbank anlegen')).toBeUndefined()
    }

    async function submitTableName(wrapper: VueWrapper, tableName: string) {
        await wrapper.findAll('aside button').find(button => button.text().endsWith('Neue Tabelle'))!.trigger('click')
        await wrapper.get('#workshop-table-name').setValue(tableName)
        await wrapper.get('[aria-labelledby="workshop-create-table-title"] form').trigger('submit')
    }

    async function createTableThroughForm(wrapper: VueWrapper, tableName: string, columnName = 'inhalt') {
        await submitTableName(wrapper, tableName)
        await vi.waitFor(() => expect(wrapper.get('#workshop-table-heading').text()).toBe(tableName))
        const tableForm = wrapper.getComponent(DatabaseWorkshopTableForm)
        await findExactButton(tableForm, 'Feld hinzufügen')!.trigger('click')
        await findExactButton(tableForm, 'Feld hinzufügen')!.trigger('click')
        const [idField, contentField] = tableForm.findAll('fieldset')
        await idField.get('input[required]').setValue('id')
        await idField.get('select').setValue('INTEGER')
        await contentField.get('input[required]').setValue(columnName)
        const idOptions = idField.findAll<HTMLInputElement>('input[type="checkbox"]')
        await idOptions[0].setValue(true)
        await idOptions[1].setValue(true)
        await tableForm.get('form').trigger('submit')
        await vi.waitFor(() => expect(wrapper.get('pre.definition').text()).toContain(`"${tableName}"`))
    }

    async function selectImportFile(wrapper: VueWrapper, file: File) {
        const picker = wrapper.get('input[type="file"]')
        Object.defineProperty(picker.element, 'files', { configurable: true, value: [file] })
        await picker.trigger('change')
    }

    function findConfirmationButton(wrapper: VueWrapper, label: string) {
        const confirmation = wrapper.find('section[aria-labelledby="workshop-confirmation"]')
        const scope = confirmation.exists() ? confirmation.findAll('button') : wrapper.findAll('button')
        return scope.find(button => button.text().replace(/\s+/g, ' ').trim() === label)
            ?? findExactButton(wrapper, label)
    }

    function captureExportDownloads() {
        const downloads: string[] = []
        const originalCreateObjectURL = URL.createObjectURL
        const originalRevokeObjectURL = URL.revokeObjectURL
        URL.createObjectURL = () => 'blob:workshop-test'
        URL.revokeObjectURL = () => {}
        const clickSpy = vi.spyOn(HTMLElement.prototype, 'click').mockImplementation(function (this: HTMLElement) {
            if (this.tagName === 'A') downloads.push((this as HTMLAnchorElement).download)
        })
        restoreDownloadCapture = () => {
            clickSpy.mockRestore()
            if (originalCreateObjectURL) URL.createObjectURL = originalCreateObjectURL
            if (originalRevokeObjectURL) URL.revokeObjectURL = originalRevokeObjectURL
        }
        return downloads
    }

    afterEach(() => {
        workshop?.unmount()
        workshop = undefined
        restoreDownloadCapture?.()
        restoreDownloadCapture = undefined
        vi.restoreAllMocks()
        vi.unstubAllGlobals()
        workshopSnapshots.clear()
    })

    it('legt für ein frisches Konto eine leere SQLite-DB an, erstellt eine Tabelle und hält Konten beim Wiederherstellen getrennt', async () => {
        const accountId = 'werkstatt-konto-a'
        const tableName = 'synthese_notizen'
        vi.stubGlobal('Worker', WorkshopWorkerDouble)
        const first = openWorkshop(accountId)

        await waitForEmptyWorkshop(first)
        expectEmptyWorkshop(first)
        expect(workshopSnapshots.has(accountId)).toBe(false)

        await createNamedDatabase(first, 'Notizdatenbank')
        await vi.waitFor(() => expect(first.text()).toContain('Noch keine Tabellen'))
        expect(first.findAll('aside h2').map(heading => heading.text())).toEqual(['Datenbank', 'Tabellen', 'Gespeicherte Abfragen'])
        expect(first.get('aside').text()).toContain('Notizdatenbank')
        expect(first.text()).not.toContain('Beispieldatenbanken')
        expect(workshopSnapshots.get(accountId)).toMatchObject({ revision: 1, name: 'Notizdatenbank', festivalExampleChecked: true })
        expect(run({ action: 'import', bytes: workshopSnapshots.get(accountId)?.bytes }).workspace.objects).toEqual([])
        expect(findExactButton(first, 'Exportieren')!.element).not.toBeDisabled()
        expect(findExactButton(first, 'Datenbank anlegen')).toBeUndefined()
        expect(findExactButton(first, 'Leere Datenbank starten')).toBeUndefined()

        await findExactButton(first, 'SQL')!.trigger('click')
        expect(first.find('#workshop-sql').exists()).toBe(true)
        await createTableThroughForm(first, tableName)
        expect(workshopSnapshots.get(accountId)?.name).toBe('Notizdatenbank')

        const reopened = openWorkshop(accountId)
        await vi.waitFor(() => expect(reopened.get('#workshop-table-heading').text()).toBe(tableName))
        expect(reopened.get('aside').text()).toContain('Notizdatenbank')
        expect(findExactButton(reopened, 'Datenbank löschen')!.element).not.toBeDisabled()
        expect(findExactButton(reopened, 'Leere Datenbank starten')).toBeUndefined()
        expect(findExactButton(reopened, 'Datenbank anlegen')).toBeUndefined()

        const otherAccount = openWorkshop('werkstatt-konto-b')
        await waitForEmptyWorkshop(otherAccount)
        expectEmptyWorkshop(otherAccount)
        expect(otherAccount.get('aside').text()).not.toContain('Notizdatenbank')
        expect(otherAccount.text()).not.toContain(tableName)
    })

    it('setzt eine unveränderte gespeicherte Festival-Beispieldatenbank mit Revisionsschutz auf null und entfernt sie dauerhaft', async () => {
        const accountId = 'werkstatt-konto-festival-original'
        const otherAccountId = 'werkstatt-konto-festival-anderes-konto'
        const festival = run({ action: 'festival' })
        workshopSnapshots.set(accountId, { revision: 3, bytes: festival.bytes })
        workshopSnapshots.set(otherAccountId, { revision: 1, bytes: festival.bytes })
        vi.stubGlobal('Worker', WorkshopWorkerDouble)

        const view = openWorkshop(accountId)
        await vi.waitFor(() => expect(workshopSnapshots.get(accountId)?.bytes).toBeNull())
        await waitForEmptyWorkshop(view)
        expectEmptyWorkshop(view)
        expect(workshopSnapshots.get(accountId)).toEqual({ revision: 4, bytes: null, name: null, festivalExampleChecked: true })
        expect(workshopSnapshots.get(otherAccountId)).toMatchObject({ revision: 1 })
        expect(workshopSnapshots.get(otherAccountId)?.bytes).toEqual(festival.bytes)

        const reopened = openWorkshop(accountId)
        await waitForEmptyWorkshop(reopened)
        expectEmptyWorkshop(reopened)
        expect(workshopSnapshots.get(accountId)).toEqual({ revision: 4, bytes: null, name: null, festivalExampleChecked: true })
    })

    it('lädt bei einer gleichzeitigen Änderung den neueren Stand statt ihn zu löschen', async () => {
        const accountId = 'werkstatt-konto-festival-konflikt'
        const festival = run({ action: 'festival' })
        const newer = run({ action: 'sql', bytes: festival.bytes, sql: 'CREATE TABLE notizen (inhalt TEXT);' })
        workshopSnapshots.set(accountId, { revision: 3, bytes: festival.bytes })
        const newerSnapshot = { revision: 4, bytes: newer.bytes, festivalExampleChecked: true }
        vi.stubGlobal('Worker', class extends WorkshopWorkerDouble {
            postMessage(message: Record<string, unknown>) {
                if (workshopSnapshots.get(accountId)?.revision === 3) workshopSnapshots.set(accountId, newerSnapshot)
                super.postMessage(message)
            }
        })

        const view = openWorkshop(accountId)

        await vi.waitFor(() => expect(listedTableNames(view)).toContain('notizen'))
        expect(workshopSnapshots.get(accountId)).toEqual(newerSnapshot)
    })

    it('behält eine unveränderte Festival-Datei mit gesetztem Prüfmerkmal beim Wiederherstellen', async () => {
        const accountId = 'werkstatt-konto-festival-geprueft'
        const festival = run({ action: 'festival' })
        workshopSnapshots.set(accountId, { revision: 1, bytes: festival.bytes, festivalExampleChecked: true })
        vi.stubGlobal('Worker', WorkshopWorkerDouble)

        const view = openWorkshop(accountId)
        await vi.waitFor(() => expect(listedTableNames(view)).toContain('festivalfilme'))
        await openListedTable(view, 'festivalfilme')

        expect(view.text()).toContain('Spuren am Fluss')
        expect(workshopSnapshots.get(accountId)).toMatchObject({ revision: 1, festivalExampleChecked: true })
        expect(workshopSnapshots.get(accountId)?.bytes).toEqual(festival.bytes)
        const saved = run({ action: 'inspect', bytes: workshopSnapshots.get(accountId)?.bytes, table: 'festivalfilme' })
        expect(saved.workspace.table.records).toEqual(festival.workspace.table.records)
    })

    it('behält eine Festival-Datei mit zusätzlicher Tabelle unverändert und listet alle Tabellen', async () => {
        const accountId = 'werkstatt-konto-festival-zusatz'
        const festival = run({ action: 'festival' })
        const { bytes } = run({ action: 'sql', bytes: festival.bytes, sql: "CREATE TABLE notizen (inhalt TEXT); INSERT INTO notizen VALUES ('Zusatz');" })
        workshopSnapshots.set(accountId, { revision: 2, bytes })
        vi.stubGlobal('Worker', WorkshopWorkerDouble)

        const view = openWorkshop(accountId)
        await vi.waitFor(() => expect(listedTableNames(view)).toContain('notizen'))

        expect(listedTableNames(view)).toEqual(expect.arrayContaining(['festivalfilme', 'notizen']))
        expect(listedTableNames(view)).toHaveLength(2)
        await openListedTable(view, 'festivalfilme')
        expect(view.text()).toContain('Spuren am Fluss')
        await openListedTable(view, 'notizen')
        expect(view.text()).toContain('Zusatz')

        const stored = workshopSnapshots.get(accountId)!
        expect(stored.revision).toBe(2)
        expect(stored.bytes).toEqual(bytes)
    })

    it('behält eine Festival-Datei mit geänderter Zeile unverändert und wieder sichtbar', async () => {
        const accountId = 'werkstatt-konto-festival-geaendert'
        const festival = run({ action: 'festival' })
        const changed = run({ action: 'sql', bytes: festival.bytes,
            sql: "UPDATE festivalfilme SET titel = 'Neue Fassung am Fluss' WHERE id = 2;" })
        workshopSnapshots.set(accountId, { revision: 5, bytes: changed.bytes })
        vi.stubGlobal('Worker', WorkshopWorkerDouble)

        const view = openWorkshop(accountId)
        await vi.waitFor(() => expect(listedTableNames(view)).toContain('festivalfilme'))
        await openListedTable(view, 'festivalfilme')

        expect(view.text()).toContain('Neue Fassung am Fluss')
        expect(view.text()).not.toContain('Spuren am Fluss')
        const stored = workshopSnapshots.get(accountId)!
        expect(stored.revision).toBe(5)
        expect(stored.bytes).toEqual(changed.bytes)
    })

    it('behält eine eigene Tabelle namens festivalfilme unverändert und sichtbar', async () => {
        const accountId = 'werkstatt-konto-eigenes-festival'
        const custom = run({ action: 'sql', sql: "CREATE TABLE festivalfilme (titel TEXT); INSERT INTO festivalfilme VALUES ('Eigenes Kino');" })
        workshopSnapshots.set(accountId, { revision: 1, bytes: custom.bytes })
        vi.stubGlobal('Worker', WorkshopWorkerDouble)

        const view = openWorkshop(accountId)
        await vi.waitFor(() => expect(listedTableNames(view)).toContain('festivalfilme'))
        await openListedTable(view, 'festivalfilme')

        expect(view.text()).toContain('Eigenes Kino')
        const stored = workshopSnapshots.get(accountId)!
        expect(stored.revision).toBe(1)
        expect(stored.bytes).toEqual(custom.bytes)
        const saved = run({ action: 'inspect', bytes: stored.bytes, table: 'festivalfilme' })
        expect(saved.workspace.table.fields.map(field => field.name)).toEqual(['titel'])
    })

    it('bereinigt eine byte-identisch importierte Festival-Datei weder beim Import noch beim erneuten Öffnen', async () => {
        const accountId = 'werkstatt-konto-festival-import'
        const festival = run({ action: 'festival' })
        vi.stubGlobal('Worker', WorkshopWorkerDouble)
        const view = openWorkshop(accountId)
        await waitForEmptyWorkshop(view)
        expect(findExactButton(view, 'Datenbank anlegen')).toBeDefined()

        await selectImportFile(view, new File([festival.bytes], 'festival.sqlite'))

        await vi.waitFor(() => expect(listedTableNames(view)).toContain('festivalfilme'))
        expect(workshopSnapshots.get(accountId)).toMatchObject({
            revision: 1, bytes: festival.bytes, name: 'festival', festivalExampleChecked: true,
        })
        expect(view.get('aside').text()).toContain('festival')
        await openListedTable(view, 'festivalfilme')
        expect(view.text()).toContain('Spuren am Fluss')

        const reopened = openWorkshop(accountId)
        await vi.waitFor(() => expect(listedTableNames(reopened)).toContain('festivalfilme'))
        expect(reopened.get('aside').text()).toContain('festival')
        expect(workshopSnapshots.get(accountId)).toMatchObject({ revision: 1, name: 'festival', festivalExampleChecked: true })
        const saved = run({ action: 'inspect', bytes: workshopSnapshots.get(accountId)?.bytes, table: 'festivalfilme' })
        expect(saved.workspace.table.records).toEqual(festival.workspace.table.records)
    })

    it('verlangt im Dialog einen Namen ohne reinen Leerraum, trimmt ihn und nutzt ihn für die Exportdatei', async () => {
        const accountId = 'werkstatt-konto-pflichtname'
        vi.stubGlobal('Worker', WorkshopWorkerDouble)
        const view = openWorkshop(accountId)
        await waitForEmptyWorkshop(view)

        expectEmptyWorkshop(view)
        const dialog = await openDatabaseCreateDialog(view)
        expect(dialog.get('label[for="workshop-database-name"]').text()).toContain('Name der Datenbank')
        await view.get('#workshop-database-name').setValue('   ')
        expect(findExactButton(dialog, 'Anlegen')!.element).toBeDisabled()
        await submitDatabaseName(view, '    ')
        expect(view.find('#workshop-database-name').exists()).toBe(true)
        expect(view.find('[role="dialog"]').exists()).toBe(true)
        expect(findExactButton(view.get('[role="dialog"]'), 'Anlegen')!.element).toBeDisabled()
        expect(workshopSnapshots.has(accountId)).toBe(false)

        const downloads = captureExportDownloads()
        await view.get('#workshop-database-name').setValue('  Kursarchiv  ')
        expect(findExactButton(view.get('[role="dialog"]'), 'Anlegen')!.element).not.toBeDisabled()
        await submitDatabaseName(view, '  Kursarchiv  ')

        await vi.waitFor(() => expect(view.get('aside').text()).toContain('Kursarchiv'))
        expect(workshopSnapshots.get(accountId)).toMatchObject({ revision: 1, name: 'Kursarchiv', festivalExampleChecked: true })
        expect(workshopSnapshots.get(accountId)?.bytes).not.toBeNull()
        expect(view.findAll('aside h2').map(heading => heading.text())).toEqual(['Datenbank', 'Tabellen', 'Gespeicherte Abfragen'])
        expect(view.find('#workshop-database-name').exists()).toBe(false)
        expect(view.find('[role="dialog"]').exists()).toBe(false)
        expect(findExactButton(view, 'Datenbank anlegen')).toBeUndefined()
        expect(findExactButton(view, 'Leere Datenbank starten')).toBeUndefined()

        await findExactButton(view, 'Exportieren')!.trigger('click')
        expect(downloads).toEqual(['Kursarchiv.sqlite3'])
    })

    it('behält den Datenbanknamen über Tabellen- und Inhaltsänderungen sowie ein Neuladen hinweg', async () => {
        const accountId = 'werkstatt-konto-namenspersistenz'
        vi.stubGlobal('Worker', WorkshopWorkerDouble)
        const view = openWorkshop(accountId)
        await waitForEmptyWorkshop(view)
        await createNamedDatabase(view, 'Laborarchiv')

        await createTableThroughForm(view, 'buecher', 'titel')
        expect(workshopSnapshots.get(accountId)).toMatchObject({ revision: 3, name: 'Laborarchiv' })

        await findExactButton(view, 'SQL')!.trigger('click')
        await view.get('#workshop-sql').setValue("INSERT INTO buecher (titel) VALUES ('Erster Band');")
        await findExactButton(view, 'SQL ausführen')!.trigger('click')
        await vi.waitFor(() => expect(workshopSnapshots.get(accountId)?.revision).toBe(4))
        expect(workshopSnapshots.get(accountId)?.name).toBe('Laborarchiv')

        const reopened = openWorkshop(accountId)
        await vi.waitFor(() => expect(listedTableNames(reopened)).toContain('buecher'))
        await openListedTable(reopened, 'buecher')

        expect(reopened.get('aside').text()).toContain('Laborarchiv')
        expect(reopened.findAll('aside h2').map(heading => heading.text())).toEqual(['Datenbank', 'Tabellen', 'Gespeicherte Abfragen'])
        expect(reopened.text()).toContain('Erster Band')
        expect(findExactButton(reopened, 'Datenbank anlegen')).toBeUndefined()
        expect(findExactButton(reopened, 'Leere Datenbank starten')).toBeUndefined()
        expect(workshopSnapshots.get(accountId)).toMatchObject({ revision: 4, name: 'Laborarchiv' })
    })

    it('speichert erst den Namen und lässt Felder danach hinzufügen und bearbeiten', async () => {
        const accountId = 'werkstatt-konto-tabellenentwurf'
        vi.stubGlobal('Worker', WorkshopWorkerDouble)
        const view = openWorkshop(accountId)
        await createNamedDatabase(view, 'Werkstatt')

        await submitTableName(view, '  katalog  ')
        await vi.waitFor(() => expect(listedTableNames(view)).toContain('katalog'))
        expect(view.get('#workshop-table-heading').text()).toBe('katalog')
        expect(view.findAll('fieldset')).toHaveLength(0)
        expect(findExactButton(view, 'Datensätze')!.element).toBeDisabled()
        const draft = workshopSnapshots.get(accountId)!
        expect(draft.draftTables).toEqual(['katalog'])
        expect(run({ action: 'inspect', bytes: draft.bytes }).workspace.objects).toEqual([])

        const reopened = openWorkshop(accountId)
        await vi.waitFor(() => expect(reopened.get('#workshop-table-heading').text()).toBe('katalog'))
        await findExactButton(reopened, 'Feld hinzufügen')!.trigger('click')
        await reopened.get('fieldset input[required]').setValue('titel')
        await reopened.getComponent(DatabaseWorkshopTableForm).get('form').trigger('submit')
        const fields = () => reopened.findAll('tbody th[scope="row"]').map(header => header.text())
        await vi.waitFor(() => expect(fields()).toEqual(['titel']))
        expect(workshopSnapshots.get(accountId)?.draftTables).toBeUndefined()
        expect(findExactButton(reopened, 'Datensätze')!.element).not.toBeDisabled()

        await findExactButton(reopened, 'Feld hinzufügen')!.trigger('click')
        await reopened.get('fieldset input[required]').setValue('notiz')
        await reopened.getComponent(DatabaseWorkshopTableForm).get('form').trigger('submit')
        await vi.waitFor(() => expect(fields()).toEqual(['titel', 'notiz']))

        await reopened.get('button[aria-label="Feld notiz bearbeiten"]').trigger('click')
        const edit = reopened.get('form.workshop-form')
        await edit.get('input[required]').setValue('beschreibung')
        await edit.trigger('submit')
        await vi.waitFor(() => expect(fields()).toEqual(['titel', 'beschreibung']))
        const saved = run({ action: 'inspect', bytes: workshopSnapshots.get(accountId)!.bytes, table: 'katalog' })
        expect(saved.workspace.table.fields.map(field => field.name)).toEqual(['titel', 'beschreibung'])
    })

    it('blockiert doppelte Namen für Entwürfe und lässt einen Entwurf ohne Felder verwerfen', async () => {
        const accountId = 'werkstatt-konto-tabellenname'
        vi.stubGlobal('Worker', WorkshopWorkerDouble)
        const view = openWorkshop(accountId)
        await createNamedDatabase(view, 'Werkstatt')
        await submitTableName(view, 'Kurse')
        await vi.waitFor(() => expect(listedTableNames(view)).toEqual(['Kurse']))

        await submitTableName(view, 'kurse')
        await vi.waitFor(() => expect(view.get('[role="dialog"] [role="alert"]').text()).toContain('bereits'))
        expect(listedTableNames(view)).toEqual(['Kurse'])
        await findExactButton(view.get('[role="dialog"]'), 'Abbrechen')!.trigger('click')
        await findExactButton(view, 'Entwurf verwerfen')!.trigger('click')
        await vi.waitFor(() => expect(listedTableNames(view)).toEqual([]))
        expect(workshopSnapshots.get(accountId)?.draftTables).toBeUndefined()
    })

    it('löscht nur die bestätigte Tabelle und behält die übrigen Daten nach dem Neuladen', async () => {
        const accountId = 'werkstatt-konto-tabelle-loeschen'
        const initial = run({ action: 'sql', sql: `
            CREATE TABLE "Test ""Eingaben""" (inhalt TEXT);
            INSERT INTO "Test ""Eingaben""" VALUES ('Geht beim Löschen verloren');
            CREATE TABLE bestand (inhalt TEXT);
            INSERT INTO bestand VALUES ('Bleibt erhalten');
        ` })
        const tableName = 'Test "Eingaben"'
        workshopSnapshots.set(accountId, { revision: 1, bytes: initial.bytes, name: 'Werkstatt', festivalExampleChecked: true })
        vi.stubGlobal('Worker', WorkshopWorkerDouble)
        const view = openWorkshop(accountId)
        await vi.waitFor(() => expect(listedTableNames(view)).toContain(tableName))
        await openListedTable(view, tableName)

        const deleteDialog = () => view.get('[aria-labelledby="workshop-delete-structure-title"]')
        await findExactButton(view, 'Tabelle löschen')!.trigger('click')
        expect(deleteDialog().text()).toContain(tableName)
        await findExactButton(deleteDialog(), 'Abbrechen')!.trigger('click')
        expect(listedTableNames(view)).toContain(tableName)
        expect(view.text()).toContain('Geht beim Löschen verloren')
        expect(workshopSnapshots.get(accountId)?.revision).toBe(1)

        await findExactButton(view, 'Tabelle löschen')!.trigger('click')
        await findExactButton(deleteDialog(), 'Tabelle endgültig löschen')!.trigger('click')
        await vi.waitFor(() => expect(listedTableNames(view)).toEqual(['bestand']))
        expect(view.text()).toContain('Bleibt erhalten')
        expect(workshopSnapshots.get(accountId)).toMatchObject({ revision: 2, name: 'Werkstatt' })

        const reopened = openWorkshop(accountId)
        await vi.waitFor(() => expect(listedTableNames(reopened)).toEqual(['bestand']))
        expect(reopened.text()).toContain('Bleibt erhalten')
    })

    it('entfernt in der Strukturansicht nur das bestätigte Feld und behält die übrigen Datensätze', async () => {
        const accountId = 'werkstatt-konto-feld-loeschen'
        const initial = run({ action: 'sql', sql: `
            CREATE TABLE notizen (titel TEXT, "interne ""Notiz""" TEXT);
            INSERT INTO notizen VALUES ('Bleibt erhalten', 'Wird gelöscht');
        ` })
        workshopSnapshots.set(accountId, { revision: 1, bytes: initial.bytes, name: 'Werkstatt', festivalExampleChecked: true })
        vi.stubGlobal('Worker', WorkshopWorkerDouble)
        const view = openWorkshop(accountId)
        await vi.waitFor(() => expect(listedTableNames(view)).toContain('notizen'))
        await findExactButton(view, 'Struktur')!.trigger('click')

        const fieldName = 'interne "Notiz"'
        const fields = () => view.findAll('tbody th[scope="row"]').map(header => header.text())
        const openDeletion = (name: string) => view.findAll('button')
            .find(button => button.attributes('aria-label') === `Feld ${name} löschen`)!.trigger('click')
        const dialog = () => view.get('[aria-labelledby="workshop-delete-structure-title"]')

        await openDeletion(fieldName)
        expect(dialog().text()).toContain(fieldName)
        await findExactButton(dialog(), 'Abbrechen')!.trigger('click')
        expect(fields()).toEqual(['titel', fieldName])
        expect(workshopSnapshots.get(accountId)?.revision).toBe(1)

        await openDeletion(fieldName)
        await findExactButton(dialog(), 'Feld endgültig löschen')!.trigger('click')
        await vi.waitFor(() => expect(fields()).toEqual(['titel']))
        expect(view.get('#workshop-table-heading').text()).toBe('notizen')
        expect(findExactButton(view, 'Struktur')!.attributes('aria-pressed')).toBe('true')

        await openDeletion('titel')
        expect(findExactButton(dialog(), 'Feld endgültig löschen')!.element).toBeDisabled()
        expect(dialog().text()).toContain('Das letzte Feld')
        const saved = workshopSnapshots.get(accountId)!
        expect(saved.revision).toBe(2)
        const table = run({ action: 'inspect', bytes: saved.bytes, table: 'notizen' }).workspace.table
        expect(table.fields.map(field => field.name)).toEqual(['titel'])
        expect(table.records.map(record => record.values)).toEqual([['Bleibt erhalten']])
    })

    it('sendet nur Faker-Optionen und fügt die angezeigte Vorschau erst nach Bestätigung ein', async () => {
        const accountId = 'werkstatt-konto-faker'
        const initial = run({ action: 'sql', sql: `
            CREATE TABLE kontakte (id INTEGER PRIMARY KEY, stadt VARCHAR(12), kommentar TEXT DEFAULT 'Lokal');
            INSERT INTO kontakte (stadt) VALUES ('Bestand');
        ` })
        workshopSnapshots.set(accountId, { revision: 1, bytes: initial.bytes, name: 'Werkstatt', festivalExampleChecked: true })
        vi.stubGlobal('Worker', WorkshopWorkerDouble)
        const post = vi.fn().mockResolvedValue({ data: { rows: [['Boston'], ['Portland']] } })
        vi.stubGlobal('axios', { post })
        const view = openWorkshop(accountId, true)
        await vi.waitFor(() => expect(findExactButton(view, 'Beispieldaten')).toBeDefined())
        await findExactButton(view, 'Beispieldaten')!.trigger('click')
        await vi.waitFor(() => expect(view.find('#workshop-sample-form').exists()).toBe(true))

        const form = view.get('#workshop-sample-form')
        await form.get('input[type="number"]').setValue(2)
        await form.get('select').setValue('de_AT')
        await form.trigger('submit')
        await vi.waitFor(() => expect(view.text()).toContain('Portland'))
        expect(post).toHaveBeenCalledOnce()
        expect(post.mock.calls[0][1]).toEqual({ count: 2, locale: 'de_AT', profiles: [{ kind: 'city', limit: 12 }] })
        expect(workshopSnapshots.get(accountId)?.revision).toBe(1)

        const commentColumn = form.findAll('.sample-column').find(column => column.text().includes('kommentar'))!
        await commentColumn.get('select').setValue('fixed')
        await commentColumn.get('input').setValue('Nur im Browser')
        expect(findExactButton(view, 'Einfügen')!.element).toBeDisabled()
        await form.trigger('submit')
        await vi.waitFor(() => expect(view.text()).toContain('Portland'))
        expect(post.mock.calls[1][1]).toEqual({ count: 2, locale: 'de_AT', profiles: [{ kind: 'city', limit: 12 }] })

        await findExactButton(view, '2 einfügen')!.trigger('click')
        await vi.waitFor(() => expect(view.find('#workshop-sample-form').exists()).toBe(false))
        const saved = run({ action: 'inspect', bytes: workshopSnapshots.get(accountId)!.bytes, table: 'kontakte' })
        expect(saved.workspace.table.records.map(record => record.values))
            .toEqual([[1n, 'Bestand', 'Lokal'], [2n, 'Boston', 'Nur im Browser'], [3n, 'Portland', 'Nur im Browser']])

        const readOnlyEntry = openWorkshop(accountId)
        await vi.waitFor(() => expect(readOnlyEntry.get('#workshop-table-heading').text()).toBe('kontakte'))
        expect(findExactButton(readOnlyEntry, 'Beispieldaten')).toBeUndefined()
    })

    it('zeigt die Seitennavigation über den Datensätzen und blättert in Gruppen von zehn', async () => {
        const accountId = 'werkstatt-konto-seitennavigation'
        const initial = run({ action: 'sql', sql: `
            CREATE TABLE nummern (id INTEGER PRIMARY KEY);
            WITH RECURSIVE n(i) AS (VALUES(1) UNION ALL SELECT i+1 FROM n WHERE i < 11)
            INSERT INTO nummern SELECT i FROM n;
        ` })
        workshopSnapshots.set(accountId, { revision: 1, bytes: initial.bytes, name: 'Werkstatt', festivalExampleChecked: true })
        vi.stubGlobal('Worker', WorkshopWorkerDouble)
        const view = openWorkshop(accountId)
        await vi.waitFor(() => expect(view.get('#workshop-table-heading').text()).toBe('nummern'))

        const pagination = view.get('[aria-label="Seiten der Tabelle"]')
        const previous = findExactButton(pagination, 'Zurück')!
        const next = findExactButton(pagination, 'Weiter')!
        const rows = () => view.findAll('.records-table tbody tr').map(row => row.get('td').text())
        expect(pagination.get('[role="status"]').text().replace(/\s+/g, ' ')).toBe('1–10 von 11')
        expect(previous.element).toBeDisabled()
        expect(rows()).toEqual(Array.from({ length: 10 }, (_, index) => String(index + 1)))

        await next.trigger('click')
        await vi.waitFor(() => expect(rows()).toEqual(['11']))
        expect(next.element).toBeDisabled()

        await findExactButton(view, 'Löschen')!.trigger('click')
        await findExactButton(view, 'Datensatz löschen')!.trigger('click')
        await vi.waitFor(() => expect(pagination.get('[role="status"]').text().replace(/\s+/g, ' ')).toBe('1–10 von 10'))
        expect(previous.element).toBeDisabled()
        expect(next.element).toBeDisabled()
    })

    it('begrenzt die Beispieldaten auf die freien Plätze und deaktiviert das Anlegen an der Grenze', async () => {
        const accountId = 'werkstatt-konto-restplaetze'
        const initial = run({ action: 'sql', sql: `
            CREATE TABLE nummern (id INTEGER PRIMARY KEY);
            WITH RECURSIVE n(i) AS (VALUES(1) UNION ALL SELECT i+1 FROM n WHERE i < 197)
            INSERT INTO nummern SELECT i FROM n;
        ` })
        workshopSnapshots.set(accountId, { revision: 1, bytes: initial.bytes, name: 'Werkstatt', festivalExampleChecked: true })
        vi.stubGlobal('Worker', WorkshopWorkerDouble)
        const view = openWorkshop(accountId, true)
        await vi.waitFor(() => expect(view.text()).toContain('197 von 200 Datensätzen'))
        await findExactButton(view, 'Beispieldaten')!.trigger('click')
        const form = await vi.waitFor(() => view.get('#workshop-sample-form'))
        const count = form.get<HTMLInputElement>('input[type="number"]')
        expect(count.attributes('max')).toBe('3')
        expect(count.element.value).toBe('3')
        await form.trigger('submit')
        await findExactButton(view, '3 einfügen')!.trigger('click')
        await vi.waitFor(() => expect(view.text()).toContain('200 von 200 Datensätzen'))
        expect(findExactButton(view, 'Neuer Datensatz')!.element).toBeDisabled()
        expect(findExactButton(view, 'Beispieldaten')!.element).toBeDisabled()
    })

    it('speichert, lädt, bearbeitet und löscht benannte SQL-Abfragen ohne sie automatisch auszuführen', async () => {
        const accountId = 'werkstatt-konto-gespeicherte-abfragen'
        const initial = run({ action: 'sql', sql: 'CREATE TABLE notizen (titel TEXT);' })
        workshopSnapshots.set(accountId, { revision: 1, bytes: initial.bytes, name: 'Werkstatt', festivalExampleChecked: true })
        vi.stubGlobal('Worker', WorkshopWorkerDouble)
        const view = openWorkshop(accountId)
        await vi.waitFor(() => expect(listedTableNames(view)).toContain('notizen'))
        await findExactButton(view, 'SQL')!.trigger('click')

        const sql = "INSERT INTO notizen VALUES ('Nur von Hand ausführen');"
        await view.get('#workshop-sql').setValue(sql)
        await findExactButton(view, 'Abfrage speichern')!.trigger('click')
        const form = view.get('#workshop-query-form')
        await form.get('input').setValue('Notiz anlegen')
        await form.trigger('submit')
        await vi.waitFor(() => expect(view.find('[aria-label="Abfrage Notiz anlegen laden"]').exists()).toBe(true))
        expect(workshopSnapshots.get(accountId)?.bytes).toEqual(initial.bytes)

        await findExactButton(view, 'Abfrage speichern')!.trigger('click')
        const duplicate = view.get('#workshop-query-form')
        await duplicate.get('input').setValue('notiz anlegen')
        await duplicate.trigger('submit')
        await vi.waitFor(() => expect(view.get('[aria-labelledby="workshop-query-dialog-title"]').text()).toContain('bereits'))
        expect(workshopSnapshots.get(accountId)?.savedQueries).toHaveLength(1)

        const reopened = openWorkshop(accountId)
        await vi.waitFor(() => expect(listedTableNames(reopened)).toContain('notizen'))
        const sidebar = reopened.get('section[aria-labelledby="workshop-queries-heading"]')
        expect(reopened.find('#workshop-sql').exists()).toBe(false)
        await findExactButton(sidebar, 'Notiz anlegen')!.trigger('click')
        await vi.waitFor(() => expect(reopened.get<HTMLTextAreaElement>('#workshop-sql').element.value).toBe(sql))
        expect(reopened.get<HTMLTextAreaElement>('#workshop-sql').element.value).toBe(sql)
        expect(workshopSnapshots.get(accountId)?.bytes).toEqual(initial.bytes)

        await reopened.get('button[aria-label="Abfrage Notiz anlegen bearbeiten"]').trigger('click')
        const edit = reopened.get('#workshop-query-form')
        await edit.get('input').setValue('Notizen anzeigen')
        await edit.get('textarea').setValue('SELECT * FROM notizen;')
        await edit.trigger('submit')
        await vi.waitFor(() => expect(workshopSnapshots.get(accountId)?.savedQueries)
            .toEqual([{ name: 'Notizen anzeigen', sql: 'SELECT * FROM notizen;' }]))

        await findExactButton(sidebar, 'Notizen anzeigen')!.trigger('click')
        expect(reopened.get('[aria-labelledby="workshop-query-dialog-title"]').text()).toContain('Editortext ersetzen?')
        await findExactButton(reopened, 'In Editor laden')!.trigger('click')
        expect(reopened.get<HTMLTextAreaElement>('#workshop-sql').element.value).toBe('SELECT * FROM notizen;')

        await reopened.get('button[aria-label="Abfrage Notizen anzeigen löschen"]').trigger('click')
        await findExactButton(reopened.get('[aria-labelledby="workshop-query-dialog-title"]'), 'Abfrage löschen')!.trigger('click')
        await vi.waitFor(() => expect(reopened.text()).toContain('Noch keine Abfragen gespeichert.'))
        expect(findExactButton(sidebar, 'Notizen anzeigen')).toBeUndefined()
        expect(workshopSnapshots.get(accountId)?.savedQueries).toBeUndefined()
        expect(workshopSnapshots.get(accountId)?.bytes).toEqual(initial.bytes)
    })

    it('löscht erst nach Bestätigung als Tombstone, bleibt nach Remount leer und erlaubt neue Anlage', async () => {
        const accountId = 'werkstatt-konto-loeschen'
        vi.stubGlobal('Worker', WorkshopWorkerDouble)
        const view = openWorkshop(accountId)
        await waitForEmptyWorkshop(view)
        await createNamedDatabase(view, 'Erstes Archiv')
        await createTableThroughForm(view, 'notizen')

        await findExactButton(view, 'Datenbank löschen')!.trigger('click')
        await vi.waitFor(() => expect(findExactButton(view, 'Endgültig löschen')).toBeDefined())
        const cancelButton = findConfirmationButton(view, 'Abbrechen')
        expect(cancelButton).toBeDefined()
        await cancelButton!.trigger('click')

        await vi.waitFor(() => expect(findExactButton(view, 'Endgültig löschen')).toBeUndefined())
        expect(workshopSnapshots.get(accountId)).toMatchObject({ revision: 3, name: 'Erstes Archiv' })
        expect(workshopSnapshots.get(accountId)?.bytes).not.toBeNull()
        expect(view.get('aside').text()).toContain('Erstes Archiv')
        expect(listedTableNames(view)).toContain('notizen')

        await findExactButton(view, 'Datenbank löschen')!.trigger('click')
        await vi.waitFor(() => expect(findExactButton(view, 'Endgültig löschen')).toBeDefined())
        await findExactButton(view, 'Endgültig löschen')!.trigger('click')

        await waitForEmptyWorkshop(view)
        expectEmptyWorkshop(view)
        expect(workshopSnapshots.get(accountId)).toEqual({ revision: 4, bytes: null, name: null, festivalExampleChecked: true })

        const reopened = openWorkshop(accountId)
        await waitForEmptyWorkshop(reopened)
        expectEmptyWorkshop(reopened)
        expect(reopened.get('aside').text()).not.toContain('Erstes Archiv')
        expect(workshopSnapshots.get(accountId)).toEqual({ revision: 4, bytes: null, name: null, festivalExampleChecked: true })

        await createNamedDatabase(reopened, 'Zweites Archiv')
        expect(reopened.get('aside').text()).toContain('Zweites Archiv')
        expect(reopened.get('aside').text()).not.toContain('Erstes Archiv')
        expect(listedTableNames(reopened)).toEqual([])
        expect(workshopSnapshots.get(accountId)).toMatchObject({ revision: 5, name: 'Zweites Archiv', festivalExampleChecked: true })
        expect(workshopSnapshots.get(accountId)?.bytes).not.toBeNull()
    })

    it('lädt bei konfligierendem Löschen den neueren Stand samt Name statt ihn zu löschen', async () => {
        const accountId = 'werkstatt-konto-loeschkonflikt'
        vi.stubGlobal('Worker', WorkshopWorkerDouble)
        const view = openWorkshop(accountId)
        await waitForEmptyWorkshop(view)
        await createNamedDatabase(view, 'Lokaler Stand')

        const localBytes = workshopSnapshots.get(accountId)!.bytes!
        const newer = run({ action: 'sql', bytes: localBytes,
            sql: "CREATE TABLE fremd_notizen (inhalt TEXT); INSERT INTO fremd_notizen VALUES ('Vom anderen Tab');" })
        const newerSnapshot = { revision: 2, bytes: newer.bytes, name: 'Stand aus anderem Tab', festivalExampleChecked: true }

        await findExactButton(view, 'Datenbank löschen')!.trigger('click')
        await vi.waitFor(() => expect(findExactButton(view, 'Endgültig löschen')).toBeDefined())
        workshopSnapshots.set(accountId, newerSnapshot)
        await findExactButton(view, 'Endgültig löschen')!.trigger('click')

        await vi.waitFor(() => expect(listedTableNames(view)).toContain('fremd_notizen'))
        await vi.waitFor(() => expect(view.get('aside').text()).toContain('Stand aus anderem Tab'))
        expect(view.get('aside').text()).not.toContain('Lokaler Stand')
        expect(view.get('#workshop-table-heading').text()).toBe('fremd_notizen')
        expect(view.text()).toContain('Vom anderen Tab')
        expect(view.find('#workshop-database-name').exists()).toBe(false)
        expect(workshopSnapshots.get(accountId)).toEqual(newerSnapshot)
    })

    it('ersetzt eine belegte Datenbank durch Import erst nach Bestätigung und übernimmt den Dateinamen ohne Endung', async () => {
        const accountId = 'werkstatt-konto-import-belegt'
        const replacementDb = run({ action: 'sql',
            sql: "CREATE TABLE importiert (titel TEXT); INSERT INTO importiert VALUES ('Aus Datei');" })
        vi.stubGlobal('Worker', WorkshopWorkerDouble)
        const view = openWorkshop(accountId)
        await waitForEmptyWorkshop(view)
        await createNamedDatabase(view, 'Erstbestand')

        await selectImportFile(view, new File([replacementDb.bytes], 'ersatzarchiv.sqlite3'))
        await vi.waitFor(() => expect(findConfirmationButton(view, 'Datenbank ersetzen')).toBeDefined())
        expect(workshopSnapshots.get(accountId)).toMatchObject({ revision: 1, name: 'Erstbestand' })
        expect(view.get('aside').text()).toContain('Erstbestand')
        expect(listedTableNames(view)).not.toContain('importiert')

        await findConfirmationButton(view, 'Abbrechen')!.trigger('click')
        await vi.waitFor(() => expect(findConfirmationButton(view, 'Datenbank ersetzen')).toBeUndefined())
        expect(workshopSnapshots.get(accountId)).toMatchObject({ revision: 1, name: 'Erstbestand' })
        expect(view.get('aside').text()).toContain('Erstbestand')

        await selectImportFile(view, new File([replacementDb.bytes], 'ersatzarchiv.sqlite3'))
        await vi.waitFor(() => expect(findConfirmationButton(view, 'Datenbank ersetzen')).toBeDefined())
        await findConfirmationButton(view, 'Datenbank ersetzen')!.trigger('click')

        await vi.waitFor(() => {
            expect(listedTableNames(view)).toContain('importiert')
            expect(view.get('aside').text()).toContain('ersatzarchiv')
        })
        expect(view.get('aside').text()).not.toContain('Erstbestand')
        expect(view.text()).toContain('Aus Datei')
        expect(workshopSnapshots.get(accountId)).toMatchObject({
            revision: 2, name: 'ersatzarchiv', festivalExampleChecked: true,
        })
        expect(workshopSnapshots.get(accountId)?.bytes).toEqual(replacementDb.bytes)
        expect(findExactButton(view, 'Datenbank anlegen')).toBeUndefined()
    })

    it('öffnet die Anlage nur im persistenten Dialog, bricht ohne Anlage ab und öffnet danach wieder leer', async () => {
        const accountId = 'werkstatt-konto-anlage-dialog'
        vi.stubGlobal('Worker', WorkshopWorkerDouble)
        const view = openWorkshop(accountId)
        await waitForEmptyWorkshop(view)
        expectEmptyWorkshop(view)

        const createDialog = getCreateDialogComponent(view)
        expect(createDialog.props('modelValue')).toBe(false)
        expect(createDialog.props('persistent')).toBe(true)
        expect(workshopSnapshots.has(accountId)).toBe(false)

        const firstDialog = await openDatabaseCreateDialog(view)
        expect(createDialog.props('modelValue')).toBe(true)
        expect(firstDialog.attributes('aria-labelledby')).toBe('workshop-create-database-title')
        expect(firstDialog.get('#workshop-create-database-title').text()).toBe('Datenbank anlegen')
        expect(view.getComponent(WorkshopTextFieldStub).props('label')).toBe('Name der Datenbank')
        expect(firstDialog.get('label[for="workshop-database-name"]').text()).toContain('Name der Datenbank')
        expect(firstDialog.get('input#workshop-database-name').exists()).toBe(true)
        expect(firstDialog.find('form').exists()).toBe(true)

        const cancelButton = findExactButton(firstDialog, 'Abbrechen')
        const submitButton = findExactButton(firstDialog, 'Anlegen')
        expect(cancelButton).toBeDefined()
        expect(submitButton).toBeDefined()
        expect(submitButton!.element).toBeDisabled()

        await view.get('#workshop-database-name').setValue('   ')
        expect(findExactButton(view.get('[role="dialog"]'), 'Anlegen')!.element).toBeDisabled()

        await view.get('#workshop-database-name').setValue('  Nicht angelegt  ')
        expect(findExactButton(view.get('[role="dialog"]'), 'Anlegen')!.element).not.toBeDisabled()

        await cancelButton!.trigger('click')
        await vi.waitFor(() => expect(view.find('[role="dialog"]').exists()).toBe(false))
        expect(createDialog.props('modelValue')).toBe(false)
        expect(view.find('#workshop-database-name').exists()).toBe(false)
        expectEmptyWorkshop(view)
        expect(workshopSnapshots.has(accountId)).toBe(false)

        const reopenedDialog = await openDatabaseCreateDialog(view)
        expect((view.get('#workshop-database-name').element as HTMLInputElement).value).toBe('')
        expect(findExactButton(reopenedDialog, 'Anlegen')!.element).toBeDisabled()

        await submitDatabaseName(view, '  Dialogarchiv  ')
        await vi.waitFor(() => {
            expect(view.find('[role="dialog"]').exists()).toBe(false)
            expect(view.get('aside').text()).toContain('Dialogarchiv')
        })
        expect(createDialog.props('modelValue')).toBe(false)
        expect(view.find('#workshop-database-name').exists()).toBe(false)
        expect(findExactButton(view, 'Datenbank anlegen')).toBeUndefined()
        expect(findExactButton(view, 'Datenbank löschen')).toBeDefined()
        expect(workshopSnapshots.get(accountId)).toMatchObject({ revision: 1, name: 'Dialogarchiv', festivalExampleChecked: true })
    })

    it('zeigt einen Anlagefehler im geöffneten Dialog und lässt die Anlage danach erneut ausführen', async () => {
        const accountId = 'werkstatt-konto-anlage-fehler'
        let failedOnce = false
        vi.stubGlobal('Worker', class extends WorkshopWorkerDouble {
            postMessage(message: Record<string, unknown>) {
                const request = 'workshopModule' in message ? message.request as Record<string, unknown> : message
                if (request.action === 'reset' && !failedOnce) {
                    failedOnce = true
                    queueMicrotask(() => this.onmessage?.({ data: { error: 'Anlage vorübergehend fehlgeschlagen' } }))
                    return
                }
                super.postMessage(message)
            }
        })

        const view = openWorkshop(accountId)
        await waitForEmptyWorkshop(view)
        await openDatabaseCreateDialog(view)
        await submitDatabaseName(view, 'Fehlerarchiv')

        await vi.waitFor(() => expect(view.get('[role="dialog"]').text()).toContain('Anlage vorübergehend fehlgeschlagen'))
        expect(view.get('[role="dialog"]').find('[role="alert"]').exists()).toBe(true)
        expect(view.find('#workshop-database-name').exists()).toBe(true)
        expect(workshopSnapshots.has(accountId)).toBe(false)

        await submitDatabaseName(view, 'Fehlerarchiv')
        await vi.waitFor(() => expect(view.get('aside').text()).toContain('Fehlerarchiv'))
        expect(view.find('[role="dialog"]').exists()).toBe(false)
        expect(findExactButton(view, 'Datenbank anlegen')).toBeUndefined()
        expect(workshopSnapshots.get(accountId)).toMatchObject({ revision: 1, name: 'Fehlerarchiv' })
    })
})
