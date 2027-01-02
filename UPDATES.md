# UPDATES

## 3.60.19

- Unter Unterricht → WebUntis lassen sich offene Einträge ab Schuljahresbeginn abrufen. Der ausgewählte Menüpunkt bleibt beim Neuladen erhalten. Falls eine Anmeldung nötig ist, erscheint ein separates Schooltool-Fenster, das nach dem Absenden schließt.
- Der Kursabgleich speichert die WebUntis-Status für Stoff und Abwesenheiten getrennt. Das WebUntis-Symbol steht in der Stoffzelle und neben der Anwesenheitszahl. Zukünftige und entfallene Termine bleiben ohne Symbol.
- Bei abweichendem Stoff stehen die Texte aus Schooltool und WebUntis nebeneinander. Die abweichende Textstelle wird markiert. Leerzeichen, Leerzeilen und Bindestriche innerhalb von Wörtern bleiben beim Vergleich außer Betracht.
- Die lokale Unterrichtssynchronisation berücksichtigt WebUntis-Prüfmarken als lokale Zusatzdaten. Das Schema der synchronisierten Unterrichts- und Anwesenheitsdaten wird weiterhin geprüft.

## 3.60.18

- „Neues herunterladen“ speichert offene Fehlzeiten aus WebUntis vor dem Outlook-Abruf. Die Karte zeigt den gerade laufenden Schritt des Hintergrundauftrags.
- Bestätigte Entschuldigungen wechseln zu den erledigten Fehlzeiten. Dort stehen Einlesezeitpunkt, WebUntis-Status und Elterninformation. Das Prüfdatum übernimmt nach bestätigter Aktualisierung den Startzeitpunkt des letzten Downloads.
- Outlook verwendet pro Postfach das vorhandene Browserprofil. Das Microsoft-Fenster öffnet sich erst, wenn eine Anmeldung tatsächlich erforderlich ist.

## 3.60.17

- Die Verwaltung zeigt den Abgleich offener Fehlzeiten mit archivierten WebUntis-Nachrichten und Eltern-E-Mails. Elternkontakte, erledigte Fehlzeiten, Nachrichten und E-Mails sind getrennt erreichbar.
- „Neues herunterladen“ speichert den Startzeitpunkt und prüft die Zugänge vor dem Abruf. „Abwesenheiten aktualisieren“ überträgt manuelle Entscheidungen mit Kategorie und optionalem Kurztext und liest den gespeicherten Stand zur Bestätigung erneut aus WebUntis.

## 3.60.16

- Die Stoffübertragung findet WebUntis-Stunden auch dann, wenn das Fachkürzel die Kursgruppe enthält, etwa DGB2 für DGB Gruppe 2.

## 3.60.15

- Klassenvorstände finden unter Verwaltung → WebUntis die Elternkontakte ihrer KV- und Unterrichtsklassen. In den KV-Klassen können sie Fehlzeiten bearbeiten und manuell erfasste Einträge löschen.
- Der lokale WebUntis-Abruf speichert offene Fehlzeiten und prüft den Posteingang auf neue Meldungen seit dem letzten erfolgreichen Abgleich. Bei Bedarf öffnet sich die neutrale WebUntis-Anmeldung.
- Der lokale Outlook-Pilot ruft die letzten fünf Betreffzeilen für bis zu drei Schulpostfächer ab. Die Postfächer verwenden getrennte Browserprofile und lassen sich parallel abrufen.
- Die Lizenzverwaltung zeigt Benutzer mit zugeordneter User-Lizenz samt Schule in einer eigenen Übersicht. Von dort aus lässt sich die Lizenzvergabe öffnen.
- In der Unterrichtstabelle stehen die Eintragskürzel unter den Angaben zur Schülerin oder zum Schüler.

## 3.60.14

- Sobald die WebUntis-Übertragung in der Warteschlange liegt, schließt Schooltool den Stoffdialog, sofern keine neueren ungespeicherten Bearbeitungen vorliegen. Die Erfolgsmeldung folgt nach der Bestätigung durch WebUntis. Auch Fehler der Hintergrundübertragung werden gemeldet.

## 3.60.13

- Nach bestätigter WebUntis-Übertragung schließt sich der Stoffdialog automatisch und Schooltool zeigt eine Erfolgsmeldung. Bei einem Fehler oder ungespeicherten Änderungen bleibt der Dialog geöffnet.
- Die CI-Tests berücksichtigen die aktuellen Lizenzzuordnungen und die englischen SEPP-Weiterleitungen. Der WebUntis-Browsertest hat mehr Zeit für das nachgeladene Lehrstofffeld.

## 3.60.12

- Die normale WebUntis-Anmeldung hat direkte Eingabefelder für Benutzername und Passwort. Eingaben erscheinen sofort, der Textcursor ist sichtbar und die Daten werden erst beim Anmelden verschlüsselt übertragen.

## 3.60.11

- Die WebUntis-Anmeldung lässt sich in einem eigenen, vergrößerbaren Fenster öffnen. Während Schooltool die Anmeldung prüft, bleibt das Ladesymbol im Stoffdialog sichtbar.

## 3.60.10

- Sicherheitsupdates für die YAML-Verarbeitung und die WebSocket-Bibliothek der Build- und Testumgebung.

## 3.60.9

- Sicherheitsupdates für die Bibliotheken zur Verarbeitung von Excel-Dateien und zur Passkey-Anmeldung.

## 3.60.8

- In der Unterrichtstabelle speichert „Speichern + Webuntis“ den Stoff in Schooltool und überträgt ihn anschließend ins WebUntis-Klassenbuch. Bei Bedarf öffnet sich die Anmeldung im Stoffdialog. Solange die Sitzung gültig ist, wird sie für weitere Übertragungen wiederverwendet.

## 3.60.7

- Die Lizenzverwaltung ordnet Schul- und Userlizenzen festen Schooltool-Modulen zu. Die Schulübersicht zeigt die Lizenzen und ihre Gültigkeit an einem Ort.
- Die Funktionsfreigaben unterscheiden je nach Funktion zwischen öffentlichen Zugängen und Verwaltungsbereichen. Für Verwaltungsbereiche lassen sich zusätzliche Rollen festlegen.
- In der Administration lassen sich zuletzt besuchte Bereiche schnell wieder öffnen.

## 3.60.6

- Die Lizenzverwaltung unterscheidet Schul- und Userlizenzen. Nutzerkonten können eine eigene Lizenz erhalten, auch wenn ihre Schule keine Lizenz hat. Neue Funktionen lassen sich gezielt für Pilotgruppen freigeben.
- Im Unterricht zeigt die Terminübersicht, welche Curriculumeinheiten bereits zugeordnet sind und bei welchen Terminen eine Zuordnung fehlt.
- Für das Anmeldetool gibt es in der lokalen Administration eine Synchronisierung mit Vorschau. Die Dokumentation zum Anmelde- und Unterrichtstool wurde erweitert.

## 3.60.5

- In der neuen Unterrichtsansicht bündelt die Schülerübersicht Leistungen, Anwesenheit und Notizen. In der Kurstabelle lassen sich Leistungsbalken sowie verfügbare E-Mail-Adressen und Geburtsdaten ein- oder ausblenden.
- Aktualisiert Livewire auf 4.4.14 und Predis auf 3.9.0, um bekannte Sicherheitslücken zu schließen.

## 3.60.4

- In der neuen Unterrichtsansicht sind Kursauswahl und Kursbereiche direkt erreichbar. Angaben zum Schuljahr und zum Semesterfortschritt lassen sich bei Bedarf aufklappen.
- Die Kursübersicht zeigt Unterrichtstermine kompakter an und weist auf offene Anwesenheiten und unvollständige vergangene Termine hin. Das Menü „Terminaktionen“ bündelt die verfügbaren Aktionen für die jeweilige Unterrichtseinheit.

## 3.60.3

- Aktualisiert `nette/utils` auf die Sicherheitsversion 4.1.7. Enthält auch die Stundenplan- und Curriculum-Änderungen aus 3.60.2.

## 3.60.2

- Ferientage der aktuellen Schule bleiben im Stundenplan grün, auch wenn eine Zweitschule eingeblendet ist. Das Stundenraster der aktuellen Schule bleibt erhalten und wird bei Bedarf um frühere oder spätere Termine ergänzt.
- Curriculum-Themen stehen untereinander, ohne breiter zu werden. Anhänge bieten bei verfügbarer Vorschau ein eigenes Symbol, und der Notizendialog lässt sich vergrößern.
- Curricula lassen sich über einen gemeinsamen Druckdialog als Word-Datei oder PDF herunterladen. Beide Formate zeigen rechts unten die aktuelle und die gesamte Seitenzahl.

## 3.60.1

- Aktualisiert die PHP-Bibliotheken `egulias/email-validator` auf 4.0.7 und `masterminds/html5` auf 2.13.1, um bekannte Sicherheitslücken zu schließen. Enthält auch die Änderungen aus 3.60.0.

## 3.60.0

- Im Unterricht lassen sich bereits verwendete Leistungskürzel umbenennen, ohne dass erfasste Bewertungen ihre Zuordnung verlieren.
- Im Kursdruck fasst „Alle Kurse“ die Leistungsübersichten der sichtbaren Kurse im ausgewählten Schuljahr in einem PDF zusammen.

## 3.59.9

- Die Grundeinstellungen im Unterricht sind neu angeordnet. Lehrkräfte können für die automatisch berechneten Kursnoten zwischen „Berechnung“ und „Berechnung neu“ wählen. Die Auswahl gilt pro Schulkonto; manuell eingetragene Noten bleiben unverändert.
- Aktualisiert `league/commonmark` auf die Sicherheitsversion 2.12.0. Die zusätzliche 24-Stunden-Wartefrist für Composer-Updates entfällt; der Sicherheitscheck bleibt aktiv.

## 3.59.8

- Unter Unterricht → Einstellungen → Einträge → Simulation lassen sich die bisherige und die neue Notenberechnung für einen Kurs vergleichen. Pro Person und Modell sind die Gesamtnote, die Punktequote und der Rechenweg sichtbar. Die Simulation speichert keine Noten.
- In „Berechnung neu“ verändert eine erfasste Prüfungsnote die Gesamtnote nach der Prüfungstabelle statt über ein Gewicht. Plus-/Minus-Anpassungen für Punkte-Leistungen werden in Prozentpunkten auf die erreichbare Höchstpunktzahl bezogen.

## 3.59.7

- Aktualisiert die PHP-Bibliothek `fruitcake/laravel-debugbar` auf die Sicherheitsversion 4.4.6. Dieser Patch enthält auch die Änderungen aus 3.59.6.

## 3.59.6

- Unter "Berechnung neu" lassen sich Teilnoten gruppieren und auf beiden Ebenen gewichten: innerhalb der Gruppe und für die Gesamtnote.
- Plus/Minus-Bewertungen können eine eigene Teilnote ergeben oder einer anderen Teilnote als Anpassung zugeordnet werden. Die Übersicht unter "Gesamtnote" zeigt die gespeicherte Zuordnung.

## 3.59.5

- Stellt die bisherige Schulauswahl und die bisherige Darstellung der Unterrichts-Anmeldung wieder her. Das neue Lichtglas-Design wird erst mit Version 4 öffentlich freigegeben.

## 3.59.4

- Unter „Berechnung neu“ lassen sich Punkte- und Plus/Minus-Leistungsarten zu getrennt gespeicherten Teilnoten-Entwürfen zusammenstellen. Die Teilnoten und ihre Leistungsarten erscheinen unter „Gesamtnote“; die bisherige Notenberechnung bleibt unverändert.
- Die Startseite und die Anmeldung im Design 2027 verwenden aufeinander abgestimmte Farben, Abstände und Karten.

## 3.59.3

- Korrigiert den automatisierten Startseitentest: Die neue Nachhilfe-Börse bleibt erlaubt, das alte Nachhilfetool bleibt entfernt.

## 3.59.2

- Aktualisiert die PHP-Bibliotheken `amphp/http-client` und `nesbot/carbon`, um bekannte Sicherheitsprobleme zu beheben. Dieser Patch enthält auch die Änderungen aus 3.59.1.

## 3.59.1

