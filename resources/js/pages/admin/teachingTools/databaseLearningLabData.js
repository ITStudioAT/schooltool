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
    { name: 'inventarnummer', label: 'Inventarnummer', type: 'VARCHAR(20)', value: "'0042'",
        hint: 'Die Inventarnummer ist Text mit bis zu 20 Zeichen. Die führenden Nullen bleiben erhalten.',
        storage: '5 Bytes für 0042. Vier Bytes für die vier Zeichen und ein Byte für die Längenangabe.' },
    { name: 'gewicht_g', label: 'Gewicht in Gramm', type: 'INT', value: '280',
        hint: 'Das Gewicht wird in ganzen Gramm gespeichert. So kannst du die Werte sortieren, vergleichen und addieren.',
        storage: '4 Bytes je Wert.' },
    { name: 'einreichgebuehr_euro', label: 'Einreichgebühr in Euro', type: 'DECIMAL(6,2)', value: '12.50',
        hint: 'Bei DECIMAL(6,2) sind sechs Ziffern insgesamt vorgesehen, davon zwei für die Cent.',
        storage: '3 Bytes. Zwei Bytes für bis zu vier Vorkommastellen und ein Byte für zwei Nachkommastellen.' },
    { name: 'verfuegbar', label: 'Verfügbar', type: 'BOOLEAN', value: 'TRUE',
        hint: 'TRUE bedeutet, dass das Gerät verfügbar ist. FALSE bedeutet, dass es nicht verfügbar ist.',
        storage: '1 Byte je Wert.' },
    { name: 'vorfuehrdatum', label: 'Vorführdatum', type: 'DATE', value: "'2026-06-18'",
        hint: 'DATE speichert einen Kalendertag. Im SQL-Beispiel steht das Jahr zuerst.',
        storage: '3 Bytes je Wert.' },
    { name: 'dateigroesse_bytes', label: 'Dateigröße in Bytes', type: 'BIGINT', value: '5120000000',
        hint: 'Die Datei ist 5.120.000.000 Bytes groß. Diese Zahl passt in BIGINT und überschreitet den Wertebereich von INT.',
        storage: '8 Bytes für die Zahl. Sie gibt die Größe der Datei an.' },
]

export const designIntroduction = {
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
        ['Name', 'Nachname und Vorname'],
        ['Adresse', 'Straße, Postleitzahl, Ort und Land'],
    ],
}

const shopCategories = [
    { id: 10, name: 'Schreibwaren', beschreibung: 'Stifte und Papier' },
    { id: 20, name: 'Unterwegs', beschreibung: 'Zubehör für unterwegs' },
]
const shopProducts = [
    { id: 101, name: 'Heft', kategorie_id: 10 },
    { id: 102, name: 'Bleistift', kategorie_id: 10 },
    { id: 103, name: 'Trinkflasche', kategorie_id: 20 },
]
const shopProductsWithCategoryDetails = shopProducts.map(product => {
    const category = shopCategories.find(item => item.id === product.kategorie_id)
    return { ...product, kategorie: category.name, beschreibung: category.beschreibung }
})
const productName = { key: 'name', heading: 'Produkt' }
const categoryName = { key: 'kategorie', heading: 'Kategorie' }
const categoryDescription = { key: 'beschreibung', heading: 'Beschreibung' }
const shopCategoryColumns = [{ key: 'id' }, { key: 'name' }]
const categoryReference = { key: 'kategorie_id' }
const shopCategoryLookup = {
    view: 'shop-relation',
    categoryColumns: shopCategoryColumns,
    categories: shopCategories,
    categoryHighlight: { row: shopCategories[0].id, column: 'id' },
    productColumns: [{ key: 'id' }, productName, categoryReference],
    products: [shopProducts[0]],
    productHighlight: { row: shopProducts[0].id, column: categoryReference.key },
}
const shopJoin = {
    view: 'shop-join',
    columns: [{ key: 'name', heading: 'produkt' }, { key: 'kategorie' }],
    rows: shopProductsWithCategoryDetails,
}

