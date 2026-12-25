export const locations = [
    { id: 1, raum: 'Medienraum' },
    { id: 2, raum: 'Studio' },
]

export const devices = [
    { id: 101, inventarnummer: 'AV-0241', name: 'Kompaktkamera', kategorie: 'Bild', gewicht_g: 390, seit: '2025-09-10',
        verfuegbar: 1, leihgebuehr: '8.00', standort_id: 1 },
    { id: 102, inventarnummer: 'AV-0242', name: 'Handmikrofon', kategorie: 'Ton', gewicht_g: 280, seit: '2025-09-14',
        verfuegbar: 1, leihgebuehr: '4.50', standort_id: 1 },
    { id: 103, inventarnummer: 'AV-0260', name: 'Handmikrofon', kategorie: 'Ton', gewicht_g: 620, seit: '2025-10-02',
        verfuegbar: 0, leihgebuehr: '5.00', standort_id: 2 },
    { id: 104, inventarnummer: 'AV-0273', name: 'Audio-Recorder', kategorie: 'Ton', gewicht_g: 190, seit: '2025-10-13',
        verfuegbar: 1, leihgebuehr: '6.50', standort_id: 2 },
    { id: 105, inventarnummer: 'AV-0281', name: 'LED-Panel', kategorie: 'Licht', gewicht_g: 730, seit: '2025-11-03',
        verfuegbar: 0, leihgebuehr: '12.00', standort_id: 2 },
]

export const deviceColumns = [
    { key: 'id', label: 'Interne Geräte-ID', type: 'INT UNSIGNED', rule: 'PRIMARY KEY AUTO_INCREMENT' },
    { key: 'inventarnummer', label: 'Inventarnummer', type: 'VARCHAR(20)' },
    { key: 'name', label: 'Gerätename', type: 'VARCHAR(80)' },
    { key: 'kategorie', label: 'Kategorie', type: 'VARCHAR(30)' },
    { key: 'gewicht_g', label: 'Gewicht in Gramm', type: 'SMALLINT UNSIGNED' },
    { key: 'seit', label: 'Im Bestand seit', type: 'DATE' },
    { key: 'verfuegbar', label: 'Verfügbar', type: 'BOOLEAN' },
    { key: 'leihgebuehr', label: 'Gebühr in Euro', type: 'DECIMAL(7,2)' },
]

export const datatypeExamples = [
    { name: 'exemplarnummer', label: 'Exemplarnummer', type: 'VARCHAR(20)', value: "'B-0001'",
        hint: 'Die Exemplarnummer ist Text mit bis zu 20 Zeichen. So sind auch führende Nullen im Buchcode erhalten.',
        storage: '7 Bytes für B-0001: sechs Bytes für die sechs Zeichen und ein Byte für die Längenangabe.' },
    { name: 'seitenanzahl', label: 'Seitenzahl', type: 'SMALLINT UNSIGNED', value: '224',
        hint: 'Die Seitenzahl wird in ganzen Zahlen ohne Vorzeichen gespeichert. UNSIGNED erlaubt 0 bis 65.535.',
        storage: '2 Bytes je Wert.' },
    { name: 'ersatzpreis_euro', label: 'Ersatzpreis in Euro', type: 'DECIMAL(7,2)', value: '18.90',
        hint: 'Bei DECIMAL(7,2) sind sieben Ziffern insgesamt vorgesehen, davon zwei für die Cent des Ersatzpreises.',
        storage: '4 Bytes für DECIMAL(7,2).' },
    { name: 'verfuegbar', label: 'Verfügbar', type: 'BOOLEAN', value: 'TRUE',
        hint: 'TRUE bedeutet, dass das Buch in der Bibliothek verfügbar ist. FALSE bedeutet, dass es ausgeliehen ist.',
        storage: '1 Byte je Wert.' },
    { name: 'zugangsdatum', label: 'Zugangsdatum', type: 'DATE', value: "'2025-09-10'",
        hint: 'DATE speichert den Kalendertag, an dem das Buch in den Bestand kam. Im SQL-Beispiel steht das Jahr zuerst.',
        storage: '3 Bytes je Wert.' },
    { name: 'dateigroesse_bytes', label: 'Dateigröße des E-Books', type: 'BIGINT', value: '5120000000',
        hint: 'Das digitale Buch ist 5.120.000.000 Bytes groß. Diese Zahl passt in BIGINT und überschreitet den Wertebereich von INT.',
        storage: '8 Bytes für die Zahl. Sie gibt die Größe der Datei an.' },
]