- Schulen können eine Nachhilfe-Börse aktivieren und dafür Betreuungspersonen festlegen. Schülerinnen und Schüler können Angebote einstellen, Kontakt anfragen und nach Annahme privat schreiben.
- Die Nachhilfe-Börse ist über die Schulauswahl und den Schülerbereich erreichbar. Nach der Anmeldung öffnet sich das zuvor ausgewählte Nachhilfe-Angebot wieder.
- Der Datenbank-Skill-Check ergänzt die Aufgabe zu Kunden um Tabellenentwürfe für Artikel, Speisen und Beschwerden.
- Im Materialkalender genügt für den Stundenplan einer bestätigten Hopp-Verknüpfung bei Bedarf eine erneute Anmeldung mit dem aktuellen Konto.

## 3.59.0

- Unter „Berechnung neu“ lassen sich Gruppen aus Leistungsarten bilden, bearbeiten und auflösen. Für Gruppen mit Standardnoten können die Untergrenzen für die Noten 1 bis 4 festgelegt werden.
- Die Startseite des Unterrichtslabors hebt neue Inhalte hervor. Das Datenbank-Labor bietet einen „BASIC / Skill Check“. In der SQL-Werkstatt lassen sich die Datensätze einer Tabelle seitenweise durchblättern.
- Das Raspberry-Pi-Projekt „Button & LED“ enthält eine interaktive Schritt-für-Schritt-Anleitung für die Verkabelung sowie ein PDF zum Herunterladen.
- Die Startseite bietet eine Suche nach Schulnamen oder Kürzel. Bei genau einem Treffer lässt sich die Schule mit der Eingabetaste auswählen.

## 3.58.37

- Aktualisiert die Redis-Bibliothek Predis auf die Sicherheitsversion 3.8.2. Dieser Patch enthält auch die Änderungen aus 3.58.36.

## 3.58.36

- Unter „Berechnung neu“ lassen sich einzelne Leistungsarten direkt für die Gesamtnote auswählen. Gruppen sind optional. Bewertungskürzel können frei mit Werten von −2 bis +2 kombiniert werden.
- Die Einstellungen für eigene freie Tage wurden übersichtlicher gestaltet.
- Im Datenbank-Labor gibt es eigene Merkblätter für Beziehungen und `JOIN`. Das Merkblatt zu Selektionsabfragen wurde überarbeitet.
- In der SQL-Werkstätte lassen sich Felder löschen und Beispieldaten mit Vorschau erzeugen. Gespeicherte Abfragen stehen direkt unter den Tabellen und lassen sich in den SQL-Editor laden, ohne sie auszuführen.

## 3.58.35

- Das Raspberry-Pi-Labor ergänzt die Projekte „Blink“ und „Button & LED“. Interaktive Schaltbilder zeigen die GPIO-Pins, den Anschluss einer externen LED und die Kontakte des Drucktasters.
- „Erste Schritte“ und „Projekt Blink“ stehen als PDF zur Verfügung. Die neuen Erklärungen lassen sich einzeln als Unterrichtsmaterial teilen und über Gastlinks öffnen.

## 3.58.34

- Die Erklärungen enthalten einen Einstieg in den Raspberry Pi Pico 2: Thonny und MicroPython einrichten, erste Befehle ausprobieren und die eingebaute LED steuern. Die Erklärung lässt sich als Unterrichtsmaterial teilen.
- Unter „Datenbanken“ sind das Datenbank-Labor und die SQL-Werkstätte getrennt auswählbar. In der Werkstätte lässt sich eine leere SQLite-Datenbank anlegen oder eine bestehende Datei importieren.
- Der Fragenpool für Netzwerktests zeigt Gerätefragen und zusätzliche Fragen gemeinsam. Die Bearbeitungsrechte bleiben unverändert.

## 3.58.33

- Das Datenbank-Labor erklärt Beziehungen in beiden Richtungen anhand konkreter Buchzeilen: Von einem Buch zum Genre und vom Genre zu allen passenden Büchern.
- Die Grundlagen haben ein überarbeitetes PDF-Merkblatt. Für Tabellenentwurf, Datentypen und Selektionsabfragen gibt es eigene PDF-Merkblätter zum Herunterladen.

## 3.58.32

- Aktualisiert die von Passkeys verwendete Zertifikatsbibliothek auf die Sicherheitsversion 1.6.5. Dieser Patch enthält auch die Änderungen aus 3.58.31.

## 3.58.31

- Aktualisiert die Tabellenbibliothek OpenSpout auf die Sicherheitsversion 5.16.1. Dieser Patch enthält auch die Änderungen aus 3.58.30.

## 3.58.30

- Das Datenbank-Labor erklärt Tabellenentwurf, Datentypen, Abfragen und Beziehungen durchgehend am selben Bücherbestand. Das PDF-Merkblatt verwendet dasselbe Beispiel.
- Bei `WHERE` lassen sich Genre, Seitenzahl, Vergleichsoperator, `AND` oder `OR` sowie die Ausgabespalten wählen. Passende Zeilen sind deutlich markiert. Ein Vergleich zeigt, wie eine eigene Genre-Tabelle doppelt gespeicherte Angaben vermeidet.
- Die URL merkt sich Lernschritt, Fokusmodus und Schüleransicht. Nach dem Neuladen öffnet sich die zuletzt gewählte Ansicht wieder. Auf großen Bildschirmen stehen Erklärung und Beispiel in weiteren Kapiteln nebeneinander.

## 3.58.29

- Das Datenbank-Labor in Admin V4 hat einen Fokusmodus, der den Browserbereich für die Erklärung nutzt und die Schooltool-Menüs ausblendet. Beim Beenden bleibt der aktuelle Lernschritt erhalten.
- Die Datenbank-Grundlagen zeigen Erklärung und Beispieltabelle auf breiten Flächen nebeneinander. Eine Pfeilskizze erklärt Beziehungen zwischen Tabellen; alle vier Grundlagen-Schritte gibt es auch als PDF-Merkblatt.

## 3.58.28

- Aktualisiert Axios auf 1.23.0 und es-toolkit auf 1.54.0. Dieser Sicherheitspatch enthält die Änderungen aus 3.58.26 und 3.58.27.

## 3.58.27

- Aktualisiert die Markdown-Bibliothek CommonMark auf die Sicherheitsversion 2.11.1. Dieser Patch enthält die Änderungen aus 3.58.26.

## 3.58.26

- Die Schulauswahl öffnet mit „stay.tuned“ in grüner Lichtglas-Gestaltung. Das Schooltool-Zeichen sitzt in einem SVG-Motiv mit kurzer Bewegung, die bei reduzierter Bewegung entfällt.
- Die lokale Vorschau der Admin-Anmeldung bietet Original, Fokus, 2027 und 2028 zur Auswahl. Beim Wechsel bleiben die Eingaben im Formular erhalten.

## 3.58.25

- Die lokale Vorschau der Admin-Anmeldung verwendet das V4-Design. Eingegebene E-Mail-Adressen erscheinen in dunkler Schrift auf hellem Grund.

## 3.58.24

- In der V4-Unterrichtsübersicht lassen sich mehrere verknüpfte Hopp-Schulen gleichzeitig einblenden. Die Auswahl wird pro Konto im Browser gespeichert. Ein Klick auf eine Unterrichtsstunde wechselt zur zugehörigen Schule und öffnet den Kurs auch dann, wenn der Kontowechsel eine Anmeldung erfordert.
- Die Curricula-Übersicht in V4 zeigt Titel und Status in kompakten Karten. Bearbeiten und Löschen stehen im Kartenmenü. Die Themenübersicht nutzt auf breiten Flächen zwei Spalten.
- Themen und Einheiten lassen sich über Ziehgriffe umordnen. Einheitenkarten zeigen Anhangszahl und Leistungsfeststellung. Gespeicherte Notizen sind per Hover und Tastaturfokus auf der Notizenschaltfläche sichtbar.

## 3.58.23

- Unterricht und Zusatzdienste aus dem zugeschalteten Hopp-Konto haben einen geraden Farbstreifen am linken Kartenrand. Dieser Patch enthält die Änderungen aus 3.58.22.

## 3.58.22

- In der V4-Unterrichtsübersicht lässt sich der eigene Stundenplan des Abendgymnasiums einblenden. Die Auswahl wird pro Benutzerkonto gespeichert. Unterricht und Zusatzdienste beider Schulen stehen mit Schulkennzeichnung auf derselben Zeitachse.
- Aufeinanderfolgende Stunden bilden gemeinsame Blöcke. Zeitgleiche Termine stehen nebeneinander. An entfallenen Unterrichtstagen zeigen auch die Zusatzdienste der jeweiligen Schule „Entfallen“.
- Im Materialkalender öffnet die Kalenderansicht nach einer Terminverschiebung den neuen Terminzeitraum. To-dos haben gerade Kartenränder und die Aktion „Als erledigt markieren“ ist klar beschriftet.

## 3.58.21

- Der Materialkalender startet in der aktuellen Woche. Termine lassen sich direkt am gewünschten Tag anlegen, mit einer Endzeit ergänzen, als erledigt markieren und wieder öffnen.
- Der Kalender zeigt Unterricht und Sondertermine aus berechtigten Hopp-Konten in den Stundenplanfarben. Aufeinanderfolgende Stunden desselben Kurses erscheinen als Block. Die Anzeige lässt sich für Woche und Monat getrennt speichern.
- Bei der Hopp-Verknüpfung kann das Ausgangskonto direkt im Profil bestätigt werden. Hopp berücksichtigt dabei das für das Konto eingerichtete Anmeldeverfahren.
- Die lokale Unterrichtssynchronisation erkennt kompatible zusätzliche Benutzerspalten automatisch und bewahrt lokale Anzeigeeinstellungen.

## 3.58.20

- Die aktivierte Admin-Ansicht V4 steht ausschließlich Superadmins zur Verfügung. Andere Konten erhalten die klassische Admin-Ansicht.

## 3.58.19

- Aktualisiert die JMESPath-Bibliothek auf die sicherheitsbereinigte Version 2.9.4. Dieser Patch enthält auch die Änderungen aus 3.58.18.

## 3.58.18

- Die fünf V4-Farbschemata sind im gesamten Kopfbereich deutlicher sichtbar. Die Startseite und die Navigation erhalten kräftigere Farbakzente.
- Die Restaurantverwaltung verwendet das V4-Design in der Übersicht, auf den Unterseiten, in den Einstellungen und im Menüplan-Editor.
- Die Materialverwaltung ist unter „Materialien“ erreichbar und übernimmt die Einstellungen aus der bisherigen Verwaltung. In der Terminansicht zeigen To-dos ihre Priorität und ihren Erledigt-Status deutlicher.
- Im Datenbank-Labor sitzt das Schritte-Menü über der Erklärung. Kapitel und Schritte können in V4 animiert wechseln. Zusätzliche JOIN-Beispiele zeigen, wie sich Produkt- und Kategorietabellen verbinden lassen.

## 3.58.17

- Der Stundenplan in der Unterrichtsübersicht nutzt auch ohne V4 die gesamte verfügbare Breite. So passen alle Wochentage ohne horizontales Scrollen auf ausreichend breite Bildschirme.

## 3.58.16

- Die Terminübersicht zeigt Stoff und zugeordnete Arbeiten, Spiele und Curriculum-Einheiten je Termin. Semesterzähler markieren abgeschlossene Unterrichtseinheiten grün und bevorstehende rot.
- Schüler:innen-Karten gliedern Name, Aktionen, Kontaktdaten und Leistungen in eigene Bereiche.
- Das Curriculum-Detail öffnet zuerst die Themenliste. Die Einheiten erscheinen als Karten mit Dateinamen und Materialangaben. Ihre Reihenfolge lässt sich per Drag-and-drop ändern und speichern.
- Anhänge und Notizen zum Curriculum öffnen sich bei Bedarf. Der Anhangsdialog unterstützt mehrere Dateien und verschiedene Dateiformate.

## 3.58.15

