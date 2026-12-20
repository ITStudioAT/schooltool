export const festivalColumns = [
    { key: 'id', type: 'INT', rule: 'PRIMARY KEY AUTO_INCREMENT',
        explanation: 'Ganze Zahl als eindeutiger Primärschlüssel. Ohne angegebene ID vergibt AUTO_INCREMENT beim Einfügen automatisch die nächste.' },
    { key: 'titel', type: 'VARCHAR(150)', explanation: 'Speichert Text mit bis zu 150 Zeichen, hier den Filmtitel.' },
    { key: 'produktionsland', type: 'CHAR(2)', explanation: 'Speichert Text mit fester Länge von zwei Zeichen, etwa AT für Österreich.' },
    { key: 'kurzbeschreibung', type: 'TEXT',
        explanation: 'Speichert bis zu 65.535 Bytes Text, etwa die Filmbeschreibung. Benötigen Zeichen mehrere Bytes, passen entsprechend weniger Zeichen hinein.' },
    { key: 'produktionsjahr', type: 'YEAR', explanation: 'Speichert eine vierstellige Jahreszahl wie 2025.' },
    { key: 'laufzeit_minuten', type: 'SMALLINT UNSIGNED',
        explanation: 'Speichert ganze Zahlen von 0 bis 65.535, etwa die Laufzeit in Minuten.' },
    { key: 'mindestalter', type: 'TINYINT UNSIGNED',
        explanation: 'Speichert kleine ganze Zahlen von 0 bis 255, etwa das Mindestalter.' },
    { key: 'dateigroesse_bytes', type: 'BIGINT UNSIGNED',
        explanation: 'Eine Filmdatei kann 5.120.000.000 Bytes groß sein. Dafür reicht INT in MySQL nicht aus. BIGINT bietet den nötigen Wertebereich. UNSIGNED erlaubt nur Werte ab 0.' },
    { key: 'einreichgebuehr_euro', type: 'DECIMAL(6,2)',
        explanation: 'Speichert die Gebühr exakt mit höchstens sechs Ziffern insgesamt, davon zwei Nachkommastellen.' },
    { key: 'spitzenpegel_dbfs', type: 'FLOAT',
        explanation: 'Für Messwerte mit Komma, etwa den gemessenen Tonpegel. Beim Speichern kann die Zahl leicht gerundet werden.' },
    { key: 'hat_untertitel', type: 'BOOLEAN', explanation: 'Steht für Ja oder Nein. Hier gilt 1 für Ja und 0 für Nein.' },
    { key: 'kategorie', type: "ENUM('Spielfilm', 'Dokumentarfilm', 'Animation')",
        explanation: 'Erlaubt einen Wert aus den vorgegebenen Kategorien in der Klammer.' },
    { key: 'vorfuehrdatum', type: 'DATE', explanation: 'Speichert ein Datum ohne Uhrzeit, hier den Tag der Vorführung.' },
    { key: 'vorfuehrbeginn', type: 'TIME', explanation: 'Speichert eine Uhrzeit oder Dauer. Hier gibt der Wert den Vorführbeginn an.' },
    { key: 'technikprobe_am', type: 'DATETIME',
        explanation: 'Speichert Datum und Uhrzeit ohne automatische Zeitzonenumrechnung, hier den Termin der Technikprobe.' },
    { key: 'eingereicht_am', type: 'TIMESTAMP',
        explanation: 'Speichert den Zeitpunkt der Einreichung. MySQL zeigt ihn in der eingestellten Zeitzone an.' },
    { key: 'untertitel_sprachen', type: 'JSON', explanation: 'Speichert eine Liste von Sprachcodes. ["de","en"] enthält zwei Einträge, einen für Deutsch und einen für Englisch.' },
    { key: 'vorschaubild', type: 'BLOB', explanation: 'Speichert den Inhalt der Bilddatei als Binärdaten. Beim Auslesen erhältst du die Bytes des Bildes.' },
]

export const films = [
    {
        id: 1, titel: 'Nach dem Gong', produktionsland: 'AT', kurzbeschreibung: 'Ein Klassenzimmer nach Schulschluss.',
        produktionsjahr: 2025, laufzeit_minuten: 12, mindestalter: 10, dateigroesse_bytes: 420000000,
        einreichgebuehr_euro: '2.50', spitzenpegel_dbfs: -2.8, hat_untertitel: 1, kategorie: 'Spielfilm',
        vorfuehrdatum: '2026-06-18', vorfuehrbeginn: '10:30:00', technikprobe_am: '2026-06-17 14:15:00',
        eingereicht_am: '2026-05-04 09:12:34', untertitel_sprachen: ['de', 'en'], vorschaubild: 'PNG-Bild · 24 KB',
    },
    {
        id: 2, titel: 'Spuren am Fluss', produktionsland: 'DE', kurzbeschreibung: 'Eine Klasse erkundet ihren Fluss.',
        produktionsjahr: 2026, laufzeit_minuten: 24, mindestalter: 8, dateigroesse_bytes: 5120000000,
        einreichgebuehr_euro: '0.00', spitzenpegel_dbfs: -4.1, hat_untertitel: 0, kategorie: 'Dokumentarfilm',
        vorfuehrdatum: null, vorfuehrbeginn: null, technikprobe_am: null,
        eingereicht_am: '2026-05-06 15:07:03', untertitel_sprachen: [], vorschaubild: 'JPEG-Bild · 38 KB',
    },
    {
        id: 3, titel: 'Papierplaneten', produktionsland: 'CH', kurzbeschreibung: 'Gefaltete Welten aus Altpapier.',
        produktionsjahr: 2024, laufzeit_minuten: 6, mindestalter: 6, dateigroesse_bytes: 185000000,
        einreichgebuehr_euro: '1.50', spitzenpegel_dbfs: -3.2, hat_untertitel: 1, kategorie: 'Animation',
        vorfuehrdatum: '2026-06-18', vorfuehrbeginn: '11:45:00', technikprobe_am: '2026-06-17 15:30:00',
        eingereicht_am: '2026-05-08 08:42:11', untertitel_sprachen: ['de'], vorschaubild: 'PNG-Bild · 19 KB',
    },
]

export const festivalFilms = films.map(film => Object.fromEntries(
    Object.entries(film).map(([field, value]) => [field, formatValue(value)]),
))

export const festivalSteps = [
    { view: 'festival-draft', title: 'Filme für ein Schulkino-Festival', tab: 'Einreichungen',
        summary: 'Jede Zeile enthält einen eingereichten Film. Beim Einfügen vergibt die Datenbank die id automatisch.' },
    { view: 'festival-schema', title: '18 Felder und ihre Datentypen', tab: 'Schema und Typen',
        summary: 'Das Schema legt fest, welche Werte in jede Spalte passen. Die Beispiele stammen aus dem Film „Nach dem Gong“.' },
    { view: 'festival-records', title: 'Die eingereichten Filme', tab: 'Befüllte Filmtabelle',
        summary: 'NULL kennzeichnet einen noch offenen Termin. Beim BLOB siehst du einen Hinweis auf die gespeicherte Bilddatei.' },
]

function formatValue(value) {
    if (value === null) return 'NULL'
    if (Array.isArray(value)) return JSON.stringify(value)
    return value
}
