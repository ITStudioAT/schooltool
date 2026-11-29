<!DOCTYPE html>
<html lang="de-AT">
<head>
    <meta charset="utf-8">
    <title>Beurteilung – {{ $testTitle }}</title>
    <style>
        @page { margin: 38pt 38pt 104pt 30mm; }
        * { box-sizing: border-box; }
        body {
            margin: 0;
            color: #293544;
            font: 10pt/1.4 "DejaVu Sans", sans-serif;
        }
        h1 { margin: 0; color: #006B78; font-size: 28pt; line-height: 32pt; }
        .subtitle { margin: 8pt 0 0; font-size: 16pt; line-height: 20pt; word-wrap: break-word; }
        .stand { margin: 9pt 0 0; font-size: 9pt; }
        .header-accent { width: 100%; margin: 12pt 0 15pt; border-collapse: collapse; }
        .header-accent td { padding: 0; }
        .header-accent .line { width: 54pt; height: 2pt; background: #006B78; }
        .header-accent .mark { width: 9pt; height: 6pt; }
        h2 { margin: 0 0 4pt; color: #006B78; font-size: 13pt; page-break-after: avoid; }
        p { margin: 0 0 7pt; }
        section + section { margin-top: 12pt; page-break-inside: avoid; }
        .assessment { width: 100%; border-collapse: collapse; margin: 0 0 7pt; table-layout: fixed; }
        .assessment th { background: #F6F4EC; text-align: left; font-weight: 700; }
        .assessment th, .assessment td {
            border-bottom: .45pt solid #006B78;
            padding: 3pt 6pt;
            vertical-align: top;
            word-wrap: break-word;
        }
        .assessment thead { display: table-header-group; }
        .assessment td.number, .assessment th.number { text-align: right; }
        .fulfilled { color: #293544; border-left: 2pt solid #16A36A; padding-left: 5pt; }

    </style>
</head>
<body>
    <header>
        <h1>Beurteilung</h1>
        <p class="subtitle">{{ $testTitle }}</p>
        <p class="stand">Stand der Testkonfiguration · {{ $stand }} Uhr</p>
        <table class="header-accent" role="presentation">
            <tr><td><div class="line"></div></td>
                @foreach (['#006B78', '#3458AE', '#D85E4C', '#E6BD48', '#293544', '#F6F4EC'] as $accent)
                    <td class="mark" style="background: {{ $accent }}"></td>
                @endforeach
            </tr>
        </table>
    </header>

    <main>
        <section>
            <h2>Netzwerk bauen</h2>
            <p>Für diesen Teil sind <strong>{{ $practicalMaximum }} Punkte</strong> möglich.
                Der Wert je Kriterium ergibt sich aus dem Praxismaximum × Gewicht.
                Geprüft wird der gespeicherte Stand im zugewiesenen Raumplan.</p>
            <table class="assessment">
                <thead><tr>
                    <th scope="col" style="width: 63%">Kriterium</th>
                    <th scope="col" class="number" style="width: 14%">Gewicht</th>
                    <th scope="col" class="number" style="width: 23%">Mögliche Punkte</th>
                </tr></thead>
                <tbody>
                    @foreach ($criteria as $criterion)
                        <tr>
                            <td>{{ $criterion['title'] }}</td>
                            <td class="number">{{ $criterion['weight'] }} %</td>
                            <td class="number">{{ $criterion['points'] }}</td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
            <p><strong class="fulfilled">Erfüllt</strong> bringt den vollen Punktwert des Kriteriums. <strong>Offen</strong>
                bringt dafür 0 Punkte. Die Summe der erfüllten Kriterien ergibt die praktischen Punkte.
                Ohne auswertbare Abgabe bleibt der Punktwert offen.</p>
        </section>

        <section>
            <h2>Textaufgaben</h2>
            @if ($textAreas)
                <table class="assessment">
                    <thead><tr>
                        <th scope="col" style="width: 63%">Bereich</th>
                        <th scope="col" class="number" style="width: 14%">Fragen</th>
                        <th scope="col" class="number" style="width: 23%">Max. Punkte</th>
                    </tr></thead>
                    <tbody>
                        @foreach ($textAreas as $area)
                            <tr>
                                <td>{{ $area['label'] }}</td>
                                <td class="number">{{ $area['count'] }}</td>
                                <td class="number">{{ $area['points'] }} P.</td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
                <p>Die Punktgrenze gilt je Fragenbereich. Einzelpunktwerte sind für diese Aufgaben nicht hinterlegt.</p>
                <p>Die Lehrkraft kann einen gemeinsamen KI-Prompt für die Textantworten aus den abgeschlossenen Abgaben kopieren.
                    Die KI schlägt eine begründete Rückmeldung je Textantwort vor. Die Lehrkraft prüft den Vorschlag.</p>
            @else
                <p>Für diesen Test sind keine Textaufgaben konfiguriert.</p>
            @endif
        </section>
    </main>

</body>
</html>