- In der V4-Unterrichtstabelle öffnen Arbeiten und Spiele eine Terminübersicht mit der passenden Hinzufügen-Aktion. Datumsspalten rasten bündig ein, passen sich längeren Wörtern an und zeigen „Entfallen“ an der Stelle der Anwesenheitszahl.
- Schülerkarten beginnen pro Zeile auf gleicher Höhe. Unter „Eintrag hinzufügen“ sind der bisherige Eintrag sowie Kommentar, Erinnerung, Star und Besondere Informationen erreichbar.
- Der Schülerdialog bietet datumsfreie Einträge. Der Arbeitsdialog gibt dem Titel mehr Platz und zeigt seine Aktionen bei Bedarf in einer weiteren Zeile. Für berechtigte Superadmins ist das Kontowechsel-Symbol wieder sichtbar.
- Die Terminliste für Schüler:innen zeigt beim Öffnen vergangene und heutige Termine.
- Das Datenbank-Labor erklärt den Tabellenentwurf, Feldnamen und Beziehungen mit zusätzlichen Beispielen.

## 3.58.14

- Eintragskürzel können bis zu fünf Zeichen lang sein.
- Das Datenbank-Labor rechnet bei Textdatentypen mit einem Byte pro Zeichen und zeigt den zusätzlichen Speicherbedarf für die Längenangabe.

## 3.58.13

- Das Datenbank-Labor erklärt MySQL-Datentypen samt passenden Einsatzfällen, SQL-Beispielen und Speicherbedarf pro Wert.
- Freigaben zeigen nur die geöffnete Kategorie oder Erklärung. „Schüleransicht testen“ ist auch im Datenbank-Labor und in der SQL-Werkstatt verfügbar.
- Bei der Unterrichtssynchronisation bleiben Gastlinks auf ihrer jeweiligen Installation erhalten.

## 3.58.12

- Lehrkräfte können einzelne interaktive Erklärungen oder ganze Module einem Kurstermin zuweisen. Ein befristeter, widerrufbarer Gastlink erlaubt das Ausprobieren ohne Anmeldung.
- Unter Unterricht, Einstellungen und Einträge zeigt eine kompakte Liste Kürzel, Eintrag, Eigenschaften und Aktionen.
- In der SQL-Werkstatt steht „Datenbank auswählen“ oberhalb der Tabellen.

## 3.58.11

- Die SQL-Werkstatt verwendet eine gemeinsame Datensatzmaske zum Anlegen und Bearbeiten. Auch die Tabellenstruktur lässt sich direkt bearbeiten.
- Das Datenbank-Labor erklärt die Ausgabespalten einer Abfrage in einem eigenen Schritt.
- Der Stundenplan bietet mehr Platz für Terminangaben. Der nächste Unterrichtstag ist am Spaltenkopf markiert.

## 3.58.10

- Die Versionsanzeige entspricht wieder dem veröffentlichten Stand der Datenbank-Werkstatt.

## 3.58.9

- Unter Unterricht Tools öffnet „Selbst ausprobieren“ die Datenbank-Werkstatt. Tabellen, Datensätze und SQLite-Abfragen lassen sich im Browser bearbeiten. Die Datenbank bleibt im Browser gespeichert und kann als Datei exportiert und importiert werden.
- Lehrkräfte können die Datenbank-Werkstatt als Kursmaterial bereitstellen. Lernende öffnen dort ihre eigene Arbeitsdatenbank.

## 3.58.8

- Die Sicherungsprüfungen kontrollieren wiederhergestellte Bewertungs-PDFs und Versandprotokolle sowie den Zugriffsschutz zwischen Schulen.

## 3.58.7

- Die automatisierte Prüfung des Leistungsdrucks kontrolliert den gerenderten Bericht mit Semester, Eintrag und Bewertung.

## 3.58.6

- Die System-Log-Tests prüfen Verzeichnisse und symbolische Links mit eigenen Testdateinamen.

## 3.58.5

- Persönliche Unterrichtssicherungen wechseln bei großen Anhängen abhängig vom Datenbanklimit auf das Streaming-Archiv.
- Die automatischen Prüfungen verwenden den aktuellen Titel der Unterrichtsübersicht und die aktuelle Schnittstelle zum Löschen von Logdateien.

## 3.58.4

- Ausgeblendete Arbeiten bleiben auch in Schülerzellen, weiteren Unterrichtsansichten und PDF-Exporten verborgen.
- Die Unterrichtstabelle und der Leistungsdruck zeigen mehr Details. Die Schülerliste bündelt Kontaktdaten und Aktionen.
- Große persönliche Unterrichtssicherungen werden verschlüsselt in Blöcken verarbeitet. Die Wiederherstellungsprüfung erkennt eindeutig zuordenbare veraltete Kursgruppen-Verweise.

## 3.58.3

- Unter Unterricht → Anzeige lassen sich die Tabellenzeilen „Arbeiten“ und „Spiele“ unabhängig für das eigene Konto ein- und ausblenden.
- Termine, Arbeiten, Listen und Druck sind im V4-Kursdetail kompakter angeordnet. Die Druckkarten stehen auf großen Bildschirmen auf gleicher Höhe und auf schmalen Bildschirmen untereinander.
- Superadmins können einzelne System-Logdateien nach Bestätigung aus der Log-Ansicht löschen.
- Persönliche Unterrichtssicherungen berücksichtigen Anhänge aus der Synchronisierung und aus wiederhergestellten Schulsicherungen.
- Das Datenbank-Labor bietet zusätzliche Übungen mit einer Filmdatenbank.

## 3.58.2

- Das Datenbank-Labor erklärt Grundlagen, Tabellenentwurf und Selektionsabfragen anhand eines Geräteverleihs. Die Übungen zeigen unter anderem Datensätze, Datentypen sowie Primär- und Fremdschlüssel.
- Das Datenbank-Labor richtet seine Animationen nach der Systemeinstellung für reduzierte Bewegung.
- Der Aufgaben-Simulator wurde aus Unterricht Tools entfernt. Der bisherige Link führt zu „Multiple Choice“. Die gemeinsamen Unterrichtsfunktionen können vorhandene Simulationsnachweise weiterhin anzeigen.

## 3.58.1

- Die Versionsanzeige entspricht wieder dem veröffentlichten Stand.
- Die CI setzt die Abdeckungsberichte der PHP-Tests auch mit dem neuen PHPUnit-Format zusammen.

## 3.58.0

- Anmeldetool, ABA, Nachhilfe, Spiele und alle Bereiche von Unterricht Tools verwenden bei aktivierter Admin-Ansicht V4 den gemeinsamen Modulrahmen. Die klassische Ansicht bleibt auswählbar.
- Im Unterricht liegt „Anzeige“ neben „Einstellungen“. Die Liste eigener und allgemeiner freier Tage ist auf breiten und schmalen Ansichten besser lesbar.
- Nach einer Benutzerübernahme führt „Zurück“ wieder zum ursprünglichen Konto. Bei abgelaufener Anmeldung öffnet Schooltool den Einstieg für den jeweiligen Bereich.
- Die SEPP-Nutzungsstatistik zeigt eine Zusammenfassung sowie Details je Person und Aktion. Der V3-Test erklärt fehlende Kursresultate und verlinkt direkt zur Datenaktualisierung.
- Im Datenbank-Labor lassen sich Datentypen, Primärschlüssel und Klickfragen üben. Die Matura-Planung speichert die Sitzplatzzuordnung und berücksichtigt die zusätzlichen Angaben zur Belegung.
- Die Unterrichtsdatensicherung und Wiederherstellung zeigen die verfügbaren Bereiche und Nachweise übersichtlicher.
- Laravel, Vue, Vuetify, Vite, die Testwerkzeuge und die dazugehörigen Programmierskills sind aktualisiert.

## 3.57.18

- Das Datenbank-Labor erklärt Tabellenentwurf und Selektionsabfragen Schritt für Schritt mit einer animierten Lerntafel und einer SQL-Übung mit Beispieldaten.
- Die Matura-Planung erweitert Tischordnung, Raumvorschau und Platzzuordnung. Räume und Toiletten lassen sich Bereichen zuordnen. Schulen können ihre Stundenzeiten hinterlegen.
- In SEPP V4 sind die Navigation und die Verwaltung freier Zeiten überarbeitet. Stundenplan und PDF-Ausgabe berücksichtigen die A/B-Wochen konsistent.
- Der V4-Ansichtswechsel ist am Unterrichtstermin wieder verfügbar. Schalter im Unterricht und die Mahnungsauswertung sind dezenter gestaltet.

## 3.57.17

- In der Matura-Tischordnung lassen sich belegbare Plätze einzeln auswählen und bis zur offiziellen Maximalbelegung mitzählen.
- Tische setzen, Tische entfernen und belegbare Plätze markieren bleiben bis zum Ausschalten des jeweiligen Werkzeugs aktiv.
- Im Restaurant bestätigen berechtigte Konten eine Kennwortänderung per E-Mail-Code ohne Eingabe des bisherigen Kennworts.

## 3.57.16

- Berechtigte Restaurant-Konten mit zusätzlicher Verwaltungsrolle können bei ausgeschalteter Zwei-Faktor-Anmeldung einen Code an die eigene E-Mail-Adresse anfordern.
- Die E-Mail-Adresse im Restaurant-Anmeldedialog ist besser lesbar.

## 3.57.15

- Matura-Räume mit Tischen ausstatten
- SEPP-Übersicht: Design-Anpassung

## 3.57.14

- Das Admin-Profil übernimmt in Version 4 die gemeinsame Kopfzeile, Farbpalette und Seitennavigation. Die Profildaten sind kompakt zusammengefasst.
- In beiden Schülerportalen und im Admin-Profil ohne aktive Zwei-Faktor-Anmeldung bestätigt ein E-Mail-Code die Kennwortänderung.
- Bestehende Admin-Konten ohne aktive Zwei-Faktor-Anmeldung können sich bei vergessenem Kennwort mit einem E-Mail-Code anmelden.
- Neue Kennwörter müssen mindestens acht Zeichen lang sein. Die Prüfung auf bekannte unsichere Kennwörter wurde erweitert.

## 3.57.13

- In SEPP V4 sind Unterrichtsangebote und Termine im Auswahldialog klarer gegliedert. Auch lange Vorschauen lassen sich am Fensterrand bis zum letzten Termin scrollen.
- Auch im manuellen SEPP-V4-Stundenplan schaltet „Alle Stunden anzeigen“ zwischen dem vollen Raster und der kompakten Ansicht um.

## 3.57.12

- Die Versionsanzeige entspricht dem veröffentlichten Stand. Der Patch enthält die SEPP-V4-Stundenplanänderungen und das Sicherheitsupdate aus 3.57.11.

## 3.57.11

- In SEPP V4 zeigen freie Stundenplanfelder die gesamte Dauer zusammenhängender Unterrichtsblöcke.
- Ein Klick auf ein freies Feld öffnet die passenden Angebote. Der gewählte Unterricht wird mit allen Einheiten in den Planungsentwurf übernommen und kann dort wieder entfernt werden.
- In berechneten SEPP-V4-Stundenplänen blendet „Alle Stunden anzeigen“ auch unbelegte Zeiten aus dem Stundenraster ein.
- Sicherheitsupdate für Guzzle und die dafür erforderliche PSR-7-Version.

## 3.57.10

- In SEPP V4 wählt „Ein-Klick Klassenunterricht“ die passenden Unterrichte der hinterlegten Klasse im aktuellen Schulhalbjahr.
- Leere Stundenplanfelder zeigen passende Angebote ohne Terminüberschneidung an.
- Superadmins und TT-Admins legen unter „Wochen“ die A- oder B-Zuordnung für die erste Schulwoche fest.
- Vite wurde auf die Sicherheitsversion 7.3.8 aktualisiert.

## 3.57.9

- Die Versionsanzeige entspricht wieder dem veröffentlichten Stand. Die Änderungen aus 3.57.8 sind enthalten.

## 3.57.8

- Unter „Auswertungen → Mahnungen“ startet die Prüfung per Schaltfläche und zeigt den Fortschritt je Kurs. Erfasste Mahnungen bleiben auch bei verbesserter Note sichtbar und sind unter dem Namen mit „GEMAHNT“ gekennzeichnet.
- Der kopierte Mahnungsauftrag bündelt die Hinweise pro Klassenvorstand in einer Sammelmail.
- Die SEPP-V4-Kachel lässt sich in den Moduleinstellungen ein- und ausblenden. Unter „Freie Zeiten“ pflegen Sie die Verfügbarkeit für die Berechnung und die manuelle Platzierung im Stundenplan.
- Im V4-Raumdialog unter „Helpers → Matura“ kann je Raum eine maximale Belegung hinterlegt werden.
- Sicherheitsupdates für PHP- und JavaScript-Abhängigkeiten.

