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

export const chapters = [
    { title: 'Grundlagen von Datenbanken', steps: [
        { view: 'database', title: 'Was ist eine Datenbank?', tab: 'Datenbank',
            summary: 'Eine Datenbank speichert zusammengehörige Daten. Ein Verleih kann darin Geräte finden und Angaben wie Standort oder Verfügbarkeit ändern.' },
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
            summary: 'Im relationalen Modell verbinden Werte passende Zeilen. Der Fremdschlüssel verweist auf den Schlüssel einer anderen Tabelle.' },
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
    { title: 'Selektionsabfragen', nextLabel: 'Zu den Selektionsabfragen', steps: [
        { view: 'select', title: 'Spalten für die Ausgabe wählen', tab: 'SELECT',
            summary: 'Nach SELECT stehen die gewünschten Spalten. Ein Stern (*) steht für alle Spalten.' },
        { view: 'from', title: 'Die Quelltabelle lesen', tab: 'FROM',
            summary: 'Nach FROM steht die Tabelle, aus der SQLite die Spalten liest.' },
        { view: 'where', title: 'Passende Datensätze auswählen', tab: 'WHERE',
            summary: 'WHERE lässt nur passende Zeilen durch. Mit AND müssen beide Bedingungen zutreffen, auch in Spalten außerhalb der Ausgabe.' },
        { view: 'challenge', title: 'Ein leichtes Tongerät finden', tab: 'SQL ausprobieren',
            summary: 'Finde Tongeräte bis einschließlich 250 g und gib nur ihre Namen aus.' },
    ] },
]
