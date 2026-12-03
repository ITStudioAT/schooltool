export const tableName = 'buch'

export const book = {
    title: 'Factfulness',
    subtitle: 'Wie wir lernen, die Welt so zu sehen, wie sie wirklich ist',
    authors: 'Hans Rosling mit Anna Rosling Rönnlund und Ola Rosling',
    publisher: 'Ullstein Taschenbuch',
    isbn: '9783548060415',
    year: '2019',
    edition: '1',
    language: 'Deutsch',
    pages: '400',
}

export const fields = [
    {
        name: 'titel', example: book.title, mysqlType: 'VARCHAR(255)',
        comment: 'Über den Titel kann man das Buch im Katalog suchen.',
        typeComment: 'VARCHAR(255) speichert Text mit bis zu 255 Zeichen.',
    },
    {
        name: 'untertitel', example: book.subtitle, mysqlType: 'VARCHAR(255)',
        comment: 'Der Untertitel verrät, worum es geht. Ein eigenes Feld hält den Haupttitel für die Suche kurz.',
        typeComment: 'VARCHAR(255) speichert Text mit bis zu 255 Zeichen.',
    },
    {
        name: 'hauptautor', example: 'Hans Rosling', mysqlType: 'VARCHAR(160)',
        comment: 'Mit dem Hauptautor als eigenem Feld können wir nach seinem Namen suchen und seine Bücher im Katalog zusammen anzeigen.',
        typeComment: 'VARCHAR(160) speichert Text mit bis zu 160 Zeichen.',
    },
    {
        name: 'isbn', example: book.isbn, mysqlType: 'CHAR(13)',
        comment: 'Die ISBN hilft, genau diese Taschenbuchausgabe im Buchhandel zu finden. Wir erfassen die 13 Ziffern ohne Bindestriche.',
        typeComment: 'CHAR(13) speichert Text mit einer festen Länge von 13 Zeichen.',
    },
    {
        name: 'verlag', example: book.publisher, mysqlType: 'VARCHAR(120)',
        comment: 'Der Verlag zeigt, wer diese Ausgabe herausgebracht hat. Eine andere Ausgabe kann bei einem anderen Verlag erscheinen.',
        typeComment: 'VARCHAR(120) speichert Text mit bis zu 120 Zeichen.',
    },
    {
        name: 'erscheinungsjahr', example: book.year, mysqlType: 'INT UNSIGNED',
        comment: 'Das Jahr zeigt, wann diese Ausgabe erschienen ist. Damit lässt sich der Bestand nach Erscheinungsjahr sortieren.',
        typeComment: 'INT UNSIGNED speichert ganze Zahlen von 0 bis 4.294.967.295.',
    },
    {
        name: 'auflage', example: book.edition, mysqlType: 'SMALLINT UNSIGNED',
        comment: 'Über die Auflage können wir zum Beispiel erkennen, ob zwei Bücher aus der ersten oder einer späteren Auflage stammen.',
        typeComment: 'SMALLINT UNSIGNED speichert ganze Zahlen von 0 bis 65.535.',
    },
    {
        name: 'sprache', example: book.language, mysqlType: 'VARCHAR(40)',
        comment: 'Die Sprache hilft, gezielt eine lesbare Ausgabe zu wählen. Factfulness gibt es auch im englischen Original.',
        typeComment: 'VARCHAR(40) speichert Text mit bis zu 40 Zeichen.',
    },
    {
        name: 'seitenzahl', example: book.pages, mysqlType: 'SMALLINT UNSIGNED',
        comment: 'Die Seitenzahl gibt eine Vorstellung vom Umfang dieser Ausgabe.',
        typeComment: 'SMALLINT UNSIGNED speichert ganze Zahlen von 0 bis 65.535.',
    },
    {
        name: 'genre', example: 'Sachbuch', mysqlType: 'VARCHAR(80)',
        comment: 'Das Genre hilft beim Stöbern. Wer Sachbücher sucht, kann den Katalog danach filtern.',
        typeComment: 'VARCHAR(80) speichert Text mit bis zu 80 Zeichen.',
    },
    {
        name: 'harter_einband', example: 'Nein', typeExample: 'Nein (0)', mysqlType: 'BOOLEAN',
        comment: 'Damit können wir Bücher mit hartem Einband im Katalog gezielt filtern. Diese Taschenbuchausgabe hat einen weichen Einband.',
        typeComment: 'BOOLEAN steht hier für Ja (1) oder Nein (0).',
        storageType: 'TINYINT(1)',
        storageComment: 'TINYINT(1) speichert eine Ganzzahl in einem Byte. Wir verwenden 0 für Nein und 1 für Ja.',
    },
    {
        name: 'regalstandort', example: 'Sachbücher · Regal B3', mysqlType: 'VARCHAR(80)', simulated: true,
        comment: 'Mit dem Regalstandort lässt sich genau dieses Exemplar in unserer Bibliothek finden.',
        typeComment: 'VARCHAR(80) speichert Text mit bis zu 80 Zeichen.',
    },
    {
        name: 'anschaffungsdatum', example: '16.09.2024', mysqlType: 'DATE', simulated: true,
        comment: 'Das Datum zeigt, seit wann das Exemplar zum Bestand gehört.',
        typeComment: 'DATE speichert ein Datum ohne Uhrzeit. MySQL zeigt es als JJJJ-MM-TT an.',
    },
    {
        name: 'anschaffungspreis', example: '16,50', mysqlType: 'DECIMAL(7,2)', simulated: true,
        comment: 'Der tatsächlich gezahlte Preis hilft, die Ausgaben der Bibliothek zusammenzurechnen.',
        typeComment: 'DECIMAL(7,2) speichert Dezimalzahlen exakt, mit bis zu fünf Stellen vor und zwei Stellen nach dem Komma.',
    },
]
export const idField = {
    name: 'id',
    example: '42',
    mysqlType: 'INT UNSIGNED',
    typeAttribute: 'AUTO_INCREMENT',
    simulated: true,
    typeComment: 'INT UNSIGNED speichert ganze Zahlen von 0 bis 4.294.967.295.',
}

export const completedFields = [idField, ...fields]