## 3.57.7

- Die Versionsanzeige entspricht wieder dem veröffentlichten Stand. Die Frühwarnungsänderung aus 3.57.6 ist enthalten.

## 3.57.6

- Mahnungen, Leistungsabfälle und Nichtbeurteilungen lassen sich direkt aus der Unterrichtsstunde erfassen. Schooltool übernimmt das Datum der ausgewählten Stunde und zeigt die gespeicherte Frühwarnung beim Namen an. Bei Schüler:innen ohne Frühwarnung entfällt die zusätzliche Schaltfläche in der Namensspalte.

## 3.57.5

- Auf der dafür freigeschalteten lokalen Windows-Testinstallation können Superadmins die Unterrichtssynchronisation mit „Jetzt lokal synchronisieren“ starten. Schooltool liest den LIVE-Stand, prüft Konflikte und sichert die lokalen Daten vor der Übernahme. Fehlende Unterrichtsdateien werden wiederhergestellt, wenn eine Kopie mit passender Prüfsumme vorliegt.

## 3.57.4

- Die Frühwarnungsanzeige in der Schülerzeile wird mit einer Sicherheitsaktualisierung für die PHP-Konfiguration ausgeliefert.

## 3.57.3

- Mahnungen, Leistungsabfälle und Nichtbeurteilungen erscheinen in der Schülerzeile der Kurstabelle. Beim Überfahren des Namens sehen Sie auch frühere Warnungen mit ihrem jeweiligen Datum, die neueste zuerst.

## 3.57.2

- Die Mahnungsübersicht zeigt die erreichten Prozentwerte, Einzelleistungen und Noten. Die Zusatzzeile zum Abstand zur positiven Note entfällt.

## 3.57.1

### Restaurant

- Für die Abrechnung können Sie einen Zeitraum mit „Datum von“ und „Datum bis“ wählen. Beide Tage zählen mit. Offene Teile einer Kalenderwoche lassen sich einzeln abrechnen. Die Auswahl mehrerer Kalenderwochen mit Abstand bleibt möglich.
- Bei offenen Restaurant-Anmeldungen steht das Anfragedatum unter der E-Mail-Adresse. Fehlt bei einer früheren Anfrage das Datum, erscheint „Anfragedatum unbekannt“.

### Unterricht

- Unter „Auswertungen → Mahnungen“ sehen Sie die Leistungen und Prozentwerte sowie den berechneten Notenwert, die voraussichtliche und die eingetragene Note. Kurse ohne passende Einträge werden ausgeblendet. Nach der Vorschau können Sie ausgewählte Mahnungen gemeinsam eintragen und den zugehörigen Auftrag kopieren.

## 3.57.0

- Für bestehende und neue Konten genügt bei der regulären Anmeldung ein Faktor. Im Profil können Sie die Anmeldeabfrage für einen zweiten Faktor persönlich einschalten. Gespeicherte Authenticator-Apps, Passkeys und Wiederherstellungscodes bleiben erhalten.
- Beim Schul- und Kontowechsel gilt die persönliche Anmeldewahl. Der Schnellwechsel setzt bestätigte Kontoverknüpfungen voraus. Eine gekennzeichnete Kontoübernahme verlangt weiterhin die Berechtigung und eine aktuelle Bestätigung des eigenen Kontos.
- Dropbox Quick Import erkennt das verbundene Konto an der Dropbox-Konto-ID. Bei einem anderen Konto bleiben Verbindung und Importordner erhalten, auch wenn die E-Mail-Adresse übereinstimmt. Eine geänderte E-Mail-Adresse desselben Kontos unterbricht die Verknüpfung nicht. Die Verbindung kann ausdrücklich entfernt werden.

## 3.56.54

- Die Sicherheitsupdates für amphp/websocket 2.0.5 und Laravel Pulse 1.12.0 beheben die beim Deployment gemeldeten Schwachstellen.
- Der Patch enthält die Frühwarnungsübersicht, die Änderungen an der Unterrichtssynchronisation und die Absicherung des App-Starts aus 3.56.53.

## 3.56.53

- Die Unterrichtsverwaltung erhält eine Übersicht für Frühwarnungen.
- Die lokale Unterrichtssynchronisation lädt große Exporte zuverlässiger und schützt vor Änderungen zwischen Vorschau und Übernahme.
- Die Startseite meldet Ladefehler auch dann, wenn das Frontend bereits teilweise gestartet ist.

## 3.56.52

- Die Versionsanzeige entspricht wieder dem veröffentlichten Stand. Der Patch enthält die korrigierte Belegzuordnung aus 3.56.51.

## 3.56.51

- Frühwarnungen erkennen Sokrates- und edu.FLOW-Belege aus demselben Kurs auch bei bis zu sieben Tagen Datumsabweichung, sofern die Zuordnung eindeutig ist. Bei unklarer Zuordnung zeigt die Karte das Belegdatum und „Zuordnung offen“.

## 3.56.50

- Livewire auf 4.4.12 aktualisiert, um eine Schwachstelle in der Zugriffskontrolle zu beheben. Der Patch enthält auch die Änderungen aus 3.56.49.

## 3.56.49

- Frühwarnungen stehen direkt beim Namen. In der Kurstabelle genügt eine anklickbare Zeile. Die Schülerübersicht zeigt die getrennten Nachweise für Sokrates und edu.FLOW.
- Die KI-Kopieraufträge nennen die verfügbaren Namen und E-Mail-Adressen. Beide Eltern erhalten die Mitteilung zur Kenntnisnahme. Schüler:innen und alle Klassenvorstände der Klasse sind als Kopie vorgesehen.
- Die lokale Unterrichtssynchronisation überträgt das Exportprogramm über die SSH-Standardeingabe. Damit funktioniert die Vorschau auch, wenn das Programm die Längengrenze der Windows-Kommandozeile überschreitet.

## 3.56.48

- Beim Releasewechsel bleiben Frontend-Dateien der vorherigen Version für bereits geöffnete Seiten verfügbar. Wenn Schooltool eine Seite trotzdem nicht laden kann, erscheint ein Hinweis mit einem Link zum Neuladen.

## 3.56.47

- Bestehende Konten der Schul-, Super-, Unterrichts-, Materialien- und Schülerstundenplan-Administration ohne eingerichteten Authenticator können sich vorübergehend mit ihrem Kennwort in der Verwaltung anmelden. Bereits eingerichtete Faktoren und zusätzliche Bestätigungen für sensible Aktionen werden weiterhin verlangt.
- Gespeicherte Schülerabgaben lassen sich nach Ende der Freigabe wieder über „Abgabeweg verwalten“ herunterladen.
- Predis auf 3.8.1 aktualisiert, um eine Schwachstelle bei der Verarbeitung von Redis-Antworten zu beheben.

## 3.56.46

- Anmeldetool- und Restaurant-Administrationskonten können sich mit ihrem Kennwort in der Verwaltung anmelden, wenn das Konto keinen eingerichteten zweiten Faktor und keine weitere Rolle mit Authenticator-Pflicht hat.

## 3.56.45

- Die Versionsanzeige in Schooltool entspricht wieder dem veröffentlichten Stand.

## 3.56.44

- Beide KI-Kopieraufträge für Frühwarnungen verlangen die Information der betroffenen Schüler:innen. Am Christian-Doppler-Gymnasium müssen auch beide festgelegten schulischen Infoempfänger in der edu.FLOW-Vorschau erscheinen.
- Nach freigegebenem und geprüftem edu.FLOW-Versand sieht der KI-Auftrag eine separate Versandbestätigung vor. Sie ist neben dem Sokrates-Original unter „Zugehörige Dateien → Frühwarnungen“ abrufbar.

## 3.56.43

- „KI-Auftrag kopieren“ ergänzt nach bestätigter Sokrates-Erfassung und geprüfter PDF-Ablage einen edu.FLOW-Entwurf mit Original-PDF, Kenntnisnahme und Vorschau zur Versandfreigabe.

## 3.56.42

- Lehrkräfte können Sokrates-Originale unter „Zugehörige Dateien → Frühwarnungen“ mit ihrer laufenden Anmeldung direkt öffnen und herunterladen.

## 3.56.41

- Sokrates-Originale unter „Zugehörige Dateien → Frühwarnungen“ öffnen direkt in einer PDF-Vorschau. Wenn die Datei nicht abrufbar ist, zeigt der Dialog eine Meldung und bleibt geöffnet.

## 3.56.40

- Mahnungs- und Frühwarnungs-PDFs aus der Kurstabelle verwenden beim Öffnen die laufende Lehrkraft-Anmeldung. Die bisherigen Links funktionieren auch aus einem bereits geöffneten Tab.

## 3.56.39

- Lehrkräfte können die für sie freigegebenen Dateien aus der Schülerkarte direkt mit ihrer laufenden Anmeldung herunterladen.

## 3.56.38

- Sicherheitsupdate für den HTML-Parser der PDF-Erzeugung. Dieser Patch enthält auch die Änderungen aus 3.56.37.

## 3.56.37

- Multiple Choice nutzt im neuen Admin-Design den gemeinsamen Kopf und ein responsives Raster für Fragenkataloge.
- Superadmins können Version 4 im Admin-Kopf ein- und ausschalten. Die Einstellung der Schüleransicht ist unabhängig davon.
- Die ausdrücklich aktivierte lokale Entwicklungsansicht kann bestätigte Sitzungen über einen Browserneustart hinweg behalten. Live und Staging verwenden weiterhin ihre regulären Sitzungsfristen.

## 3.56.36

- Ein offener Tab zeigt nach einem Update „Jetzt neu laden“ auch dann an, wenn er Ankündigung und Wartung im Hintergrund verpasst hat. Offene Eingaben bleiben bis zum manuellen Neuladen erhalten.

## 3.56.35

- Die V4-Kursansicht nutzt einen gemeinsamen Seitenkopf und die verfügbare Breite. Die Kurstabelle lässt sich auch in der Curriculum-Zeile seitlich ziehen. Beim Überfahren einer Arbeit erscheint eine kurze Zusammenfassung der Bewertung.
- Unter Infos lassen sich Fachinfos bearbeiten und das Benotungsschema des Kurses zuordnen. Im Reiter Schüler:innen lassen sich Semester- und Verhaltensnoten je Beurteilungszeitraum auswählen. Der Dateidialog zeigt Mahnungen, Leistungsabfall und Nichtbeurteilung gemeinsam unter Frühwarnungen.
- Die Terminübersicht für Schüler:innen trennt heutige und spätere Termine von vergangenen. Uhrzeit und Datum stehen beieinander. Prüfungen, Anwesenheit und grün gekennzeichnete freie Tage sind direkt am Termin ersichtlich. Lernmaterialien stehen beim zugehörigen Unterrichtstermin.
- In der bisherigen Admin-Ansicht öffnen sich Curriculum-Details auch über Direktlinks. Profilaktionen warten auf die Daten des gewählten Kontos. Das Nachhilfe-Tool zeigt einen Hinweis zur aktuellen Verfügbarkeit.
- Die Freigabetests decken die vorgesehenen Authenticator- und Sitzungsabläufe für Passwortbereitstellung, Hopp und Schulwechsel ab.

## 3.56.34

- Der Freigabetest für den Sokrates-Download bestätigt den Abruf mit dem Authenticator für den konkreten Importlauf.

## 3.56.33

- Der Freigabetest für die Passwortänderung prüft die Bestätigung mit Authenticator und die Zuordnung zum richtigen Schulkonto.

## 3.56.32

- `gitdeploy` startet nach der Release-Vorprüfung. Noch laufende GitHub-Tests laufen im Hintergrund weiter. Bereits gemeldete Fehler stoppen das Deployment.
- Die Tests zur Kontosperre prüfen den Authenticator bei privilegierten Sitzungen und den Widerruf von API-Token bei regulären Konten.
- Die Frontend-Tests prüfen die aktuellen Ladepfade für Curriculum-Details und PDF-Vorschauen.

## 3.56.31

