import { book, completedFields, fields, tableName } from './bookTableSchema'

const storageKey = 'schooltool:book-queries:buch:v1'

const labels = {
    titel: 'Titel',
    untertitel: 'Untertitel',
    hauptautor: 'Hauptautor',
    isbn: 'ISBN',
    verlag: 'Verlag',
    erscheinungsjahr: 'Erscheinungsjahr',
    auflage: 'Auflage',
    sprache: 'Sprache',
    seitenzahl: 'Seitenzahl',
    genre: 'Genre',
    harter_einband: 'Harter Einband',
    regalstandort: 'Regalstandort',
    anschaffungsdatum: 'Anschaffungsdatum',
    anschaffungspreis: 'Anschaffungspreis',
}
const inputOptions = {
    'INT UNSIGNED': { type: 'number', min: 0, max: 4294967295, step: 1 },
    'SMALLINT UNSIGNED': { type: 'number', min: 0, max: 65535, step: 1 },
    'DECIMAL(7,2)': { type: 'number', min: -99999.99, max: 99999.99, step: 0.01 },
    DATE: { type: 'date', min: '1000-01-01', max: '9999-12-31' },
}

export const bookColumns = completedFields.map(field => ({
    name: field.name,
    label: labels[field.name] ?? 'ID',
}))

export const bookEditors = fields.map(field => {
    const textLength = /^(?:VAR)?CHAR\((\d+)\)$/.exec(field.mysqlType)
    return {
        name: field.name,
        label: labels[field.name],
        required: field.name === 'titel',
        type: 'text',
        ...inputOptions[field.mysqlType],
        maxlength: textLength ? Number(textLength[1]) : undefined,
        pattern: field.name === 'isbn' ? '[0-9]{13}' : undefined,
        inputmode: field.name === 'isbn' ? 'numeric' : undefined,
    }
})

const sqlColumns = completedFields.map(field => {
    const type = field.storageType ?? field.mysqlType
    const attributes = field.name === 'id' ? ` NOT NULL ${field.typeAttribute} PRIMARY KEY` : ''
    return `    ${field.name} ${type}${attributes}`
})
export const createBookTableSql = `CREATE TABLE ${tableName} (\n${sqlColumns.join(',\n')}\n);`

const topics = ['Stadtgärten', 'Sternbilder', 'Bergwelten', 'Küsten', 'Alte Karten', 'Mathematik', 'Holzbau', 'Musik', 'Vögel', 'Zeichnen']
const series = ['Einführung', 'Atlas', 'Handbuch', 'Werkstatt', 'Entdeckungen', 'Kleine Geschichte', 'Grundlagen', 'Notizbuch', 'Abenteuer', 'Nachschlagewerk']
const authors = ['Lena Berger', 'David Steiner', 'Mara Huber', 'Emil König', 'Sofia Leitner', 'Noah Winkler', 'Anna Sommer', 'Paul Fuchs']
const publishers = ['Verlag Federkiel', 'Nordlicht Bücher', 'Bergblick Verlag', 'Stadtgarten Presse']
const genres = ['Sachbuch', 'Ratgeber', 'Kunst', 'Geschichte', 'Natur']

function sampleIsbn(id) {
    const prefix = `978${900000000 + id}`
    const sum = Array.from(prefix).reduce((total, digit, index) => total + Number(digit) * (index % 2 === 0 ? 1 : 3), 0)
    return prefix + ((10 - sum % 10) % 10)
}