export const designIntroduction = {
    slug: 'einfuehrung',
    view: 'design-introduction',
    title: 'Wie entwirft man eine Tabelle?',
    tab: 'Vorgehen',
    summary: 'Beim Tabellenentwurf planst du, welche Daten du brauchst und wie du sie in Tabellen ordnest.',
    instructions: [
        'Verstehe die Situation. Was tun die späteren Nutzerinnen und Nutzer? In einer Schulbibliothek sucht das Team Bücher und verwaltet einzelne Exemplare.',
        'Kläre mit dem Auftraggeber, was er erfassen und später abfragen will. Das Bibliotheksteam möchte etwa nach einem Titel suchen und sehen, welche Exemplare verfügbar sind.',
        'Leite daraus die relevanten Objekte und Eigenschaften ab. Ein Exemplar ist ein Datensatz (eine Zeile). Titel und Verfügbarkeit sind Eigenschaften und bekommen je eine Spalte. Das Feld ist die einzelne Zelle.',
        'Wähle einen Primärschlüssel. Jedes Exemplar erhält eine eigene Exemplarnummer. So bleiben auch zwei Exemplare desselben Titels eindeutig unterscheidbar.',
    ],
    autoIncrement: 'Für eine neue Tabelle kannst du als Primärschlüssel ein eigenes Ganzzahlfeld „ID“ anlegen. Mit Auto-Increment zählt die Datenbank die ID bei jedem neuen Datensatz automatisch hoch. So musst du unter den vorhandenen Eigenschaften kein eindeutiges Feld suchen.',
    fieldExamples: [
        ['Bibliografische Angabe', 'Titel, Autor und Erscheinungsjahr'],
        ['Standort', 'Regal und Fach'],
    ],
}

export const bookColumns = [
    { key: 'id', label: 'Interne ID', type: 'INT UNSIGNED', rule: 'PRIMARY KEY AUTO_INCREMENT' },
    { key: 'exemplarnummer', label: 'Exemplarnummer', type: 'VARCHAR(20)' },
    { key: 'titel', label: 'Buchtitel', type: 'VARCHAR(80)' },
    { key: 'genre', label: 'Genre', type: 'VARCHAR(40)' },
    { key: 'seitenanzahl', label: 'Seitenzahl', type: 'SMALLINT UNSIGNED' },
    { key: 'zugangsdatum', label: 'Zugangsdatum', type: 'DATE' },
    { key: 'verfuegbar', label: 'Verfügbar', type: 'BOOLEAN' },
    { key: 'ersatzpreis_euro', label: 'Ersatzpreis in Euro', type: 'DECIMAL(7,2)' },
]

export const books = [
    { id: 1, exemplarnummer: 'B-0001', titel: 'Spuren im Wald', genre: 'Krimi', seitenanzahl: 160, zugangsdatum: '2025-09-10',
        verfuegbar: 1, ersatzpreis_euro: '18.90' },
    { id: 2, exemplarnummer: 'B-0002', titel: 'Das Rätsel am See', genre: 'Krimi', seitenanzahl: 192, zugangsdatum: '2025-09-14',
        verfuegbar: 0, ersatzpreis_euro: '18.90' },
    { id: 3, exemplarnummer: 'B-0003', titel: 'Der geheime Garten', genre: 'Abenteuer', seitenanzahl: 224, zugangsdatum: '2025-10-02',
        verfuegbar: 1, ersatzpreis_euro: '22.50' },
    { id: 4, exemplarnummer: 'B-0004', titel: 'Die Insel der Entdecker', genre: 'Abenteuer', seitenanzahl: 312, zugangsdatum: '2025-11-12',
        verfuegbar: 1, ersatzpreis_euro: '24.80' },
    { id: 5, exemplarnummer: 'B-0005', titel: 'Sterne über der Stadt', genre: 'Roman', seitenanzahl: 288, zugangsdatum: '2026-01-15',
        verfuegbar: 0, ersatzpreis_euro: '19.95' },
]

export const bookGenres = [
    { id: 1, name: 'Abenteuer', beschreibung: 'Geschichten über Reisen und Entdeckungen.' },
    { id: 2, name: 'Krimi', beschreibung: 'Spannende Fälle, geheimnisvolle Spuren und ihre Auflösung.' },
    { id: 3, name: 'Roman', beschreibung: 'Längere Erzählungen mit ausführlich entwickelten Figuren.' },
]
export const abenteuerGenre = bookGenres[0]

const genreIdByName = Object.fromEntries(bookGenres.map(genre => [genre.name, genre.id]))

export const booksWithGenreIds = books.map(({ genre, ...book }) => ({
    ...book,
    genre_id: genreIdByName[genre],
}))