- Die Curricula-Übersicht lädt zuerst die persönlichen Curricula. Beim Öffnen lädt Schooltool die zugehörigen Inhalte. Die Word-Vorschau verarbeitet auch lange Dateipfade unter Windows.
- Kurszuordnungen und der Zugriff auf Schüler- und Elternkontakte prüfen die schulisch hinterlegten Berechtigungen.
- Import 116 verschlüsselt den Änderungsverlauf und die Originaldateien. Der Abruf von Originalen erfordert eine Authenticator-Bestätigung und wird protokolliert. Der ZIP-Import von Schüleradressen nutzt signierte Zuordnungen anhand der Schülerkennung.
- Die Unterrichtsverwaltung und ihre Navigation wurden für unterschiedliche Bildschirmgrößen überarbeitet. Anmelde-, Datei- und Buchungsfunktionen wurden abgesichert.

## 3.56.30

- Ein Freigabetest prüft die Anmeldebegrenzung pro Endpunkt und IP-Adresse, pro Konto sowie pro Browsersitzung.

## 3.56.29

- Die Freigabetests verwenden den vorgesehenen Authenticator-Ablauf für Lehrkräfte, prüfen die Schuladmin-Rolle beim Ändern registrierter Lehrerkonten und senden signierte Anfragen von zwei unabhängigen Windows-Geräten.
- Unterricht Tools berücksichtigt verknüpfte Lehrkonten in der Schulauswahl, wenn beide Konten im selben Browser frisch bestätigt wurden.

## 3.56.28

- Die Freigabetests für persönliche Unterrichtssicherungen prüfen Download, Versand und Wiederherstellung mit der verpflichtenden Authenticator-Bestätigung für Lehrkräfte.

## 3.56.27

- Die Bistro-Verwaltung verwendet beim Hinzufügen von Buchungen das aktive Schuljahr der Schule für die Kinderauswahl. Die Freigabetests decken auch die eingeschränkten Kontodaten und Anmeldewege der betroffenen Rollen ab.

## 3.56.26

- Die Tests für Sitzungswiderruf und Kontoverwaltung berücksichtigen die Authenticator-Pflicht für Lehrkräfte. Die Frontend-Tests prüfen die aktualisierte Unterrichtssuche und die Berechtigung zur Matura-Planung.

## 3.56.25

- Die Versionsanzeige entspricht dem Release. Dieser Patch enthält das überarbeitete Admin-Design und die Änderungen zur Kontosicherheit aus 3.56.24.

## 3.56.24

### Neues Admin-Design

- Home, Unterricht und Verwaltungsübersicht nutzen einen gemeinsamen Seitenkopf. Hopp steht bei den Schuljahresauswahlen. Die Rollanimation für den Wechsel von und zu Home lässt sich pro Konto umschalten.
- Der Unterrichtsbereich zeigt den Stundenplan mit den drei wichtigsten Zeiträumen. Kurse sind nach Klasse und Kurstitel sortiert. Aufeinanderfolgende Stunden und Termine bleiben auch mit dem Hinweis „Entfallen“ lesbar.
- Suche und Curricula zeigen ihre Einträge als responsive Karten. Die Personensuche findet Vor- und Nachnamen in beiden Reihenfolgen. Beim Abmelden bittet Schooltool um Bestätigung.

### Sicherheit

- Lehrkräfte melden sich im Admin-Bereich mit dem Authenticator an. Beim Kontowechsel und bei der Wiederherstellung prüft Schooltool die Berechtigung und den bestätigten Faktor.
- Unterrichtssuche, Materialzugriff, Matura, Bistro und weitere Module prüfen Konto, Schule und Berechtigungen bei der Datenfreigabe genauer.

### Tests

- Der Abgabefrist-Test prüft die Anbindung an die Dropbox-Ordnerlogik ohne externen Aufruf.

## 3.56.23

- Laravel Pint für die Entwicklungs- und CI-Prüfungen auf die korrigierte Version aktualisiert.
- Der Einstellungstest prüft jetzt auch den Menüpunkt für das neue Admin-Design.

## 3.56.22

- Das neue Admin-Design bietet eine kompakte Startseite, fünf speicherbare Farbschemata und Schnellzugriffe auf Hopp, Profil und Abmelden. Die installierte Version steht in der Titelleiste.
- Beim Ändern eines Durchführungstermins aktualisiert Schooltool den eindeutig zugeordneten Dropbox-Prüfungsordner. Die Portalabgaben bleiben über dieselbe Arbeit abrufbar.

## 3.56.21

- Schüler können Unterrichtsmitteilungen in ihrer regulären Unterrichtssitzung bestätigen. Die Bestätigung prüft weiterhin das vorgesehene Empfängerkonto.

## 3.56.20

- Die Tests für den Neuversand von Bestätigungs-E-Mails prüfen die erforderliche Schulzuordnung und das einheitliche Verhalten bei unbekannten Adressen.

## 3.56.19

- Matura-Gasteinladungen sind einmalig einlösbar. Personenbezogene Angaben erscheinen nur für die übernommene Aufsicht und ihren Aufgabenbereich.
- Bestätigungslinks für E-Mail-Adressen, Unterrichtsmitteilungen und Bistro-Anmeldungen sind enger an Konto, Schule oder Berechtigung gebunden.
- Neue Kennwörter müssen mindestens 15 Zeichen haben und werden lokal gegen bekannte kompromittierte Kennwörter geprüft.
- Die optionale Admin-Registrierung legt Konten erst nach Prüfung der E-Mail-Adresse an. Persönliche Unterrichtssicherungen werden nur nach ausdrücklicher Bestätigung per E-Mail verschickt.
- Das Deployment wartet auf die erfolgreiche CI des exakten Releases. Das Releasepaket schließt interne Build- und Cachedateien aus dem öffentlichen Verzeichnis aus.

## 3.56.18

### Sicherheit

- Öffentliche Schul- und Bistro-Registrierungen begrenzen Bestätigungsmails ab der ersten Abfrage pro Empfänger, Schule und Instanz. Gleichzeitige Eingaben von Bistro-Anmeldecodes werden je Sitzung nacheinander verarbeitet.
- Öffentliche Menüplan-PDFs werden einzeln neu berechnet. Bereits gespeicherte PDFs bleiben währenddessen abrufbar.
- Der Abruf externer ABA-Quellen setzt HTTPS voraus. Neu erzeugte PDFs enthalten keine eingebetteten Skripte mehr.

### Tests

- Der Test für die schulbezogene Änderung von Unterrichtsstunden verwendet eindeutige Testdaten.

## 3.56.17

### Sicherheit

- Material-Bildimporte verbinden sich mit dem geprüften öffentlichen Ziel, begrenzen den Download und akzeptieren nur unterstützte Rasterbilder. Ein eingerichteter Virenscanner prüft weitere Datei- und PDF-Uploads.
- Schul- und Bistro-Neuregistrierungen begrenzen den Versand von Bestätigungscodes gemeinsam pro Schule.
- Öffentliche Anmeldeseiten bereinigen gespeicherte Beschreibungen. Geschützte Antworten erhalten strengere Cache-Vorgaben und der Abruf externer ABA-Quellen begrenzt die Antwortgröße.
- Angemeldete Lernende behalten ihren regulären Spielzugang, wenn das Limit für externe Gäste erreicht ist.

## 3.56.16

### Tests

- Die Tests für persönliche Multiple-Choice-Links prüfen die bestehende Anmeldepflicht und die Freigabe der zugehörigen Aufgabe getrennt.

## 3.56.15

### Sicherheit

- Ist ein Schadsoftware-Scanner konfiguriert, prüft Schooltool neue Uploads vor der Freigabe und blockiert sie bei einem Fund oder Scannerfehler. Installationen ohne Scanner nutzen weiterhin die bestehenden Datei-, Größen- und Archivprüfungen. Vor dem Deployment wird ein konfigurierter Scanner mit einer Testdatei geprüft.

## 3.56.14

### Sicherheit

- Admins und Superadmins können einen Passkey einrichten. Sobald ein Passkey hinterlegt ist, verlangen Anmeldung und Sicherheitsbestätigungen den Passkey. Einmalige Wiederherstellungscodes bleiben für die Anmeldung verfügbar.
- Die Anmeldung begrenzt Passwortversuche je Konto und sperrt bereits verwendete Authenticator-Codes. Öffentliche E-Mail-Codes werden zusätzlich je Browser begrenzt.
- Neue Uploads werden vor der Freigabe auf Schadsoftware geprüft. Windows-Explorer-Zugänge werden verschlüsselt gespeichert und bei Änderungen am Konto ungültig.
- Hintergrundimporte prüfen die Berechtigung und Schulzugehörigkeit der antragstellenden Person vor der Ausführung erneut. Der Abruf externer ABA-Quellen begrenzt Ziele und Dateigröße.
- Anmeldebögen können Buchungen je Konto begrenzen. Neue Gäste beim Zahlensystem-Spiel sind je Runde begrenzt und sehen Teammitglieder ohne Klarnamen.
- Nach fünf falschen SEPA-Bestätigungscodes wird der aktuelle Code ungültig. Unbestätigte SEPA-Entwürfe laufen nach 30 Tagen ohne Änderung ab. Restaurant-PDFs werden geschützt bereitgestellt.
- Die Produktion verwendet sichere Cookies und verschlüsselte Sitzungen. Der Release-Workflow prüft die Git-Signatur vor Veröffentlichung und Deployment.

## 3.56.13

### Sicherheit

- Fordert ein Browser bei der Homepage-Anmeldung einen neuen E-Mail-Code an, widerruft Schooltool den vorherigen Code aus derselben Anmeldung. Andere Browseranmeldungen bleiben unabhängig.

## 3.56.12

### Sicherheit

- Superadmins können unter „Einstellungen → Benutzer → Ändern“ eine Authenticator-Neueinrichtung für ein anderes Konto freigeben. Die Freigabe erfordert einen geprüften Antrag, eine Begründung und die Bestätigung mit dem eigenen Kennwort und App-Code.
- Der Link an die bestätigte E-Mail-Adresse ist 15 Minuten gültig. Für den neuen QR-Code ist das bisherige Kennwort nötig. Erst der bestätigte neue App-Code löst den bisherigen Faktor für das Zielkonto ab. Bei einem geteilten Authenticator behalten die anderen Konten ihren App-Eintrag.

## 3.56.11

### Sicherheit

- Eigene Schulkonten können pro Schooltool-Installation einen gemeinsamen Authenticator verwenden. Verbinden Sie bestätigte Hopp-Konten im Profil mit beiden Kennwörtern und aktuellen App-Codes. Der App-Eintrag des angemeldeten Kontos bleibt dabei erhalten.
- Die Konten behalten ihre eigenen Kennwörter und Schulrechte. Beim Trennen erhält das betroffene Konto einen neu bestätigten App-Eintrag. Konten ohne Authenticator durchlaufen zuerst die reguläre Einrichtung.

## 3.56.10

### Sicherheit

- Super-Admin-Rechte abklären
- Hpp-Schule reaktiviert mit Sicherheits-Update

## 3.56.9

### Sicherheit

- Alte Unterrichtsarchive brauchen vor einer Wiederherstellung einen verifizierten Herkunftsnachweis. Wiederherstellungen vergeben keine Rollen. Persönliche Unterrichtssicherungen verwenden einen eigenen Schlüssel.
- Hopp verknüpft Konten über die bestätigte Anmeldung beider Konten. Der schnelle Wechsel zwischen bestätigten Konten bleibt verfügbar. Inaktive Lehrkräfte können die Selbstregistrierung nicht abschließen.
- Die lokale Cloudways-Kopie übernimmt nur ausgewählte Schulstrukturen ohne Personendaten. SEPA-Mandate können nach Bestätigung als verschlüsseltes Archiv gespeichert werden. Entwürfe bleiben an die jeweilige Schule gebunden.
- Geschützte Downloads erhalten passende Cache-Header. Der Browser speichert keine personenbezogenen Daten aus Matura-Entwürfen dauerhaft.
- Die Verwaltung von Schulen, Schuljahren, Lehrkräften und Stundenplanimporten prüft Berechtigungen und sicherheitsrelevante Änderungen genauer.

## 3.56.8

### Sicherheit