function sampleBook(id) {
    const topic = topics[(id - 1) % topics.length]
    return {
        id,
        titel: `${series[Math.floor((id - 1) / topics.length)]} · ${topic}`,
        untertitel: `Beispiele und Hintergründe zu ${topic}`,
        hauptautor: authors[(id - 1) % authors.length],
        isbn: sampleIsbn(id),
        verlag: publishers[(id - 1) % publishers.length],
        erscheinungsjahr: 1985 + (id * 7) % 40,
        auflage: 1 + id % 4,
        sprache: id % 7 === 0 ? 'Englisch' : 'Deutsch',
        seitenzahl: 80 + (id * 13) % 480,
        genre: genres[(id - 1) % genres.length],
        harter_einband: id % 3 === 0 ? 1 : 0,
        regalstandort: `Regal ${['A', 'B', 'C', 'D'][id % 4]}${1 + id % 6}`,
        anschaffungsdatum: `2025-${String(1 + id % 12).padStart(2, '0')}-${String(1 + id % 28).padStart(2, '0')}`,
        anschaffungspreis: Number((7.95 + (id * 143 % 3000) / 100).toFixed(2)),
    }
}

function createSampleBooks() {
    const books = Array.from({ length: 100 }, (_, index) => sampleBook(index + 1))
    books[41] = {
        id: 42,
        titel: book.title,
        untertitel: book.subtitle,
        hauptautor: 'Hans Rosling',
        isbn: book.isbn,
        verlag: book.publisher,
        erscheinungsjahr: Number(book.year),
        auflage: Number(book.edition),
        sprache: book.language,
        seitenzahl: Number(book.pages),
        genre: 'Sachbuch',
        harter_einband: 0,
        regalstandort: 'Sachbücher · Regal B3',
        anschaffungsdatum: '2024-09-16',
        anschaffungspreis: 16.5,
    }
    return books
}

export function readBookTable(storage = window.localStorage) {
    const saved = storage.getItem(storageKey)
    if (saved === null) return createSampleBooks()

    const books = JSON.parse(saved)
    if (!Array.isArray(books) || books.some(row => !Number.isInteger(row?.id) || typeof row.titel !== 'string')) {
        throw new Error('Die gespeicherte Tabelle ist beschädigt.')
    }
    return books
}

export function newBookDraft() {
    return {
        id: null,
        ...Object.fromEntries(fields.map(field => [field.name, field.name === 'harter_einband' ? 0 : ''])),
    }
}

function withBookTableLock(storage, commit) {
    return !storage && window.navigator.locks ? window.navigator.locks.request(storageKey, commit) : commit()
}

export function saveBook(draft, storage) {
    return withBookTableLock(storage, () => {
        const books = readBookTable(storage)
        const id = draft.id ?? books.reduce((maximum, row) => Math.max(maximum, row.id), 0) + 1
        if (id > 4294967295) throw new Error('Die maximale ID ist erreicht.')
        if (draft.id !== null && !books.some(row => row.id === id)) {
            throw new Error('Dieser Eintrag ist in der gespeicherten Tabelle nicht mehr vorhanden.')
        }

        const row = { id }
        for (const { name } of fields) {
            const value = typeof draft[name] === 'string' ? draft[name].trim() : draft[name]
            row[name] = value === '' ? null : value
        }
        if (!row.titel) throw new Error('Gib einen Titel ein.')

        const updated = draft.id === null ? [...books, row] : books.map(book => book.id === id ? row : book)
        const tableStorage = storage ?? window.localStorage
        tableStorage.setItem(storageKey, JSON.stringify(updated))
        return { books: updated, id }
    })
}

export function deleteBook(book, storage) {
    return withBookTableLock(storage, () => {
        const books = readBookTable(storage)
        const index = books.findIndex(row => row.id === book.id)
        const stored = books[index]
        if (!stored) {
            return { books, error: 'Dieser Eintrag ist in der gespeicherten Tabelle nicht mehr vorhanden.' }
        }
        if (fields.some(({ name }) => stored[name] !== book[name])) {
            return { books, error: 'Dieser Eintrag wurde geändert. Prüfe ihn vor dem Löschen erneut.' }
        }

        books.splice(index, 1)
        const tableStorage = storage ?? window.localStorage
        tableStorage.setItem(storageKey, JSON.stringify(books))
        return { books }
    })
}