export const chapters = [
    { title: 'Grundlagen von Datenbanken', steps: [
        { view: 'database', title: 'Was ist eine Datenbank?', tab: 'Datenbank',
            summary: 'Eine Datenbank speichert zusammengehörige Daten. Ein Verleih kann darin Geräte finden und Angaben wie Standort oder Verfügbarkeit ändern.',
            v4Introduction: {
                definition: 'Eine Datenbank verwaltet zusammengehörige Daten. Das heißt: Man kann Daten hinzufügen, suchen, ändern und löschen.',
                example: 'Ein Geschäft nutzt zum Beispiel zwei Tabellen:',
                items: [
                    'Die Kundendaten speichert es in einer Tabelle.',
                    'Die Artikeldaten speichert es in einer anderen Tabelle.',
                ],
            } },
        { view: 'structure', title: 'Tabelle, Datensatz, Spalte und Feld', tab: 'Aufbau einer Tabelle',
            summary: 'Wähle einen Begriff. Die Markierung zeigt dir, welcher Teil der Tabelle gemeint ist.' },
        { view: 'key', title: 'Was ist ein Primärschlüssel?', tab: 'Primärschlüssel',
            summary: 'Ein Primärschlüssel identifiziert einen Datensatz eindeutig. Er besteht aus einem oder mehreren Datenfeldern. Jedes Schlüsselfeld muss ausgefüllt sein. Der einzelne Wert oder die Kombination kommt in der Tabelle genau einmal vor.',
            question: {
                prompt: 'Welche Spalte unterscheidet die beiden Mikrofone?',
                options: [
                    { label: 'name', feedback: 'Beide heißen Handmikrofon. Suche zwei unterschiedliche Werte.' },
                    { label: 'id', correct: true, feedback: 'Richtig. 102 und 103 bezeichnen zwei verschiedene Geräte.' },
                ],
            },
        },
        { view: 'relations', title: 'Wie hängen Tabellen zusammen?', tab: 'Beziehungen',
            summary: 'Im relationalen Modell verbinden Werte passende Zeilen. Der Fremdschlüssel verweist auf den Schlüssel einer anderen Tabelle.',
            v4Introduction: {
                definition: 'Eine Relation ist in einer relationalen Datenbank eine Tabelle. Eine Beziehung zeigt, welche Einträge aus verschiedenen Tabellen zusammengehören.',
                example: 'Ein relationales Datenbankmanagementsystem (RDBMS) ist die Software, die Daten in Tabellen verwaltet und zusammengehörige Informationen aus mehreren Tabellen abrufen lässt.',
            } },
    ] },
    { title: 'Tabellenentwurf', nextLabel: 'Zum Tabellenentwurf', steps: [
        { view: 'mapping', title: 'Vom Geräteetikett zur Tabelle', tab: 'Felder festlegen',
            summary: 'Die Inventarnummer kommt vom Etikett. Beim Einfügen eines Geräts vergibt die Datenbank die id automatisch.' },
        { view: 'types', title: 'Text und ganze Zahlen', tab: 'Text und Zahlen',
            summary: 'Der Datentyp bestimmt, welche Werte in eine Spalte passen.',
            examples: [
                { column: 'name', detail: 'Text mit bis zu 80 Zeichen.', pairs: [['Gerätename', "'Handmikrofon'"]] },
                { column: 'gewicht_g', detail: 'Ganze Zahl. UNSIGNED erlaubt 0 bis 65.535.',
                    pairs: [['280 Gramm', '280'], ['620 Gramm', '620']] },
            ],
            question: {
                prompt: 'Welcher Typ passt zum Gewicht in ganzen Gramm?',
                options: [
                    { label: 'VARCHAR(80)', feedback: 'VARCHAR speichert Text. Das Gewicht soll sich als Zahl vergleichen lassen.' },
                    { label: 'SMALLINT UNSIGNED', correct: true, feedback: 'Richtig. 280 ist eine ganze Zahl ohne Minuszeichen.' },
                ],
            },
        },
        { view: 'types', title: 'Datum und Ja/Nein', tab: 'Datum und Ja/Nein',
            summary: 'Zugangstag und Verfügbarkeit speichern unterschiedliche Arten von Information.',
            examples: [
                { column: 'seit', detail: 'Kalendertag ohne Uhrzeit. SQL schreibt Jahr, Monat, Tag.',
                    pairs: [['14.09.2025', "'2025-09-14'"]] },
                { column: 'verfuegbar', detail: 'Ein Wahrheitswert für Ja oder Nein.',
                    pairs: [['Ja', '1'], ['Nein', '0']] },
            ],
        },
        { view: 'decimal', title: 'Eine Gebühr centgenau speichern', tab: 'Dezimalzahlen',
            summary: 'DECIMAL speichert Beträge exakt. Die Zahlen in Klammern legen fest, wie viele Ziffern Platz haben.',
            question: {
                prompt: 'Wofür steht die 2 in DECIMAL(7,2)?',
                options: [
                    { label: 'Zwei Stellen nach dem Komma', correct: true, feedback: 'Richtig. Bei 4,50 € sind das die 50 Cent.' },
                    { label: 'Zwei Ziffern insgesamt', feedback: 'Die 7 begrenzt die Ziffern insgesamt. Die 2 gibt die Nachkommastellen an.' },
                ],
            },
        },
        { view: 'schema', title: 'Der Bauplan der Tabelle', tab: 'Schema',
            summary: 'Das Schema legt Spalten, Datentypen und Schlüssel fest.' },
        { view: 'records', title: 'Datensätze im Gerätebestand', tab: 'Befüllte Tabelle',
            summary: 'Jede Zeile enthält ein Gerät. Jede Spalte speichert dieselbe Art von Angabe.' },
    ] },
    { title: 'Datentypen', nextLabel: 'Zu den Datentypen', steps: [
        { view: 'datatype-guide', title: 'Text oder Zahl?', tab: 'Text',
            summary: 'Der Datentyp legt fest, welche Werte in eine Spalte passen. Die Speicherangaben gelten pro Wert in MySQL. In den Textbeispielen rechnen wir mit einem Byte pro Zeichen.',
            types: [
                { label: 'Text mit Zeichenlimit', type: 'VARCHAR(20)', detail: 'Für Texte mit unterschiedlicher Länge, etwa Inventarnummern. Die 20 gibt an, wie viele Zeichen höchstens hineinpassen.', value: "'0042'",
                    storage: 'Zum Text kommt 1 Byte für die Länge dazu. 0042 belegt insgesamt 5 Bytes.' },
                { label: 'Text mit fester Länge', type: 'CHAR(2)', detail: 'Für Werte mit genau zwei Zeichen, etwa das Länderkürzel AT.', value: "'AT'",
                    storage: '2 Bytes pro Wert.' },
                { label: 'Längere Texte', type: 'TEXT', detail: 'Für Beschreibungen, Notizen oder Zusammenfassungen.', value: "'Mikrofon für Interviews'",
                    storage: 'Textbytes plus 2 Bytes für die Längenangabe. Bis zu 65.535 Zeichen.' },
            ],
            question: {
                prompt: 'Die Inventarnummer 0042 soll mit beiden Nullen erhalten bleiben. Welchen Typ wählst du?',
                options: [
                    { label: 'VARCHAR(20)', correct: true, feedback: 'Richtig. Als Text bleibt die Inventarnummer 0042 erhalten.' },
                    { label: 'INTEGER', feedback: 'Als Zahl wird daraus 42. Die führenden Nullen gehören hier zur Kennzeichnung.' },
                ],
            },
        },
        { view: 'datatype-guide', title: 'Ganze Zahlen, Messwerte und Geld', tab: 'Zahlen',
            summary: 'Ganze Zahlen haben keine Nachkommastellen. Bei Kommazahlen entscheidet der Zweck, ob der Wert exakt oder näherungsweise gespeichert werden soll.',
            types: [
                { label: 'Kleine ganze Zahlen', type: 'TINYINT / SMALLINT', detail: 'Mit Vorzeichen reicht TINYINT von −128 bis 127, SMALLINT von −32.768 bis 32.767. Ein Mindestalter passt in TINYINT, eine Laufzeit in Minuten in SMALLINT.', value: '12',
                    storage: 'TINYINT belegt 1 Byte, SMALLINT 2 Bytes.' },
                { label: 'Ganze Zahlen', type: 'INT / INTEGER', detail: 'INT und INTEGER sind in MySQL zwei Namen für denselben Typ. Er speichert Stückzahlen, IDs oder ganze Gramm. Mit Vorzeichen reicht der Bereich von −2.147.483.648 bis 2.147.483.647.', value: '280',
                    storage: '4 Bytes je Wert.' },
                { label: 'Sehr große ganze Zahlen', type: 'BIGINT', detail: 'Für Zahlen außerhalb des INT-Bereichs, etwa 5.120.000.000 Bytes für eine Filmdatei.', value: '5120000000',
                    storage: '8 Bytes je Wert.' },
                { label: 'Messwerte mit Nachkommastellen', type: 'FLOAT / DOUBLE', detail: 'Für Werte wie Temperatur oder Tonpegel, bei denen kleine Rundungsabweichungen zulässig sind. DOUBLE bietet mehr Genauigkeit als FLOAT.', value: '-3.4',
                    storage: 'FLOAT belegt 4 Bytes, DOUBLE 8 Bytes.' },
                { label: 'Exakte Dezimalzahlen', type: 'DECIMAL(7,2)', detail: 'Für Beträge wie eine Leihgebühr. Die 7 gibt die Gesamtzahl der Ziffern an, die 2 die Nachkommastellen. Damit bleiben bis zu fünf Ziffern vor dem Komma. NUMERIC ist in MySQL ein gleichbedeutender Name.', value: '4.50',
                    storage: '4 Bytes bei DECIMAL(7,2). Davon entfallen 3 auf die Vor- und 1 auf die Nachkommastellen.' },
            ],
        },
        { view: 'datatype-guide', title: 'Datum und Uhrzeit', tab: 'Datum und Zeit',
            summary: 'Für einen Kalendertag, eine Uhrzeit und einen konkreten Zeitpunkt gibt es unterschiedliche Datentypen.',
            types: [
                { label: 'Ein Kalendertag', type: 'DATE', detail: 'Für das Datum einer Vorführung oder den Tag eines Einkaufs. In SQL steht das Jahr zuerst.', value: "'2026-06-18'",
                    storage: '3 Bytes je Wert.' },
                { label: 'Eine Uhrzeit oder Dauer', type: 'TIME', detail: 'Für den Beginn einer Vorführung oder eine Dauer wie 01:30:00 (eineinhalb Stunden).', value: "'14:30:00'",
                    storage: '3 Bytes. Für Sekundenbruchteile kommen je nach Genauigkeit bis zu 3 Bytes dazu.' },
                { label: 'Datum und Uhrzeit eines Termins', type: 'DATETIME', detail: 'Für einen Termin mit fester Ortszeit, etwa die Technikprobe um 14:30 Uhr. Datum und Uhrzeit bleiben so gespeichert, wie du sie eingibst.', value: "'2026-06-18 14:30:00'",
                    storage: '5 Bytes. Für Sekundenbruchteile kommen je nach Genauigkeit bis zu 3 Bytes dazu.' },
                { label: 'Zeitpunkt eines Ereignisses', type: 'TIMESTAMP', detail: 'Für Ereignisse wie den Eingang einer Einreichung. MySQL speichert den Zeitpunkt in UTC und gibt ihn in der Zeitzone der Datenbankverbindung aus.', value: "'2026-06-18 09:12:34'",
                    storage: '4 Bytes. Für Sekundenbruchteile kommen je nach Genauigkeit bis zu 3 Bytes dazu.' },
                { label: 'Nur das Jahr', type: 'YEAR', detail: 'Für ein Produktionsjahr, wenn Monat und Tag keine Rolle spielen.', value: '2026',
                    storage: '1 Byte je Wert.' },
            ],
        },
        { view: 'datatype-guide', title: 'Ja, Nein und fehlende Werte', tab: 'Ja, Nein, NULL',
            summary: 'Ein fehlender Wert sagt etwas anderes aus als Nein oder null Stück. Entscheide beim Entwurf, ob ein Feld ausgefüllt werden muss.',
            types: [
                { label: 'Wahr oder falsch', type: 'BOOLEAN', detail: 'Für Ja/Nein-Angaben wie „verfügbar“. In MySQL gilt TRUE = 1 (Ja) und FALSE = 0 (Nein).', value: 'TRUE',
                    storage: '1 Byte pro Wert (TINYINT).' },
                { label: 'Fehlende Angabe', type: 'NULL', detail: 'NULL bedeutet, dass kein Wert vorhanden ist, etwa wenn der Vorführtermin noch offen ist. Mit der Regel NOT NULL wird die Angabe verpflichtend.', value: 'NULL',
                    storage: '0 Bytes für den Wert. InnoDB vermerkt fehlende Werte in den Verwaltungsdaten der Zeile.' },
            ],
            question: {
                prompt: 'Die Verfügbarkeit eines Geräts ist unbekannt. Welcher Wert drückt das aus?',
                options: [
                    { label: 'NULL', correct: true, feedback: 'Richtig. NULL bedeutet, dass die Angabe fehlt.' },
                    { label: 'FALSE', feedback: 'FALSE bedeutet hier, dass das Gerät nicht verfügbar ist. Bei unbekannter Verfügbarkeit fehlt diese Information.' },
                ],
            },
        },
        { view: 'datatype-guide', title: 'Auswahlwerte, Listen und Dateien', tab: 'Weitere Datentypen',
            summary: 'Eine Spalte kann auch eine festgelegte Auswahl, strukturierte Angaben oder den Inhalt einer Datei speichern.',
            types: [
                { label: 'Ein Wert aus einer festen Auswahl', type: 'ENUM', detail: 'Die erlaubten Werte stehen in der Spaltendefinition. Bei ENUM(\'Bild\', \'Ton\', \'Licht\') kannst du einem Gerät eine dieser drei Kategorien zuweisen.', value: "'Ton'",
                    storage: '1 Byte bei bis zu 255 erlaubten Werten. Bei mehr Auswahlwerten sind es 2 Bytes.' },
                { label: 'Strukturierte Daten', type: 'JSON', detail: 'Speichert Objekte mit benannten Eigenschaften oder Listen. Hier stehen Anschluss (Text) und Kabellänge (Zahl) in einer Spalte.', value: '{"anschluss":"USB-C","kabellaenge_m":2}',
                    storage: 'Der Platzbedarf hängt von Inhalt und Struktur ab. JSON_STORAGE_SIZE() gibt ihn in Bytes an.' },
                { label: 'Dateiinhalt als Binärdaten', type: 'BLOB', detail: 'Speichert den Inhalt einer Datei direkt in der Datenbank. Die Anwendung kann daraus etwa das Vorschaubild eines Films anzeigen. Der Dateiname kann in einer eigenen Textspalte stehen.', example: 'Der Inhalt von vorschaubild.png',
                    storage: 'Dateigröße in Bytes plus 2 Bytes für die Länge. In BLOB passen bis zu 65.535 Bytes Dateiinhalt.' },
            ],
        },
        { view: 'datatype-settings', title: 'Datentyp in SQL festlegen', tab: 'Datentyp einstellen',
            summary: 'Wähle eine Beispielspalte und sieh dir ihre SQL-Definition an.',
            instructions: [
                'Mit CREATE TABLE legst du eine Tabelle an. In der Klammer stehen die Spalten. Hinter jedem Spaltennamen folgt der Datentyp.',
                'Typen wie VARCHAR und DECIMAL erhalten zusätzliche Angaben in Klammern. Bei VARCHAR ist es die Zeichenanzahl, bei DECIMAL sind es Gesamtstellen und Nachkommastellen.',
                'Zusätzliche Regeln stehen hinter dem Typ. NOT NULL macht die Angabe verpflichtend.',
                'In MySQL kannst du einen bestehenden Datentyp mit ALTER TABLE und MODIFY COLUMN ändern. Prüfe vorher, ob die vorhandenen Daten in den neuen Typ passen.',
            ],
        },
    ] },
    { title: 'Selektionsabfragen', nextLabel: 'Zu den Selektionsabfragen', steps: [
        { view: 'query-introduction', title: 'Was ist eine Abfrage?', tab: 'Einführung',
            summary: 'Eine Abfrage (englisch: Query) ist ein formulierter Auftrag an die Datenbank. Je nach Abfrage kannst du damit Daten abrufen, ändern, einfügen oder löschen.',
            detail: 'Eine Selektionsabfrage liest Daten. Bedingungen bestimmen, welche Datensätze ins Ergebnis kommen. Die Auswahl der Spalten bestimmt, welche Angaben du zu diesen Datensätzen siehst.',
            example: '„Zeige mir die Titel aller verfügbaren Bücher.“ Die Datenbank wählt die Zeilen der verfügbaren Bücher aus und zeigt daraus nur die Spalte Titel.',
        },
        { view: 'select', title: 'Spalten für die Ausgabe wählen', tab: 'SELECT',
            summary: 'Nach SELECT stehen die gewünschten Spalten. Ein Stern (*) steht für alle Spalten.' },
        { view: 'from', title: 'Die Quelltabelle lesen', tab: 'FROM',
            summary: 'Nach FROM steht die Tabelle, aus der SQLite die Spalten liest.' },
        { view: 'where', title: 'Passende Datensätze auswählen', tab: 'WHERE',
            summary: 'WHERE lässt nur passende Zeilen durch. Mit AND müssen beide Bedingungen zutreffen, auch in Spalten außerhalb der Ausgabe.' },
        { view: 'challenge', title: 'Ein leichtes Tongerät finden', tab: 'SQL ausprobieren',
            summary: 'Finde Tongeräte bis einschließlich 250 g und gib nur ihre Namen aus.' },
    ] },
    { title: 'Beziehungen / Relationen', nextLabel: 'Zu den Beziehungen', steps: [
        { view: 'shop-table-comparison', title: 'Warum zwei Tabellen?', tab: 'Eine oder zwei Tabellen?',
            summary: 'Ein kleiner Onlineshop ordnet jedes Produkt genau einer Kategorie zu. Die Kategorie „Schreibwaren“ soll in „Schreibbedarf“ umbenannt werden.',
            combinedColumns: [productName, categoryName, categoryDescription],
            combinedRows: shopProductsWithCategoryDetails,
            categoryColumns: [{ key: 'name', heading: 'Kategorie' }, categoryDescription],
            categories: shopCategories,
            productColumns: [productName, categoryName],
            products: shopProductsWithCategoryDetails,
        },
        { view: 'relation-introduction', title: 'Jede Kategorie hat eine ID', tab: 'Kategorie-ID',
            summary: 'Eine Beziehung verbindet passende Zeilen aus zwei Tabellen. Dazu brauchen wir zuerst eine eindeutige Kennzeichnung für jede Kategorie.',
            categoryColumns: shopCategoryColumns,
            categories: shopCategories,
        },
        { ...shopCategoryLookup, title: 'Vom Heft zu seiner Kategorie', tab: 'Kategorie zuordnen',
            summary: 'Beim Heft steht in der Spalte kategorie_id der Wert 10. Suche die 10 in der Spalte id der Kategorientabelle. Dort steht „Schreibwaren“.',
        },
        { view: 'relation-directions', title: 'Die Zuordnung in beide Richtungen lesen', tab: 'Beide Richtungen',
            summary: 'Die gleiche Zuordnung beantwortet zwei Fragen.',
        },
        { view: 'shop-relation', title: '1:n-Beziehung', tab: '1:n-Beziehung',
            summary: 'Zu einer Kategorie können mehrere Produkte gehören. Jedes Produkt ist in diesem Shop genau einer Kategorie zugeordnet.',
            cardinality: true,
            categoryColumns: shopCategoryColumns,
            categories: [shopCategories[0]],
            categoryHighlight: { column: 'id' },
            productColumns: [productName, categoryReference],
            products: shopProducts.filter(product => product.kategorie_id === shopCategories[0].id),
            productHighlight: { column: categoryReference.key },
        },
    ] },
    { title: 'JOIN', nextLabel: 'Zum JOIN', steps: [
        { ...shopCategoryLookup, title: 'Wie heißt die Kategorie zum Heft?', tab: 'Von Hand zuordnen',
            summary: 'Wir wollen für jedes Produkt den Namen seiner Kategorie anzeigen. Verfolge beim Heft die markierte 10 von der Produkttabelle zur passenden Zeile in der Kategorientabelle.',
        },
        { view: 'join-column-names', title: 'Welche Spalte ist gemeint?', tab: 'Spaltennamen und AS',
            summary: 'Beide Tabellen haben eine Namensspalte. In der Abfrage geben wir deshalb an, aus welcher Tabelle der Name kommen soll.',
        },
        { ...shopJoin, title: 'Zwei Tabellen mit JOIN verbinden', tab: 'JOIN und ON',
            summary: 'Wir verbinden die Produktzeile des Hefts mit der Kategoriezeile „Schreibwaren“. So können beide Namen in derselben Ergebniszeile stehen.',
        },
        { ...shopJoin, title: 'Nur Schreibwaren anzeigen', tab: 'Übung mit WHERE',
            summary: 'ON verbindet die passenden Produkt- und Kategoriezeilen. WHERE schränkt danach das Ergebnis ein. Wähle „Schreibwaren“ und prüfe, ob nur Heft und Bleistift angezeigt werden.',
            categories: shopCategories,
        },
    ] },
]