- Lizenzrollen und Schuladmin-Rechte lassen sich nur nach einer Bestätigung für die konkrete Änderung bearbeiten. Die Stundenplanverwaltung schützt die Login-Adressen privilegierter Konten.
- Hopp wechselt zwischen bestätigten Konten. Bei geschützten Zielkonten kann Schooltool eine frische Authenticator-Bestätigung aus demselben Browser verwenden.
- Nach einem bestätigten Wechsel der Login-Adresse erneuert Schooltool die aktuelle Sitzung und widerruft ältere Sitzungen und API-Tokens.
- Neue Unterrichtssicherungen sind verschlüsselt und signiert. Altarchive können nach einer Wiederherstellungsprüfung in das geschützte Format migriert werden.
- Schulen können mit einer Vorschau und Sicherheitsbestätigung archiviert und wiederhergestellt werden. Änderungen an Konten und Lehrerliste werden protokolliert.

## 3.56.6

### Sicherheit

- Änderungen an Stundenplanrollen, Anmelde-Adressen sowie das Sperren und Löschen von Benutzerkonten werden für die jeweils gewählte Aktion bestätigt und protokolliert.
- Das Wiederherstellen von Unterrichtssicherungen erfordert eine Bestätigung. Sie gilt nur für die gewählte Sicherung und den betreffenden Wiederherstellungsumfang.
- Links zur E-Mail-Bestätigung gelten 30 Minuten und können einmal verwendet werden. SEPA-Mandate stehen nach einer Sicherheitsbestätigung im Restaurantportal zum Download bereit.
- Die Freigabe zur Admin-Selbstregistrierung gilt auch für die API. Aufträge für Unterrichtsbeurteilungen und der Release-Ablauf wurden weiter abgesichert.

## 3.56.5

### Sicherheit

- Fachadmins richten das erste Kennwort mit einer Einladung und einem E-Mail-Code ein. Die Authenticator-App bleibt für den Zugang erforderlich.
- Für Kennwortänderungen sowie Downloads von SEPA-Mandaten und schulweiten Unterrichtssicherungen ist eine Sicherheitsbestätigung erforderlich.
- Die Anmeldung und Verwaltungslisten zeigen weniger persönliche Daten. Die Verarbeitung von PDFs und Prüfungsaufträgen sowie die Release-Prüfungen wurden abgesichert.

## 3.56.4

### Sicherheit 3.56.1 ff

- Sicherheitsupdates

## 3.55.10

### Speicher und Windows-Explorer

- In „Meine Daten“ und im „OVH Explorer“ steht der Download bei jeder Datei direkt in der Zeile.
- Die Windows-Einrichtung zeigt bei aktiver Verbindung „Im Windows-Explorer öffnen“ und bündelt die Verwaltung der Zugriffe.
- Der aktualisierte Windows-Client benennt synchronisierte Ordner direkt um, sobald Schooltool die Änderung bestätigt.

### Unterricht

- Schüler:innen sehen bei freigegebenen Gruppenarbeiten ihre Gruppe, die Gruppenmitglieder sowie Durchführung und Abgabefrist. Sie können die Übersicht als PDF herunterladen.
- Wenn sich eine Abgabefrist parallel geändert hat, bleibt der Arbeitsdialog offen und zeigt die aktuell gespeicherte Frist für den nächsten Speicherversuch.
- Die privaten Schülerdateien sind über das Ordnersymbol beim Namen erreichbar. Frühwarnungen und Abgaben sind nach Kurs und Dokumentart auffindbar.
- Bei Frühwarnungen ersetzt der Download der Original-PDF das Upload-Feld, sobald das Dokument vorliegt. Bis dahin steht „Warten auf PDF-Datei“. Danach ist edu.FLOW der einzige vorgesehene Verständigungsweg.
- „KI-Auftrag kopieren“ übernimmt das passende OVH-Ziel der Original-PDF und verweist auf den Chat „Sokrates Bund“.

## 3.55.9

### Unterricht

- Schüler:innen sehen zugewiesene manuelle Arbeiten im Kurs unter „Arbeiten“ mit Titel, Termin und gegebenenfalls Frist.

### Benutzer und Anmeldung

- Eine mit der Authenticator-App bestätigte Browseranmeldung gilt während derselben Sitzung auch nach der Rückkehr aus einer Benutzer-Übernahme.

## 3.55.8

### Speicher

- „Meine Daten“ führt den Status von Speicheraktionen zentral. Geräte sehen laufende Übertragungen und greifen nach ihrem Abschluss auf die aktualisierte Ordneransicht zu. Ein veralteter Auftrag wird anhand der vorhandenen Ordner geprüft.

### Benutzer und Anmeldung

- „Account öffnen“ erklärt bei fehlender Authenticator-Einrichtung, wo sie im Profil eingerichtet werden kann. Bei einer abgelaufenen Bestätigung bittet Schooltool um eine erneute Anmeldung.

## 3.55.7

### Speicher

- Beim Kopieren und Verschieben in „Meine Daten“ sendet Schooltool die berechnete Prüfsumme pro Objekt. Bei einem Abbruch protokolliert Schooltool die Fehlerdetails zur Diagnose ohne private Dateipfade.

## 3.55.6

### Windows-Explorer

- Der Windows-Kopplungsdialog „Schooltool verbinden“ zeigt den markierbaren Code und die Anleitung größer. Die Schaltflächen bleiben auch bei erhöhter Windows-Skalierung erreichbar.
- Der neue Dialog wird mit einem aktualisierten Windows-Paket verfügbar. Der Download setzt weiterhin ein signiertes und geprüftes Paket voraus.

## 3.55.5

### Unterricht

- Entfallene Stunden bleiben in der kompakten Stundenplanübersicht vollständig lesbar.
- Die Unterrichtstabelle stellt den gewählten Kurs nach der Navigation wieder her und bietet bei einem Ladefehler eine Wiederholung direkt in der Ansicht an.
- Die Kurstabelle zeigt zusätzliche Angaben zu Verständigungen und bereitet Frühwarnungen für Sokrates auf. Die Schüleransicht bietet die kursbezogene Dateiablage.
- In der Schülerkarte steht „Eintrag hinzufügen“ bei den Einzelbewertungen. Einzelne gespeicherte Leistungen lassen sich direkt öffnen und mit der vorhandenen Berechtigung bearbeiten. Versandaktionen erscheinen bei gespeicherten, zum Versand berechtigten Einträgen.
- Die Datumsköpfe in der Kurstabelle übernehmen die orange Markierung für die Arbeiten des jeweiligen Tages, wenn diese den bestehenden Status auslösen.
- Beim Anlegen einer Arbeit werden zuerst Typ und Titel gewählt. Manuell beurteilte Arbeiten können im folgenden Schritt gespeichert werden. Automatisch beurteilte Arbeiten öffnen danach die Arbeitsansicht mit der Lernmodulauswahl.

### Unterrichtstools

- Netzwerke-Tests öffnen standardmäßig „Aufgabenbereiche“. Die Testübersicht bleibt als eigener Reiter verfügbar.
- Der Aufgaben-Simulator ist in der lokalen Testumgebung aktiven Superadmins vorbehalten.

### Materialien V2

- Einträge können als Aufgaben markiert, priorisiert und über die entsprechenden Filter gefunden werden.

### Oberfläche

- Home, Unterricht und Unterrichtstools zeigen Name und E-Mail-Adresse in einer Zeile.

### Benutzer und Anmeldung

- Superadmins können zulässige Konten aus weiteren Benutzeransichten, den Gruppen-Mitgliederlisten und den Anmeldungsdetails öffnen. Der gekennzeichnete Übernahmeweg verlangt eine aktuelle Mehrfaktorbestätigung und führt zur Ausgangsansicht zurück.
- Beim Anlegen von Benutzerkonten wird die Kennwortvergabe über die vorgesehenen persönlichen Zugänge geführt.

### Speicher

- „Meine Daten“ bietet Ordner- und Dateiaktionen einschließlich Kopieren und Verschieben. Löschdialoge bleiben während der Verarbeitung geöffnet.
- Auf verwalteten Windows-PCs öffnet der Explorer-Client eine gültige Verbindung direkt und startet bei Bedarf die Kopplung. Beim Trennen verschwindet der Schooltool-Eintrag, die Meldung „Windows-Verbindung getrennt“ erscheint und der Client beendet sich.
- Der kostenlose Explorer-Direktdownload erscheint in der Einrichtung, sobald ein signiertes und für diese Schooltool-Version geprüftes MSIX bereitsteht.

### Entwicklung

- Vite bereitet die Vuetify-Komponenten vor dem ersten Seitenwechsel auf, damit später geöffnete Ansichten keine veralteten Modul-URLs anfordern.

- Die Unterrichtssynchronisation behandelt Schülerdokumente und deren Verschiebeaufträge als installationsgebundene Daten. Die zugehörigen CI-Prüfungen sind korrigiert.

## 3.55.4

### Curriculum

- UI-Design verbessert

## Schüler:innen

- Eintrag möglich in der Schüler-Übersicht

## 3.55.3

### Materialien V2

- Synchronisation

## 3.55.2

### Unterricht

- Neue Arbeiten werden im Schülerportal unter „Arbeiten“ bereitgestellt. Lehrpersonen können nach der Freigabe per E-Mail mit dem Link „Arbeiten öffnen“ darauf hinweisen.

### System

- Aktualisierte PHP-Bibliotheken beheben die gemeldeten Sicherheitshinweise für CBOR und PKI.
- OVH Explorer verbessert

## 3.55.1

### Speicher

- Sicherungen prüfen Dateigröße und Prüfsumme von Portalabgaben, sofern diese Angaben vorliegen. Fehlende oder beschädigte Abgaben brechen die Sicherung oder Wiederherstellung ab.
- Wiederhergestellte Abgaben werden im konfigurierten privaten Speicher abgelegt. Bei einem Rollback werden die neu angelegten Dateien bereinigt.
- Schooltool meldet vorübergehende Speicherfehler beim Upload und Download von Portalabgaben.

## 3.55.0

### Speicher

- Private Schooltool-Dateien und Schüler-Dateiabgaben liegen im verschlüsselten OVH-Objektspeicher in Paris, Frankreich.
- Superadmins können den Produktionsbestand im OVH Explorer prüfen. Der separate Speichertest erfasst den Bestand vor Beginn und vor dem Aufräumen beider Prüfphasen.

## 3.54.14

### System

- Eigener Speicherbereich für Superadmins mit einem getrennten OVH-Dateitest

### Unterricht

- Fällige Erinnerungen werden nach einer Verbindungsstörung automatisch erneut geladen
- Persönliche Rückmeldungen erscheinen bei vorhandener PDF-Auswertung über den PDF-Link

## 3.54.13

### Erklärungen

- Datenbanken

### System

- Sicherheitsupdates

### Games

- Ball Bop mit gewichteten Schussfarben und direkt anklickbarer Pausenanzeige für Superadmins hinzugefügt

## 3.54.12

### System

- Testspiel entfernt
- Rolle tutoring-admin wieder eingeführt

### Arbeiten

- Workflow adaptiert
- Bewertungen adaptiert

## 3.54.11

### Arbeiten

- Verbessern des Workflows
- Dropbox-Zugriffe stabilisieren

### UI-Design 2027

- Design erweitern

## 3.54.10

### Netzwerktest

- Weitere Komponenten
- Fragen zu Geräten verwaltbar
- Weitere Fragen verwaltbar

### System

- Workers adaptiert
- GSAP importieren

### Arbeiten

- Arbeit als erledigt markieren
- Workflow verbessern /2

### UI-Design 2027

- Studenten-Ansicht

## 3.54.9

### Arbeiten

- Workflow verbessern

### Students

- Schüler:innen müssen jedenfalls die Rolle student haben

## 3.54.8

### Kurse

- Neuaufbau des Anlegens von Kursen
- Browser-Erinnerungen entfernen

### Restaurant

- Bei mehreren Buchungen über einen Account: Einzeln löschbar
- Buchungen eines Menüs im Menüplan: Sortierung nach Nachname

## 3.54.7

### System

- Deployment ohne LIVE-Eingabe
- Feature-App entfernt

## 3.54.6

### Spiele

- Aus einem Kurs entfernen

### Unterricht

- Im Stundenplan: Eigene freie Tage anzeigen

### System

