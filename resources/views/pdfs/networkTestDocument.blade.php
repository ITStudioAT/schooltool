<!DOCTYPE html>
<html lang="de-AT">
<head>
    <meta charset="utf-8">
    <title>{{ $title }} – {{ $testTitle }}</title>
    <style>
        @page { margin: 38pt 38pt 104pt 30mm; }
        body {
            margin: 0;
            color: #293544;
            font: 10pt/1.4 "DejaVu Sans", sans-serif;
            word-wrap: break-word;
        }
        h1 { margin: 0; color: #006B78; font-size: 28pt; line-height: 32pt; }
        .subtitle { margin: 8pt 0 0; font-size: 16pt; line-height: 20pt; }
        .header-accent { width: 100%; margin: 12pt 0 15pt; border-collapse: collapse; }
        .header-accent td { padding: 0; }
        .header-accent .line { width: 54pt; height: 2pt; background: #006B78; }
        .header-accent .mark { width: 9pt; height: 6pt; }
        h2 { margin: 14pt 0 4pt; color: #006B78; font-size: 13pt; page-break-after: avoid; }
        h3 { margin: 9pt 0 2pt; font-size: 10pt; page-break-after: avoid; }
        p { margin: 0 0 7pt; }
        .section-details { page-break-after: avoid; }
        .source-text { white-space: pre-line; }
        .warning { border-left: 2pt solid #EA8A13; padding-left: 6pt; }
        ul { margin: 0; padding-left: 15pt; }
        li { margin-bottom: 5pt; }
        .question { margin: 0; page-break-after: avoid; }
        .answer { margin: 2pt 0 9pt; }
    </style>
</head>
<body>
    <header>
        <h1>{{ $title }}</h1>
        <p class="subtitle">{{ $testTitle }}</p>
        <table class="header-accent" role="presentation">
            <tr><td><div class="line"></div></td>
                @foreach (['#006B78', '#3458AE', '#D85E4C', '#E6BD48', '#293544', '#F6F4EC'] as $accent)
                    <td class="mark" style="background: {{ $accent }}"></td>
                @endforeach
            </tr>
        </table>
    </header>

    <main>
        <p>Diese Fassung zeigt den gespeicherten Pool. Persönlich gezogene Aufgaben und Raumplanvarianten ergeben sich erst beim Test.</p>
        @if ($practice)
            <p>Dauer: {{ $duration }} Minuten</p>
            <section>
                <h2>Netzwerk bauen</h2>
                <p class="section-details">{{ $practice['room'] }}<br>Maximum: {{ $practice['points'] }} Punkte</p>
                @foreach ($practice['steps'] as $step)
                    <h3>{{ $step['title'] }}</h3>
                    <p class="source-text">{{ $step['text'] }}</p>
                @endforeach
            </section>
        @endif
        @foreach ($sections as $section)
            <section>
                <h2>{{ $section['label'] }}</h2>
                @unless ($solutions)
                    <p class="section-details">Pro Versuch {{ $section['count'] }} · Maximum: {{ $section['points'] }} Punkte</p>
                @endunless
                @if ($section['questions'])
                    <ul>
                        @foreach ($section['questions'] as $entry)
                            <li>
                                <p class="question source-text">{{ $entry['question'] }}</p>
                                @if ($solutions)
                                    <p class="answer source-text"><strong>Musterlösung:</strong> {{ $entry['answer'] }}</p>
                                @endif
                            </li>
                        @endforeach
                    </ul>
                @else
                    <p class="warning">Für diesen Bereich ist kein Fragenpool in dieser Fassung gespeichert.</p>
                @endif
            </section>
        @endforeach
    </main>
</body>
</html>