const genreIdColumn = { key: 'genre_id' }
const genreNameColumn = { key: 'name' }
const genreDescriptionColumn = { key: 'beschreibung', heading: 'Beschreibung' }
const bookTitleColumn = { key: 'titel' }
const genreLookupColumns = [{ key: 'id' }, genreNameColumn]
const bookLookupColumns = [{ key: 'id' }, bookTitleColumn, genreIdColumn]
const exampleBook = booksWithGenreIds.find(book => book.id === 3)
const genreLookup = {
    view: 'shop-relation',
    genreColumns: genreLookupColumns,
    genres: bookGenres,
    genreHighlight: { row: abenteuerGenre.id, column: 'id' },
    bookColumns: bookLookupColumns,
    books: [exampleBook],
    bookHighlight: { row: exampleBook.id, column: genreIdColumn.key },
}
const booksWithGenreNames = booksWithGenreIds.map(book => ({
    id: book.id,
    titel: book.titel,
    genre: bookGenres.find(genre => genre.id === book.genre_id).name,
}))
const directionExampleBook = booksWithGenreIds.find(book => book.titel === 'Die Insel der Entdecker')
const directionMatchingBooks = booksWithGenreIds.filter(book => book.genre_id === abenteuerGenre.id)
const bookJoin = {
    view: 'shop-join',
    columns: [{ key: 'titel' }, { key: 'genre' }],
    rows: booksWithGenreNames,
}
const comparisonRows = booksWithGenreIds
    .filter(book => [3, 4, 5].includes(book.id))
    .map(book => {
        const genre = bookGenres.find(item => item.id === book.genre_id)
        return { id: book.id, titel: book.titel, genre: genre.name, beschreibung: genre.beschreibung }
    })

