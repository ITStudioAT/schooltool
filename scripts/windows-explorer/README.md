# Schooltool im Windows-Explorer

Der Windows-x64-Client speichert „Meine Daten“ als lokale Kopien und zeigt den ausgewählten Ordner unter „Schooltool“ im Explorer an. Der Client übernimmt Änderungen aus dem OVH-Speicher automatisch. Änderungen im lokalen Explorer werden niemals zu Schooltool geschrieben.

## Paket für einen lokalen Pilotversuch

```powershell
pwsh -NoProfile -File scripts/windows-explorer/Build-Package.ps1 -Origin http://localhost:8000 -LocalPilot
```

Das unsignierte ZIP entsteht unter `storage/app/private/windows-explorer/Schooltool-Explorer.zip`. Für den Download am eigenen Rechner das Paket nach Prüfung der eingebauten Adresse als `Schooltool-Explorer-LOKAL-localhost-8000.zip` im selben privaten Verzeichnis ablegen. Die zugehörige Datei `Schooltool-Explorer-LOKAL-localhost-8000.zip.sha256` enthält den SHA-256-Wert des geprüften ZIPs. Das Download-Symbol unter **Speicher** bietet diese Fassung berechtigten Personen nur bei direktem Zugriff auf `http://localhost:8000` in der Laravel-Umgebung `local` an. Der Paketbau braucht den x64-Compiler von .NET Framework 4.x. Für einen anderen Host ist `-Origin https://…` erforderlich. HTTP ist nur im ausdrücklich gewählten lokalen Pilotmodus auf Loopback möglich.

Der Server benötigt alle Migrationen für `windows_explorer_access`, einschließlich `2026_12_10_214500_add_windows_explorer_device_renewal.php`. Für eine Abnahme eine isolierte Testdatenbank und synthetische Dateien verwenden.

Die ZIP-Datei vollständig entpacken und **Schooltool-Explorer.exe** starten. Der Client bietet die Einrichtung für das aktuelle Windows-Konto an und zeigt einen kurz gültigen Code. In Schooltool normal anmelden und den Code bei **Meine Daten freigeben** bestätigen. Anschließend einmal einen leeren lokalen Ordner auswählen. Der Client merkt sich diesen Ordner für denselben Schooltool-Speicher und gleicht ihn im Hintergrund ab. Das grüne Häkchen am Schooltool-Symbol bestätigt den Abgleich. Der orange Pfeil zeigt an, dass der Abgleich noch aussteht. Ein überlappender lokaler Dateistand bleibt als „lokale Kopie“ erhalten. Namen, die sich unter Windows nicht eindeutig darstellen lassen, erscheinen unter einem Ersatznamen. Das OVH-Original behält seinen Namen.

Unter **Windows-Zugriff verwalten** lässt sich ein einzelnes Gerät trennen. **Alle Windows-Geräte trennen** sperrt alle bisherigen Zugänge und bereits bestätigten Kopplungen dieses Schooltool-Kontos. Der laufende Client prüft den Zugang im Hintergrund. Nach erkannter Sperre entfernt er die bisherige Ansicht aus der Explorer-Seitenleiste. Gespeicherte lokale Kopien bleiben verfügbar.

Neue Kopplungen erzeugen einen nicht exportierbaren privaten Schlüssel im Windows-Schlüsselspeicher des aktuellen Benutzerkontos. Der Server bestätigt den Gerätezugang für höchstens sieben Tage. Innerhalb dieser Frist erneuert der Client seine jeweils höchstens zehn Minuten gültigen Zugriffstoken per signierter Einmalabfrage. Für neue Kopplungen ist der aktualisierte Client erforderlich. Bereits vor der Umstellung ausgestellte Zugänge gelten bis zu ihrem ursprünglichen Ablauf.

Klicke in der Explorer-Seitenleiste mit der rechten Maustaste auf **Schooltool** und wähle **Schooltool-Verknüpfung entfernen**. Wenn Windows das kurze Menü zeigt, findest du den Befehl unter **Weitere Optionen anzeigen**. Dieselbe Aktion findest du am Schooltool-Symbol im Infobereich. Sie trennt den Zugang dieses PCs und beendet den Client nach der Meldung **Windows-Verbindung getrennt**. Unter **Speicher → Explorer-Einstellungen** kannst du die App für eine neue Kopplung öffnen.