- Anmeldezeitpunkt User gefixt

## 3.54.5

### System

- Future Version 4 in Main implementiert und schaltbar

### Version 4

- 00-Manager: UI-Design vereinfacht

## 3.54.4

### Spiele

- Spiele: Wiederholung von Fragen verhindert

## 3.54.3

### Spiele

- Bessere Übersicht und Umbenennen
- Spiel hinzufügen im Kurs

## 3.54.2

### System

- Sicherheitsupdates

## 3.54.1

### Arbeiten

- Pausiert freigeben
- Änderung einer Arbeit auf Bereitstellung statt E-Mail

### Unterricht

- Curricula ein/aus
- Anwesenheiten ein/aus
- Berechnungen ein/aus

### System

- Einstellungen/Modul-Sichtbarkeiten: Neues UI-Design

## 3.54.0

### Unterricht

- Berechnung der Punkte

### Schüleransicht

- Leistungsbalken berücksichtigt Mitarbeit

### Arbeiten

- Direkte Freigabe ohne E-Mail-Versand
- Überarbeitung und UI-Verbesserung

## 3.53.4

### Unterricht

- Arbeit: Überarbeitung: Icon-Buttons

### Erklärungen

- IP-Adressen, Netze und Routing
- Netzwerkprotokolle und Dienste
- Netzwerksicherheit und Datenschutz
- Netzwerke planen, betreiben und Störungen erkennen
- Wie ein neuronales Netz lernt

## 3.53.3

### Unterricht

- Stundenplan: grün bei freien Tagen
- Arbeiten: MC-Fragen einbinden
- Arbeit: Ablauf prüfen: beschleunigt
- Arbeit: Kein Download-Button ohne E-Mail-Versand

### Erklärungen

- Weitere Umrechnungsarten eingefügt: Dual -> Dezimal, ## -> Dezimal
- Netzwerke: Netzwerkgrundlagen und Geräte, Übertragungsmedien, LAN und WLAN, Datenkommunikation und Internet

## 3.53.2

### Unterricht

- Arbeiten weiterentwickelt

### Erklärungen

- Umrechnen von Dezimal auf Dual

## 3.53.1

### Zahlensystem-Spiel

- Für Externe zulassen
- Auswertung als pdf
- Erfolgsanimationen nach jedem Bereich

### Unterricht

- Arbeiten-Anlage weiterentwickelt

## 3.53.0

### System

- Important Security Updates

### Unterricht-Tools: MC-Fragen

- Katalog mit lokaler Version synchronisieren

## 3.52.1

### Multiple-Choice-Tests

- Export für Testgitmain
- UI-Adpationen
- Dropbox-Verbindung
- Synchronisations-Verbesserungen

### Unterricht

- Synchronisation: Button geänder
- Test: KI-Export neu aufgestellt

### System

- Verbidnungs-Übersicht

### Anmeldesystem

- Löschen von gebuchten Anmeldesystemen

## 3.52.0

### Spiel

- Zahlensysteme

### Multiple Choice Test

- Verbesserungen, Klärungen
- Absicherung der Tests

### Schülerinnen-Übersicht

- Kursleistungen pro Kurs freigeben

### Restaurant

- Menüpläne mit Bestellungen löschbar
- Ausdruck Menüpläne: Vergrößerung der Schrift

## 3.51.7

### Unterricht

- Arbeiten: Import
- Import-Informationen: Zusammenfassung der Kernergebnisse
- Arbeiten-Überschrift: Neue Symbole

## Schüler

- Fortschrittsbalken wird angezeigt
- Sterne sind ausblendbar

## 3.51.6

### Unterricht

- Kurse exportieren für lokalen KI-Import
- Ordner-Auswahl absichern
- Arbeit: Korrektur Export

### Multiple Choice

- Multiple-Choice-Seite eingerichtet
- Erste Tests anlegen

## 3.51.5

### Accounts

- Schüler-Account-Übernahme

### Unterricht

- Automatische Arbeiten: Import bei geänderten Kandidaten implementiert
- Aufgaben können auch ohne Versand importiert werden

### Unterricht-Synchronisation

- Speicherproblem behoben

## 3.51.4

### Arbeiten

- Dropbox: Alphabetisch
- Übernahme geplanter Arbeiten

## 3.51.3

### Unterricht

- Übersicht: Neue Symbole
- Schüler:innen: Berechnung der Beurteilung werden durch nicht durchgeführte Arbeiten nicht blockiert

## 3.51.2

### Unterricht

- Notenberechnung optional-verpflichtend gefixt

### Materialien 2

- Linkadresse nicht erreichbar gefixt
- Breite der Kateorienanzeige veränderbar

## 3.51.1

### Unterricht

- Stundenplan: verfügbare Breite nutzen und Spaltenaufteilung für Firefox korrigieren
- Aktuellen bzw. nächsten Unterrichtstag mit einem dunkelgrauen Rahmen hervorheben
- Laufende bzw. nächste Unterrichtsstunde links bei der Stundenanzeige markieren
- Einzelne Stunden als entfallen markieren und in der Datenbank speichern; vorhandene Anwesenheitsdaten erhalten
- Quick-Import aus einem pro Benutzer und Arbeit zugeordneten Dropbox-Ordner: aktuellen Cloudstand lesen, Vorschau und Übernahme getrennt bestätigen
- Dropbox-Quick-Import beschleunigt: PDFs und Versandprotokolle mit höchstens vier gleichzeitigen Downloads lesen; vollständige Prüfungen und frischer Cloudstand vor der Übernahme bleiben erhalten
- Dropbox-Anbindung lokal mit simulierten API-Antworten und echtem Lesezugriff geprüft; Datei-Prüfsummen und Vorschau mit dem lokalen Import verglichen, noch nicht online veröffentlicht
- Stundenplan Übersicht: Angepasstes UI-Design
- XSUP, XSPR, BMP, TABE im Stundenplan eintragbar machen

### Notenbewertungen

- Weiterentwicklung der Bewertung von Leistungen

### Unterricht - Detail

- Schüler:innen: Ergebnisse werden detailliert angezeigt

### System

- Main und Feature-Kopien beim Git-Workflow in eigenen VS-Code-Fenstern öffnen; laufende Terminals erhalten und Ordnerverwechslungen vermeiden
- Main-Workspace-Datei korrigiert und Projektordner als „Schooltool MAIN“ bezeichnet

## 3.50.4

### Unterricht

- Änderung der Anzeige von Leistungen in Zellen der Tabelle
- Arbeiten: Endedatum und Uhrzeit, Anzeige nur beim Starttag
- Arbeiten: Berücksichtigung der Abgabefristen

## 3.50.3

### Unterricht

- Import der Arbeiten neu vereinbart und deutlich verbessert

## 3.50.2

### System

- CI-Runs fixed

### Unterricht

- Import Ergebnisse der Arbeiten
- Import der Arbeiten erweitert
- Re-Import mit gleichem Import-Pfad (QuickImport)
- Verbesserung der Übersicht

## 3.50.1

### Unterricht

- E-Mail-Versand importieren
- UI Anpassungen

## 3.50.0

### Unterricht

- Lehrer lokal mit Live-Daten synchronisieren
- Bewertungen importieren
- Bewertungen anzeigen in Admin und bei Schüler:innen

### System

- Neue Laravel-Version incl. aller Dependencies installiert

## 3.49.14

### Restaurant

- Bestellungen aus der Buchungsübersicht stornieren

## 3.49.13

### Restaurant

- Datensynchronisation fix
- SEPA-Nummer als 4er-Blocks

## 3.49.12

### System

- Git-Workflow Dokusaurus fixed

## 3.49.12

### System

- Git-Workflow fixed

## 3.49.10

### System

- Login für Import116-Students
- Integritäts-Packages-Issues gefixt

### Restaurant

- Synchronisation Live zu Local nur für super_admins
- Anzeige Besteller der aktuellen Buchungen

## 3.49.9

### Teaching

- Zuordnung von Klassenvorständen zu Klassen
- Listenausgabe: Geschlecht hinzugefügt

## 3.49.8

### System

- Import: Versionsnummer Cache löschen
- Anzeige der E-Mail des eingeloggten Users
- Director-Rolle

## 3.49.7

### Teaching

- Import E-Mail-Adressen über Login-Dateien (Zip-Import)

### System

- Anzeige der E-Mail-Adresse des Admin-Users

## 3.49.6

### Restaurant

- Reihenfolge der Speisen im Menü: Gefixt

## 3.49.5

### Teaching

- Curricula schuljahresübergreifend

## 3.49.4

### Home

- Header über ganze Breite

### Einstellungen

- Gemeinsames Menü für Admin und Superadmin mit berechtigungsabhängigen Einträgen.
- Impressum und Cookie-Einstellungen bleiben beim Seitenaufbau unten und werden während des Ladens ausgeblendet.

### System

- Gezielte Entwicklungsprüfungen und schnellerer Veröffentlichungspfad
- Benutzer ohne persönliches Schuljahr: Zuordnung von schulweitem Schuljahr
- Header auf allen Seiten angepasst

## 3.49.2

### System

- Mehrere Feature-Branches möglich

### Minor Updates

- Admin/Home: Linksbündig
- Anmeldesystem: Benutzerverwaltung direkt im Anmeldesystem
- Footer: Beim Laden nicht mehr zeigen

### Nachhilfe

- entfernt

## 3.49.1

### Teaching

- Unterricht springt in der Übersicht auf die richtige Woche

### Restaurant

- Drucken des Menüplans

## 3.49.0

### SYSTEM

- Feature-Branch

## 3.48.7

- Teaching: Übertragen von Leistungen auf andere Schüler:innen

## 3.48.6

- SYSTEM: Update- und Versionssystem verbessert

## 3.48.5

### System

- Aktuelles Update: Sichtbar für User

## 3.48.4

### SEPP

- Optionen: Sa-Auswahl bereits vor der TT-Erstellung wählbar

### Unterricht

- Download Materialien gefixet

### Dokumentation

- Changelog: Begrenzung der Einträge pro Seite

## 3.48.3

### SEPP

- Auswahl und Vorziehen von ME/BE abhängig von Zweig und Auswahl gefixt

## 3.48.2

### Unterricht

- Berechnung der Noten

### SEPP

- Limit 10 Module / 30 Stunden aufgehoben: 100.000 Kombinationen ist das neue Limit

## 3.48.1

### SEPP

- Responsivität Admin/User geupdated
- Import mit Bereinigung des Stundenplans

### Unterricht/Berechnung der Noten

- Auswahl 1/2 Semester, Wertigkeit
- Bewertung der einzelnen Leistungen

## 3.48.0

### SEPP

- Umbenannt to SEPP

### Import

- In der Stundentabelle nicht aufgeführte Fächer werden importiert (z. B. Gus)

### Berechnung

- Falsche Stundenplanberechnung gefixt

## 3.47.5

### Stundenplan

- Übersicht zeigen Zuordnung zu Curricula und veröffentlichte Dokumente

### System

- Countdown bis zum nächsten Unterricht

## 3.47.4

### Unterricht/Admin/Ferien

- Import/Export der Ferientermine

### Import 116

- Import Sokrates 116 Datei

### Import Unterrichte

- Teilimporte zugelassen

### Stundenplan

- Pdf-Fächerübersicht gefixt

## 3.47.3

### Unterricht

- SchülerInnen-Einträge adaptiert
- Auswahl An-/Abwesenheiten angepasst
- Curricula bei Unterricht: Anzeigen der Anhänge
- Datensicherung
- Zuweisung von Schüler:innen
- Curriculum: Toggle Attachment: Sichtbar/Nicht sichtbar für Schüler:in

### System

- Unterricht/Datensicherung gefixt
- Download Datensicherung gefixt

## 3.47.2

### System

- Sicherheits-Fix: Kursanzeige für fremde Lehrerinnen
- Einstellungen werden für Nicht-Admins nicht mehr angezeiegt
- Einstellungen/Unterricht -> Unterricht/Admin
- Einstellungen/Materialien -> Materialien /Admin
- Eltern-Zugang: 18. Geburtstag des Kindes als definitive Grenzen: Das gilt ausdrücklich nicht für den Restaurant-Bereich.
- Einstellungen: UI-Design-Anpassung der Menüs
- Restaurant: Übernahme der Menügestaltung
- Gruppen als eigener Menüpunkt im Dashboardmenü
- Unterricht: Änderung Menü-UI-Design und Verhalten