export const chapters = [
    { slug: 'grundlagen', title: 'Grundlagen von Datenbanken', steps: [
        { slug: 'datenbank', view: 'database', title: 'Was ist eine Datenbank?', tab: 'Datenbank',
            summary: 'Eine Datenbank speichert zusammengehörige Daten. Eine Bibliothek kann darin Bestandstitel finden und Angaben wie Genre oder Verfügbarkeit verwalten.',
            v4Introduction: {
                definition: 'Eine Datenbank verwaltet zusammengehörige Daten. Das heißt: Man kann Daten hinzufügen, suchen, ändern und löschen.',
                example: 'Eine Bibliothek nutzt zum Beispiel zwei Tabellen:',
                items: [
                    'Die Bestandstitel mit Titel, Seitenzahl und Verfügbarkeit stehen in einer Tabelle.',
                    'Die Genres mit Namen und Beschreibung stehen in einer anderen Tabelle.',
                ],
            } },
        { slug: 'tabellenaufbau', view: 'structure', title: 'Tabelle, Datensatz, Spalte und Feld', tab: 'Aufbau einer Tabelle',
            summary: 'Wähle einen Begriff. Die Markierung zeigt dir, welcher Teil der Tabelle gemeint ist.' },
        { slug: 'primaerschluessel', view: 'key', title: 'Was ist ein Primärschlüssel?', tab: 'Primärschlüssel',
            summary: 'Ein Primärschlüssel identifiziert einen Datensatz eindeutig. Er besteht aus einem oder mehreren Datenfeldern. Jedes Schlüsselfeld muss ausgefüllt sein. Der einzelne Wert oder die Kombination kommt in der Tabelle genau einmal vor.' },
        { slug: 'beziehungen', view: 'relations', title: 'Wie hängen Tabellen zusammen?', tab: 'Beziehungen',
            summary: 'Im relationalen Modell verbinden Werte passende Zeilen. Der Fremdschlüssel verweist auf den Schlüssel einer anderen Tabelle.',
            v4Introduction: {
                definition: 'Das relationale Datenbankmodell (RDBM) beschreibt, wie Daten in Tabellen mit Zeilen und Spalten organisiert und miteinander verknüpft werden.',
                example: 'Eine Beziehung zeigt, welche Einträge aus verschiedenen Tabellen zusammengehören. In der Bibliothek verweist die genre_id eines Buches auf den passenden Eintrag in der Genretabelle.',
            } },
    ] },
    { slug: 'tabellenentwurf', title: 'Tabellenentwurf', nextLabel: 'Zum Tabellenentwurf', steps: [
        { slug: 'felder', view: 'mapping', title: 'Vom Buchetikett zur Tabelle', tab: 'Felder festlegen',
            summary: 'Die Exemplarnummer kommt vom Buchetikett. Beim Einfügen eines Buchexemplars in die Tabelle buecher vergibt die Datenbank die id automatisch.' },
        { slug: 'text-und-zahlen', view: 'types', title: 'Text und ganze Zahlen', tab: 'Text und Zahlen',
            summary: 'Der Datentyp bestimmt, welche Werte in eine Spalte passen.',
            examples: [
                { column: 'titel', detail: 'Text mit bis zu 80 Zeichen.', pairs: [['Buchtitel', "'Spuren im Wald'"]] },
                { column: 'seitenanzahl', detail: 'Ganze Zahl. UNSIGNED erlaubt 0 bis 65.535.',
                    pairs: [['160 Seiten', '160'], ['224 Seiten', '224']] },
                { column: 'genre', detail: 'Text mit bis zu 40 Zeichen.', pairs: [['Krimi', "'Krimi'"], ['Abenteuer', "'Abenteuer'"]] },
            ],
        },
        { slug: 'datum-und-ja-nein', view: 'types', title: 'Datum und Ja/Nein', tab: 'Datum und Ja/Nein',
            summary: 'Zugangstag und Verfügbarkeit eines Buches speichern unterschiedliche Arten von Information.',
            examples: [
                { column: 'zugangsdatum', detail: 'Kalendertag ohne Uhrzeit. SQL schreibt Jahr, Monat, Tag.',
                    pairs: [['14.09.2025', "'2025-09-14'"]] },
                { column: 'verfuegbar', detail: 'Ein Wahrheitswert für Ja oder Nein.',
                    pairs: [['Ja', '1'], ['Nein', '0']] },
            ],
        },
        { slug: 'dezimalzahlen', view: 'decimal', title: 'Einen Ersatzpreis centgenau speichern', tab: 'Dezimalzahlen',
            summary: 'DECIMAL speichert Beträge wie den Ersatzpreis eines Buches exakt. Die erste Zahl gibt an, wie viele Ziffern '
                + 'insgesamt erlaubt sind. Die zweite Zahl gibt an, wie viele davon nach dem Komma stehen. '
                + 'Bei DECIMAL(7,2) sind das bis zu fünf Ziffern vor und genau zwei nach dem Komma.' },
        { slug: 'schema', view: 'schema', title: 'Der Bauplan der Tabelle', tab: 'Schema',
            summary: 'Das Schema legt Spalten, Datentypen und Schlüssel der Tabelle buecher fest.' },
        { slug: 'befuellte-tabelle', view: 'records', title: 'Datensätze im Bücherbestand', tab: 'Befüllte Tabelle',
            summary: 'Jede Zeile in buecher enthält ein Buchexemplar. id und exemplarnummer sind für jedes Exemplar eindeutig, auch wenn mehrere Bücher zum selben Genre gehören.' },
    ] },
    { slug: 'datentypen', title: 'Datentypen', nextLabel: 'Zu den Datentypen', steps: [
        { slug: 'text', view: 'datatype-guide', title: 'Text oder Zahl?', tab: 'Text',
            summary: 'Der Datentyp legt fest, welche Werte in eine Spalte passen. Die Speicherangaben gelten pro Wert in MySQL. In den Textbeispielen rechnen wir mit einem Byte pro Zeichen.',
            types: [
                { label: 'Text mit Zeichenlimit', type: 'VARCHAR(20)', detail: 'Für Texte mit unterschiedlicher Länge, etwa Exemplarnummern. Die 20 gibt an, wie viele Zeichen höchstens hineinpassen.', value: "'B-0001'",
                    storage: 'Zum Text kommt 1 Byte für die Länge dazu. B-0001 belegt insgesamt 7 Bytes.' },
                { label: 'Text mit fester Länge', type: 'CHAR(2)', detail: 'Für Werte mit genau zwei Zeichen, etwa das Länderkürzel AT des Erscheinungslandes eines Buches.', value: "'AT'",
                    storage: '2 Bytes pro Wert.' },
                { label: 'Längere Texte', type: 'TEXT', detail: 'Für Beschreibungen, Notizen oder Klappentexte eines Buches.', value: "'Ein Krimi rund um geheimnisvolle Spuren im Wald'",
                    storage: 'Textbytes plus 2 Bytes für die Längenangabe. Bis zu 65.535 Zeichen.' },
            ],
        },
        { slug: 'zahlen', view: 'datatype-guide', title: 'Ganze Zahlen, Messwerte und Geld', tab: 'Zahlen',
            summary: 'Ganze Zahlen haben keine Nachkommastellen. Bei Kommazahlen entscheidet der Zweck, ob der Wert exakt oder näherungsweise gespeichert werden soll.',
            types: [
                { label: 'Kleine ganze Zahlen', type: 'TINYINT / SMALLINT', detail: 'Mit Vorzeichen reicht TINYINT von −128 bis 127, SMALLINT von −32.768 bis 32.767. Eine Lesealtersempfehlung passt in TINYINT, die Seitenzahl eines Buches in SMALLINT.', value: '224',
                    storage: 'TINYINT belegt 1 Byte, SMALLINT 2 Bytes.' },
                { label: 'Ganze Zahlen', type: 'INT / INTEGER', detail: 'INT und INTEGER sind in MySQL zwei Namen für denselben Typ. Er speichert Stückzahlen, IDs oder die Zahl der Exemplare im Bestand. Mit Vorzeichen reicht der Bereich von −2.147.483.648 bis 2.147.483.647.', value: '1500',
                    storage: '4 Bytes je Wert.' },
                { label: 'Sehr große ganze Zahlen', type: 'BIGINT', detail: 'Für Zahlen außerhalb des INT-Bereichs, etwa 5.120.000.000 Bytes für die Datei eines digitalen Buches.', value: '5120000000',
                    storage: '8 Bytes je Wert.' },
                { label: 'Messwerte mit Nachkommastellen', type: 'FLOAT / DOUBLE', detail: 'Für Werte wie eine durchschnittliche Lesedauer in Stunden oder eine Buchbewertung, bei denen kleine Rundungsabweichungen zulässig sind. DOUBLE bietet mehr Genauigkeit als FLOAT.', value: '-3.4',
                    storage: 'FLOAT belegt 4 Bytes, DOUBLE 8 Bytes.' },
                { label: 'Exakte Dezimalzahlen', type: 'DECIMAL(7,2)', detail: 'Für Beträge wie den Ersatzpreis eines Buches. Die 7 gibt die Gesamtzahl der Ziffern an, die 2 die Nachkommastellen. Damit bleiben bis zu fünf Ziffern vor dem Komma. NUMERIC ist in MySQL ein gleichbedeutender Name.', value: '18.90',
                    storage: '4 Bytes bei DECIMAL(7,2). Davon entfallen 3 auf die Vor- und 1 auf die Nachkommastellen.' },
            ],
        },
        { slug: 'datum-und-zeit', view: 'datatype-guide', title: 'Datum und Uhrzeit', tab: 'Datum und Zeit',
            summary: 'Für einen Kalendertag, eine Uhrzeit und einen konkreten Zeitpunkt gibt es unterschiedliche Datentypen.',
            types: [
                { label: 'Ein Kalendertag', type: 'DATE', detail: 'Für das Zugangsdatum eines Buches oder den Tag einer Bibliothekslesung. In SQL steht das Jahr zuerst.', value: "'2025-09-10'",
                    storage: '3 Bytes je Wert.' },
                { label: 'Eine Uhrzeit oder Dauer', type: 'TIME', detail: 'Für die Öffnungszeit der Bibliothek oder eine Dauer wie 01:30:00 (eineinhalb Stunden).', value: "'14:30:00'",
                    storage: '3 Bytes. Für Sekundenbruchteile kommen je nach Genauigkeit bis zu 3 Bytes dazu.' },
                { label: 'Datum und Uhrzeit eines Termins', type: 'DATETIME', detail: 'Für einen Termin mit fester Ortszeit, etwa eine Lesezeit in der Schulbibliothek um 14:30 Uhr. Datum und Uhrzeit bleiben so gespeichert, wie du sie eingibst.', value: "'2026-06-18 14:30:00'",
                    storage: '5 Bytes. Für Sekundenbruchteile kommen je nach Genauigkeit bis zu 3 Bytes dazu.' },
                { label: 'Zeitpunkt eines Ereignisses', type: 'TIMESTAMP', detail: 'Für Ereignisse wie den Zeitpunkt einer Buchausleihe oder Bestellung. MySQL speichert den Zeitpunkt in UTC und gibt ihn in der Zeitzone der Datenbankverbindung aus.', value: "'2026-06-18 09:12:34'",
                    storage: '4 Bytes. Für Sekundenbruchteile kommen je nach Genauigkeit bis zu 3 Bytes dazu.' },
                { label: 'Nur das Jahr', type: 'YEAR', detail: 'Für das Erscheinungsjahr eines Buches, wenn Monat und Tag keine Rolle spielen.', value: '2026',
                    storage: '1 Byte je Wert.' },
            ],
        },
        { slug: 'ja-nein-null', view: 'datatype-guide', title: 'Ja, Nein und fehlende Werte', tab: 'Ja, Nein, NULL',
            summary: 'Ein fehlender Wert sagt etwas anderes aus als Nein oder null Stück. Entscheide beim Entwurf, ob ein Feld ausgefüllt werden muss.',
            types: [
                { label: 'Wahr oder falsch', type: 'BOOLEAN', detail: 'Für Ja/Nein-Angaben wie „verfügbar“. In MySQL gilt TRUE = 1 (Ja) und FALSE = 0 (Nein).', value: 'TRUE',
                    storage: '1 Byte pro Wert (TINYINT).' },
                { label: 'Fehlende Angabe', type: 'NULL', detail: 'NULL bedeutet, dass kein Wert vorhanden ist, etwa wenn das Zugangsdatum eines Buches noch nicht bekannt ist. Mit der Regel NOT NULL wird die Angabe verpflichtend.', value: 'NULL',
                    storage: '0 Bytes für den Wert. InnoDB vermerkt fehlende Werte in den Verwaltungsdaten der Zeile.' },
            ],
        },
        { slug: 'weitere-datentypen', view: 'datatype-guide', title: 'Auswahlwerte, Listen und Dateien', tab: 'Weitere Datentypen',
            summary: 'Eine Spalte kann auch eine festgelegte Auswahl, strukturierte Angaben oder den Inhalt einer Datei speichern.',
            types: [
                { label: 'Ein Wert aus einer festen Auswahl', type: 'ENUM', detail: 'Die erlaubten Werte stehen in der Spaltendefinition. Bei ENUM(\'Abenteuer\', \'Krimi\', \'Roman\') kannst du einem Buch eines dieser drei Genres zuweisen.', value: "'Abenteuer'",
                    storage: '1 Byte bei bis zu 255 erlaubten Werten. Bei mehr Auswahlwerten sind es 2 Bytes.' },
                { label: 'Strukturierte Daten', type: 'JSON', detail: 'Speichert Objekte mit benannten Eigenschaften oder Listen. Hier stehen Sprache (Text) und Anzahl der Bände (Zahl) einer Buchreihe in einer Spalte.', value: '{"sprache":"de","baende":3}',
                    storage: 'Der Platzbedarf hängt von Inhalt und Struktur ab. JSON_STORAGE_SIZE() gibt ihn in Bytes an.' },
                { label: 'Dateiinhalt als Binärdaten', type: 'BLOB', detail: 'Speichert den Inhalt einer Datei direkt in der Datenbank. Die Anwendung kann daraus etwa das Vorschaubild eines Bucheinbands anzeigen. Der Dateiname kann in einer eigenen Textspalte stehen.', example: 'Der Inhalt von vorschaubild.png',
                    storage: 'Dateigröße in Bytes plus 2 Bytes für die Länge. In BLOB passen bis zu 65.535 Bytes Dateiinhalt.' },
            ],
        },
        { slug: 'datentyp-einstellen', view: 'datatype-settings', title: 'Datentyp in SQL festlegen', tab: 'Datentyp einstellen',
            summary: 'Wähle eine Beispielspalte aus dem Bibliotheksbestand und sieh dir ihre SQL-Definition an.',
            instructions: [
                'Mit CREATE TABLE legst du eine Tabelle wie buecher an. In der Klammer stehen die Spalten. Hinter jedem Spaltennamen folgt der Datentyp.',
                'Typen wie VARCHAR und DECIMAL erhalten zusätzliche Angaben in Klammern. Bei VARCHAR ist es die Zeichenanzahl, bei DECIMAL sind es Gesamtstellen und Nachkommastellen.',
                'Zusätzliche Regeln stehen hinter dem Typ. NOT NULL macht die Angabe verpflichtend.',
                'In MySQL kannst du einen bestehenden Datentyp mit ALTER TABLE und MODIFY COLUMN ändern. Prüfe vorher, ob die vorhandenen Daten in den neuen Typ passen.',
            ],
        },
    ] },
    { slug: 'selektionsabfragen', title: 'Selektionsabfragen', nextLabel: 'Zu den Selektionsabfragen', steps: [
        { slug: 'einfuehrung', view: 'query-introduction', title: 'Was ist eine Abfrage?', tab: 'Einführung',
            summary: 'Eine Abfrage (englisch: Query) ist ein formulierter Auftrag an die Datenbank. Je nach Abfrage kannst du damit Daten abrufen, ändern, einfügen oder löschen.',
            detail: 'Eine Selektionsabfrage/Auswahlabfrage liest Daten. Bedingungen bestimmen, welche Bücher aus buecher ins Ergebnis kommen. Die Auswahl der Spalten bestimmt, welche Angaben du zu diesen Büchern siehst.',
            example: '„Zeige mir die Titel aller verfügbaren Bücher.“ Die Datenbank wählt die Zeilen der verfügbaren Bücher aus buecher aus und zeigt daraus nur die Spalte titel.',
        },
        { slug: 'select', view: 'select', title: 'Spalten für die Ausgabe wählen', tab: 'SELECT',
            summary: 'Nach SELECT stehen die gewünschten Spalten, etwa titel oder genre. Ein Stern (*) steht für alle Spalten.' },
        { slug: 'from', view: 'from', title: 'Die Quelltabelle lesen', tab: 'FROM',
            summary: 'Nach FROM steht die Tabelle, aus der SQLite die Spalten liest. Bei unseren Büchern ist das buecher.' },
        { slug: 'where', view: 'where', title: 'Passende Datensätze auswählen', tab: 'WHERE',
            summary: 'WHERE wählt die Zeilen aus buecher aus, auf die die Bedingung zutrifft. Die Bedingung darf auch Spalten verwenden, die nicht in der Ausgabe stehen. Mehrere Bedingungen lassen sich mit AND oder OR verbinden.',
            logic: [
                { operator: 'AND', meaning: 'Beide Bedingungen müssen zutreffen. Von den Büchern bleibt nur ein Abenteuerbuch bis 250 Seiten übrig („Der geheime Garten“ mit 224 Seiten); das Abenteuerbuch mit 312 Seiten scheidet ebenso aus wie Bücher anderer Genres.',
                    example: 'genre = \'Abenteuer\' AND seitenanzahl <= 250' },
                { operator: 'OR', meaning: 'Mindestens eine Bedingung muss zutreffen; beide dürfen zutreffen. Auch längere Abenteuerbücher und Bücher anderer Genres bis 250 Seiten sind dabei. Hier sind es vier Treffer.',
                    example: 'genre = \'Abenteuer\' OR seitenanzahl <= 250' },
            ],
        },
        { slug: 'suchwerte-und-operatoren', view: 'where-reference', title: 'Suchwerte und Operatoren', tab: 'Suchwerte und Operatoren',
            summary: 'Je nach Spalte suchst du nach einem genauen Wert, einem Datum oder einem Textmuster. Der Operator bestimmt, wie die Datenbank den Wert vergleicht.',
            searchExamples: [
                { title: 'Text mit einfachen Anführungszeichen',
                    meaning: 'Mit = vergleichst du den ganzen Textwert. Nur der Suchtext steht in einfachen geraden Anführungszeichen. Der Spaltenname genre bleibt ohne Anführungszeichen, Zahlen ebenfalls.',
                    example: 'genre = \'Abenteuer\'',
                    result: '„Der geheime Garten“ und „Die Insel der Entdecker“.' },
                { title: 'Datum im Format JJJJ-MM-TT',
                    meaning: 'Schreibe Jahr, Monat und Tag in dieser Reihenfolge, mit Bindestrichen und in einfachen Anführungszeichen. = sucht einen bestimmten Tag, >= sucht ab diesem Tag einschließlich.',
                    example: 'zugangsdatum >= \'2025-11-12\'',
                    result: '„Die Insel der Entdecker“ und „Sterne über der Stadt“.' },
                { title: 'Textmuster mit LIKE',
                    meaning: 'Wenn du nur einen Teil des Textes kennst, verwende LIKE. Das Muster steht in einfachen Anführungszeichen. % steht für beliebig viele Zeichen (auch keine), _ für genau ein Zeichen. Mit % auf beiden Seiten kann der Suchtext an beliebiger Stelle stehen.',
                    example: 'titel LIKE \'%Garten%\'',
                    result: '„Der geheime Garten“.' },
            ],
            comparisons: [
                { operator: '=', meaning: 'Der Wert ist gleich.', example: 'genre = \'Abenteuer\'' },
                { operator: '<> / !=', meaning: 'Der Wert ist ungleich. <> und != bedeuten dasselbe.', example: 'genre <> \'Roman\'' },
                { operator: '<', meaning: 'Der Wert ist kleiner als der Grenzwert (Grenzwert nicht inklusive).', example: 'seitenanzahl < 250' },
                { operator: '<=', meaning: 'Der Wert ist kleiner oder gleich (Grenzwert inklusive).', example: 'seitenanzahl <= 250' },
                { operator: '>', meaning: 'Der Wert ist größer als der Grenzwert (Grenzwert nicht inklusive).', example: 'seitenanzahl > 250' },
                { operator: '>=', meaning: 'Der Wert ist größer oder gleich (Grenzwert inklusive).', example: 'seitenanzahl >= 250' },
            ],
            predicates: [
                { operator: 'BETWEEN', meaning: 'Der Wert liegt zwischen zwei Grenzen; beide Grenzen sind inklusive.',
                    example: 'seitenanzahl BETWEEN 150 AND 250' },
                { operator: 'IN', meaning: 'Der Wert kommt in der aufgezählten Liste vor.',
                    example: 'genre IN (\'Abenteuer\', \'Krimi\')' },
                { operator: 'LIKE', meaning: 'Vergleich mit einem Muster: % steht für beliebig viele (auch null) Zeichen, _ für genau ein Zeichen.',
                    example: 'titel LIKE \'Spuren%\'' },
                { operator: 'IS NULL / IS NOT NULL', meaning: 'IS NULL findet fehlende Werte, IS NOT NULL vorhandene. Mit = NULL findest du keine fehlenden Werte.',
                    example: 'ersatzpreis_euro IS NOT NULL' },
            ],
        },
    ] },
    { slug: 'beziehungen', title: 'Beziehungen / Relationen', nextLabel: 'Zu den Beziehungen', steps: [
        { slug: 'zwei-tabellen', view: 'shop-table-comparison', title: 'Warum zwei Tabellen?', tab: 'Eine oder zwei Tabellen?',
            summary: 'Redundanz bedeutet hier, dass dieselbe Information unnötig mehrfach gespeichert wird. Speichern wir Name und Beschreibung eines Genres nur einmal, vermeiden wir widersprüchliche Angaben bei Änderungen.',
            combinedColumns: [{ key: 'titel', heading: 'Buchtitel' }, { key: 'genre', heading: 'Genre' }, { key: 'beschreibung', heading: 'Beschreibung' }],
            combinedRows: comparisonRows,
            combinedHighlight: {
                cells: Object.fromEntries(comparisonRows.filter(row => row.genre === abenteuerGenre.name)
                    .map(row => [row.id, ['genre', 'beschreibung']])),
            },
            genreColumns: [{ key: 'id' }, { key: 'name', heading: 'Genre' }, genreDescriptionColumn],
            genres: bookGenres,
            genreHighlight: { cells: { [abenteuerGenre.id]: ['name', 'beschreibung'] } },
            bookColumns: [{ key: 'titel', heading: 'Buchtitel' }, genreIdColumn],
            books: booksWithGenreIds,
        },
        { slug: 'kategorie-id', view: 'relation-introduction', title: 'Jedes Genre hat eine ID', tab: 'Genre-ID',
            summary: 'Eine Beziehung verbindet passende Zeilen aus zwei Tabellen. Dazu brauchen wir zuerst eine eindeutige Kennzeichnung für jedes Genre.',
            genreColumns: genreLookupColumns,
            genres: bookGenres,
        },
        { ...genreLookup, slug: 'kategorie-zuordnen', title: 'Vom Buch zu seinem Genre', tab: 'Genre zuordnen',
            summary: `Bei „Der geheime Garten“ steht in genre_id der Wert ${abenteuerGenre.id}. Suche diese ID in genres. Dort steht „Abenteuer“.`,
        },
        { slug: 'beide-richtungen', view: 'relation-directions', title: 'Die Zuordnung in beide Richtungen lesen', tab: 'Beide Richtungen',
            summary: 'Die gleiche Zuordnung beantwortet zwei Fragen: Welches Genre gehört zu einem Buch, und welche Bücher gehören zu einem Genre?',
            bookColumns: bookLookupColumns,
            exampleBook: directionExampleBook,
            books: [directionExampleBook],
            bookHighlight: { row: directionExampleBook.id, column: genreIdColumn.key },
            genreColumns: genreLookupColumns,
            genres: [abenteuerGenre],
            genreHighlight: { row: abenteuerGenre.id, column: 'id' },
            allBooks: booksWithGenreIds,
            matchIds: directionMatchingBooks.map(book => book.id),
            matchingBooks: directionMatchingBooks,
        },
        { slug: 'eins-zu-viele', view: 'shop-relation', title: '1:n-Beziehung', tab: '1:n-Beziehung',
            summary: 'Zu einem Genre können mehrere Bücher gehören. Jedes Buch ist in dieser Variante genau einem Genre zugeordnet.',
            cardinality: true,
            genreColumns: genreLookupColumns,
            genres: [abenteuerGenre],
            genreHighlight: { column: 'id' },
            bookColumns: bookLookupColumns,
            books: booksWithGenreIds.filter(book => book.genre_id === abenteuerGenre.id),
            bookHighlight: { column: genreIdColumn.key },
        },
    ] },
    { slug: 'join', title: 'JOIN', nextLabel: 'Zum JOIN', steps: [
        { ...genreLookup, slug: 'von-hand-zuordnen', title: 'Welches Genre hat das Buch?', tab: 'Von Hand zuordnen',
            summary: `Verfolge bei „Der geheime Garten“ die markierte ${abenteuerGenre.id} von buecher zur passenden Zeile in genres. Dort steht der Name des Genres.`,
        },
        { slug: 'spaltennamen', view: 'join-column-names', title: 'Welche Spalte ist gemeint?', tab: 'Spaltennamen und AS',
            summary: 'Buchtitel und Genre-Name kommen aus verschiedenen Tabellen. In der Abfrage geben wir an, aus welcher Tabelle die Spalte kommen soll, und benennen sie im Ergebnis verständlich.',
        },
        { ...bookJoin, slug: 'join-und-on', title: 'Zwei Tabellen mit JOIN verbinden', tab: 'JOIN und ON',
            summary: 'Wir verbinden jede Buchzeile aus buecher mit der passenden Genrezeile aus genres. So stehen Buchtitel und Genre-Name in derselben Ergebniszeile.',
        },
        { ...bookJoin, slug: 'uebung-mit-where', title: 'Nur Abenteuerbücher anzeigen', tab: 'Übung mit WHERE',
            summary: 'ON verbindet die passenden Buch- und Genrezeilen. WHERE schränkt danach das Ergebnis ein. Wähle „Abenteuer“ und prüfe, ob nur „Der geheime Garten“ und „Die Insel der Entdecker“ angezeigt werden.',
            genres: bookGenres,
        },
    ] },
]