Für ein Update zuerst am Schooltool-Symbol im Windows-Infobereich **Beenden** wählen. Dann das neue ZIP vollständig entpacken und **Schooltool-Explorer.exe** starten. Der bestehende gültige Zugang wird weiterverwendet.

## MSIX für verwaltete Windows-Rechner

Der MSIX-Build ist für Windows 11 x64. Er startet über **Schooltool** im Startmenü oder über **Speicher → Explorer-Einstellungen**. Ein gültiger Gerätezugang öffnet die Ansicht direkt. Fehlt der Zugang oder lehnt Schooltool ihn ab, öffnet sich die Kopplung. Bei einem Verbindungsfehler behält die App den vorhandenen Gerätezugang. Das gekoppelte Schooltool-Konto bleibt an den Gerätezugang gebunden. Um das Konto zu wechseln, zuerst diesen PC trennen und danach mit dem gewünschten Konto koppeln.

Mit dem Windows SDK und dem exakten Zertifikatssubjekt der freigegebenen Herausgeberidentität bauen. Für Updates den Paketnamen und Herausgeber beibehalten und die Version erhöhen. Den unten eingesetzten Host, Herausgeber und Werkzeugpfad durch die freigegebenen Werte ersetzen.

```powershell
pwsh -NoProfile -File scripts/windows-explorer/Build-Package.ps1 `
    -Origin https://schooltool.example -Format Msix -Publisher 'CN=Freigegebener Herausgeber' `
    -PackageVersion '1.0.0.0' -MakeAppx 'C:/WindowsSDK/bin/x64/MakeAppx.exe'
```

Der Build erzeugt ein signierbares MSIX. Für die Veröffentlichung das Paket mit der autorisierten Herausgeberidentität signieren und die Signatur vor der Bereitstellung prüfen. Das Paket enthält nur Programmdateien. Die ersten drei Komponenten der Paketversion müssen der Schooltool-Version entsprechen. Die [Microsoft-Dokumentation zur MSIX-Signierung](https://learn.microsoft.com/en-us/windows/msix/package/signing-package-overview) beschreibt die Signaturprüfung.

Für den kostenlosen Direktdownload den SHA-256-Wert des signierten und geprüften Pakets in `config/schooltool.php` unter `windows_explorer_msix_sha256` im Release festlegen. Das Paket vor dem Deploy in den privaten Anwendungsspeicher unter `storage/app/private/windows-explorer/releases/<version>-<sha256>.msix` legen. Im Dateinamen den Hash kleinschreiben. Der Dateipfad ist an den Inhalt gebunden und bleibt für diesen Hash unverändert. Schooltool bietet das Paket am Download-Symbol unter **Speicher** an, wenn Release-Version, Hash und MSIX-Struktur übereinstimmen. Das Gerät muss der Signatur vertrauen und die App einschließlich der deklarierten Paketfähigkeiten zulassen.

Die Paketdeklaration registriert das Browserprotokoll und einen Windows-Ausführungsalias für den Kontextmenü-Befehl. Die Explorer-Ansicht und die zugehörigen Schlüssel des Benutzerprofils müssen für den Explorer außerhalb des Pakets sichtbar sein. Dafür deklariert das Manifest [gezielte Ausnahmen von der MSIX-Virtualisierung](https://learn.microsoft.com/en-us/windows/msix/desktop/flexible-virtualization). Der MSIX-Client hat ein eigenes Benutzerprofil unter `%LOCALAPPDATA%\Schooltool\WindowsExplorerManaged`.

Die Funktionsprüfung erfolgt lokal in einer isolierten Windows-Umgebung mit synthetischen Daten. Eine zusätzliche lokale Paket-Installationsprüfung kommt infrage, wenn die isolierte Umgebung dem Herausgeber bereits vertraut. Für diesen Test ein Windows-Konto ohne älteren Pilot-Protokollhandler verwenden.

Vor dem Entfernen des MSIX in Windows die Verbindung dieses PCs über **Schooltool-Verknüpfung entfernen** trennen. Die Aktion entfernt den Eintrag, erhält lokale Kopien und beendet die App nach **Windows-Verbindung getrennt**.