### UI-Design

- Portrait-Handy-Format für Restaurant angepasst

### SEPP

- Dokumentation für Admins ergänzt

## 3.47.1

### Schülerinnen: Unterricht

- UI-Design updated

### Materials

- Download-Problem fixed

## 3.47.0

### Settings

- Unterrichtseinstellungen inklusive Import in den Dashboard-Menüpunkt „Unterricht“ verschoben.
- Importierte Lehrpersonen erhalten automatisch ein Konto mit der Rolle `teacher`.

### Admin-Login

- Lehrpersonen melden sich über den Admin-Login an.

### Dokumentation

- Dokumentation für SEPP für Lehrpersonen und Studierende ergänzt.

### Unterricht

- Kommentare, Erinnerungen, Sterne und besondere Informationen für Schülerinnen und Schüler ergänzt.
- Erinnerungen mit Datum, optionaler Uhrzeit und getrennten E-Mail-Optionen für Schülerinnen und Schüler sowie Lehrpersonen möglich.
- Sterne erscheinen gemeinsam in einem Chip direkt neben dem Namen; Kommentare werden in der Übersicht als Symbol angezeigt.
- Dialoge schließen sich nach erfolgreichem Speichern automatisch. Bestehende Erinnerungen und Sterne können direkt im Dialog entfernt werden.
- Curricula können über die Curriculum-Zelle in der Unterrichtstabelle zugewiesen und Zuordnungen aufgehoben werden.

### Curriculum

- Beim Export kann zwischen einem JSON-Export ohne Materialien und einem ZIP-Export mit Materialien gewählt werden.
- Dateien, Links und Materialzuordnungen werden beim Export mitgenommen und beim Import wiederhergestellt.
- Navigation über „Zurück zur Übersicht“ korrigiert.
- Buttons in der Curricula-Übersicht rechteckig gestaltet und „Curriculum importieren“ neben „Neues Curriculum“ platziert.

## 3.46.5

### System

- Farbauswahl unter Profil
- Wechseln in die Studierenden-Ansicht möglich

### SEPP

- Import Lehrer adaptiert, Import auch ohne Kürzel möglich
- Ändern, Löschen von Lehrer:innen auf Lehrerliste
- Anzeige der verplanten Unterrichte
- Admin und Student abgeglichen

## 3.46.4

### Berufsreifeprüfung

- DERZEIT NICHT IMPLEMENTIERT!

### SEPP

- Neue Benennungen für einige Module
- Unterrichtssortierung in Module vereinheitlicht

### System

- Updates-Bereitstellung beschleunigt
- Fußzeile geändert: Impressum, Cookies
- Fußzeile nicht mehr fixiert

## 3.46.3

### SEPP

### Fächer

- Implementierung als regelbasiertes System
- Neue Ansicht als Grafik (v2)

### Tests V3

- Testsystem für Stundenplan 3 eingeführt
- Studierende: Auflistung aller Studierenden inkl. Studienauswahl bestandene/nicht bestandene Fäche

### Importe

- Datenaktualisierung eingeführt: Für Studienauswahl und Noten

## 3.46.2

### System

- Schuljahr klar getrennt: Schulweit und persönlich

### Importe

- Importe aufgrund persönlichem Schuljahres
- Sicherheits-Check ausgebaut gegen falsche Daten
- Source-Dateien sind downloadbar
- Bereinigung Untis-TT-Schema, Entfernung der drei Legacy-Felder

### Fächer

- Können aus Vorjahr übernommen werden

### TT-Einträge

- Anzeige aufgrund des persönlichem Schuljahres

### Manueller Stundenplan

- Speichern für Student: Eindeutiger Name (jjxxx, x=A-Z)
- Nummer vergeben: für Admin und Student sichtbar

### Student

- Neustart und Zurück-Button auf manueller Seite
- Öffnen des selbst gespeicherten Stundenplans
- Öffnen des vom Lehrer gespeicherten Stundenplans

## 3.46.1

### Students

- Adaptierung der Studierenden-Ansicht

## 3.46.0

### Timetable V3

- Startseite erzeugt
- Seite Modulauswahl
- Erstellung der Stundenpläne
- Falsche Schulstufe oder falsche Stundentafel erkennen
- Bereinigung der Stundenpläne nach User und Sitzung
- Samstag-Filter
- Freie Tage Filter

### Manueller Stundenplan

- Übernahme der Studienauswahl
- Modulauswahl optimiert
- PDF

## 3.45.0 - 3.45.1

### System

- Git-Upload and Pull on Cloudways
- Testing

## 3.44.6

### System

- Fix cross-platform deployment source verification

## 3.44.5

### System

- Update-Run

## 3.44.3 - 3.44.4

### Unterricht

- Finish-Datum für Arbeiten
- Curricula-Zuordnungen scheinen besser auf
- Arbeiten können ein End-Datum haben und werden angezeigt
- pdf-table-creator erstellt
- Tabellen-Übersicht: pdf erstellen
- Arbeiten: Bessere Darstellung
- Stoff: Curricula-Zuordnungen können einfach übernommen werden
- Verständigungen per E-Mail inkl. Bestätigungen

### System

- Laravel 13.23.0

## 3.44.0-3.44.2

- Major Security Update

## 3.43.5

### Materialien

- Kategorien Links, Termine, Screenshot by default vorhanden
- UI-Design adaptiert
- Screenshots werden in der Übersicht auch angezeigt

### Curriculum

- Übernahme einzelner Einheiten aus anderem Curriculum

## 3.43.4

### Materialien

- Anzeige auswählbar nach Kategorien
- Kategorien Safety-check bei Anlegen
- Automatische Tag-Erzeugung

### General

- Ladepunkte werden zuverlässig ausgeblendet

## 3.43.3

### Unterrichtstool

- Eltern können sich einloggen
- Curricula können Attachments haben
- Curricula sind von Materialien unabhängig

## Materialien

- Version 2 gestartet
- Keine 3-schichtige Einteilung
- Nur noch eine Kategorie plus Suchbegriffe
- Tolerante Flex-Suche

### General

- 2-Factor-Authentification renewed completly
- 2-Factor-Authentification now works with official apps

## 3.43.2

### Unterrichtstool

- Curriculum: PDF-Vorschau fixed
- Eingabe neues Thema: Fokus in Eingabefeld, ESC=Abbrechen

## 3.43.1

### Unterrichtstool

- Curriculum: Status In Arbeit/Ok

## 3.43.0

### Unterrichtstool

- Synchronisierung der Schuldaten von online zu lokal
- Neue Einträge für Beurteilungen
- Veraltens- und weitere Einträge: Verständigungsoptionen vorgesehen
- Bereiche/Einträge auf neues Schuljahr übernehmen
- Import116-Datei: Strenge Abgrenzung nach Schuljahr
- Schülergruppen: Neue Gruppierung/Sortierung
- Import116: Beschleunigen des Imports
- Testumgebung 2026/27 erzeugen
- Schüler:innen-Anwesenheiten auch im Vorhinein erfassbar
- Auswahl neuer Arbeiten ab 2026/27
- Tabelle: Einträge: Mehrere Einträge in Zellen eintragen
- Tabelle: Einträge: Ganze Spalte farblich markieren z. B. w/Prüfung
- Tabelle: Einträge: Stoff kann eingetragen werden
- Menüpunkt Termine: An die anderen Änderungen angepasst
- UI-Verbesserungen

### Unterrichtstool/Curricula

- Auflösung der Datums-/Monatszuordnung

### Curriculm

- UI-Design
- PDF
- Curriculum übernehmen

## 3.42.2

### SEPP

- Geschwindigkeit der Berechnungen verbessert
- Bei Übernahme: Alle Konflikte werden genau aufgeschlüsselt
- Speichern-Button: Richtiger Name

### Materialien

- Material-Details: Angehängte Dateien können jetzt einfach ersetzt werden.

### System

- New composer deploy command

## 3.42.1

### Auswahl-Seite

- Bei Auswahl eines neuen Studierenden, wird der 1. in der Liste automatisch markiert
- Auswahl oder Abwahl von Modulen wird sofort übernommen
- UI-Design verbessert
- Neustart-Button links

### Module-Seite

- UI-Design verbessert

### Stundenplan-Seite

- Mehr Module: Funktionalität und Design verbessert
- Optionen: Immer nur eine Option gleichzeitig anwendbar
- Optionen: Werden wieder angezeigt
- UI-Design verbessert

### System

- Upgrade Laravel 13.19.0

## 3.42.0

### Major Updates

### Konkrete Antworten auf E-Mails

- Rolle Moderatoren für Lehrer. Diese können z. B. keine Importe durchführen
- Studierende erahlten einen gesonderten Zugang
- Anzeige z. B. M4 und M5 bei Khairi gebessert
- Auswahl E2: richtig gestellt
- Abgeschlossene Kurse sind neu buchbar
- Vorauswahl der Module bereinigt
- 2-wöchig abwechselnde Module werden jetzt richtig erkannt
- Sprachwechsel: Module richtig gestellt

## 3.41.8

### Fixes

- Auswahl & Neuberechnung von Mehr Kurse und Optionen
- Modulbezeichnungen vereinheitlicht
- Kurse zu Module umbenannt
- Darstellung zwei Module in der gleichen TT-Zelle, die sich nicht überschneiden: Konflikt entfernt.
- Selektion/De-Selektion bei Mehr Kurse: Unstimmigkeiten gefixt.
- Sprache, Religion Vorauswahl bei Studierenden gefixt
- Neu gewählte Module werden nicht mehr unter "Weitere Module" angezeigt

### Neuer Menüpunkt TT-Einträge

- Hier können alle Module bzw. deren Angebot und Einträge ausgewählt werden.
- Die Auswahl scheint unter _Gemerkte Module_ auf.
- Unter _Gemerkte Module_ werden alle Termine und Überschneidungen angezeigt
- Unter _Gemerkte Module_ können Termine gestrichen werden, um Überschneidungen zu vermeiden

### Stundenplan mit Überschneidung

- Konflikt-Lösungsbuttons auch beim Weiterscrollen zu weiteren TTs
- Konflikte werden mit Wochentag und Stunde, sortiert, angezeigt

### Auswahl Studierender

- Ohne Auswahl wird der Dialog nicht mehr verlassen (ausser bei Abbruch)
- UI-Design des Dialog verbessert
- Liste der Studierenden alphabetisch

### Auswahl/Start

- UI-Design adaptiert
- Module richtig zugeordnet (frühere, zusätzliche Module)

### Druck

- Druck mit differenzierter Auswahl

## 3.41.7

### Unterricht

- Leistungen Plus: 1-semstrige Leistungen sind jetzt editierbar
- Druck: 1-semestrige Leistungen druckbar
- Nicht-aktive Studierende werden nicht mehr gedruckt

## 3.41.6

### Kompaktkurse

- R, S, T, U, V, Q - Klassen-Kurse werden als Kompaktkurse erkannt (nicht mehr als Fernkurse).
- Kompaktkurse werden sowohl bei der Auswahl, also auch im Stundenplan und im Pdf gekennzeichnet.
- Die Darstellung zweier Kompaktkurse in der selben Stundenplan-Zelle wurde verbessert.
- Das Datums-Range wird beim zugehörigen Wochentag angezeigt.
- Ein Kompaktkurs ist nicht gleichzeitig ein Fernunterricht.

### PDF

- Darstellung verbessert
- Zusätzlich zum Gesamtstundenplan: Wochenstundenpläne

### Übernommener Stundenplan

- UI-Design: Farbanpassungen von Buttons

### Bugs

- Auswahl eines speziellen Englisch-Kurses: Es wurde ein anderer E-Kurs in den TT eingebaut: behoben.

### Vorgeschlagene Kurse

- Diese wurden bisher auch aufgrund des Semesters des Studierenden ausgewählt. Das Studierenden-Semester spielt am sofort keine Rolle mehr.
- Alphabethische Sortierung

### Ausgewählte Kurse

- Änderung der Selektion auf Checkboxen für Fernunterricht und Kompaktunterricht
- Chip-Färbung verändert

## 3.41.5

Major Updates
