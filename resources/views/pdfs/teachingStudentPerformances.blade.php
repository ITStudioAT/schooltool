<!DOCTYPE html>
<html lang="de">
<head>
    <meta charset="utf-8">
    <title>Leistungen</title>
    <style>
        body {
            font-family: DejaVu Sans, sans-serif;
            color: #0f172a;
            font-size: 9pt;
            line-height: 13pt;
            margin: 0;
        }

        h1, h2, h3, p {
            margin: 0;
        }

        .report-header {
            border-bottom: 1px solid #173a38;
            padding-bottom: 8pt;
            margin-bottom: 12pt;
        }

        h1 {
            font-size: 28pt;
            line-height: 32pt;
        }

        .report-subtitle {
            font-size: 16pt;
            line-height: 20pt;
            margin-top: 8pt;
        }

        .student-header {
            margin: 12pt 0 4pt;
            font-size: 12pt;
            line-height: 16pt;
            page-break-after: avoid;
        }

        .course-section + .course-section {
            page-break-before: always;
        }

        .course-heading {
            font-size: 16pt;
            line-height: 20pt;
            page-break-after: avoid;
        }

        .report-table {
            margin-bottom: 8pt;
        }

        table {
            width: 100%;
            border-collapse: collapse;
        }

        th, td {
            border-bottom: 1px solid #dce5eb;
            padding: 3pt 5pt;
            vertical-align: top;
            text-align: left;
        }

        tr {
            page-break-inside: avoid;
        }

        th {
            background: #eef4f7;
        }

        .empty-box {
            color: #64748b;
            padding: 3pt 0;
        }

        .muted {
            color: #64748b;
        }

        .entry-description {
            white-space: pre-line;
            overflow-wrap: break-word;
        }
    </style>
</head>
<body>
    @php($reports = $reports ?? (isset($report) ? [$report] : []))
    @php($firstReport = $reports[0] ?? null)
    @if (isset($courseSections))
        <div class="report-header">
            <h1>Leistungen</h1>
            <p class="report-subtitle">Alle Kurse</p>
            @if ($schoolyearName)
                <p class="muted">{{ $schoolName }} · Schuljahr {{ $schoolyearName }} · {{ $generatedAt }}</p>
            @endif
        </div>
    @elseif ($firstReport)
        <div class="report-header">
            <h1>Leistungen</h1>
            <p class="report-subtitle">{{ $firstReport['course_title'] }}</p>
            <p class="muted">{{ $firstReport['school_name'] }} · Schuljahr {{ $firstReport['schoolyear_name'] }} · {{ $firstReport['generated_at'] }}</p>
        </div>
    @endif
    @forelse ($courseSections ?? [['reports' => $reports]] as $section)
        <section class="course-section">
            @if (isset($courseSections))
                <h2 class="course-heading">{{ $section['title'] }}</h2>
                @if ($section['reports'] === [])
                    <p class="empty-box">Keine Schüler:innen vorhanden.</p>
                @endif
            @endif
            @foreach ($section['reports'] as $report)
                @php($studentHeading = isset($courseSections) ? 'h3' : 'h2')
                <{{ $studentHeading }} class="student-header">{{ $report['student_name'] }}@if ($report['student_class'] ?? '') <span class="muted">· {{ $report['student_class'] }}</span>@endif</{{ $studentHeading }}>

                @php($entryRows = collect())
                @for ($semester = 1; $semester <= $report['semester_count']; $semester++)
                    @php(
                        $entryRows = $entryRows->merge(
                            $report['entries_by_semester']->get($semester, collect())->map(
                                fn ($entry) => array_merge($entry, ['semester_label' => (string) $semester])
                            )
                        )
                    )
                @endfor

                <div class="report-table">
                    @if ($entryRows->isEmpty())
                        <div class="empty-box">Keine Leistungen vorhanden.</div>
                    @else
                        <table>
                            <thead>
                                <tr>
                                    <th style="width: 5%;" title="Semester">S</th>
                                    <th style="width: 10%;">Datum</th>
                                    <th style="width: 32%;">Eintrag / Arbeit</th>
                                    <th style="width: 12%;">Bewertung</th>
                                    <th>Beschreibung</th>
                                </tr>
                            </thead>
                            <tbody>
                                @foreach ($entryRows as $entry)
                                    <tr>
                                        <td>{{ $entry['semester_label'] }}</td>
                                        <td>{{ $entry['date'] ?: '-' }}</td>
                                        <td>
                                            @if ($entry['work_title'] !== '')
                                                <strong>{{ $entry['work_title'] }}</strong><br>
                                                <span class="muted">{{ $entry['type_label'] }}</span>
                                            @else
                                                {{ $entry['type_label'] }}
                                            @endif
                                        </td>
                                        <td>{{ $entry['grade'] !== '' ? $entry['grade'] : 'Offen' }}</td>
                                        <td class="entry-description">{{ $entry['description'] }}</td>
                                    </tr>
                                @endforeach
                            </tbody>
                        </table>
                    @endif
                </div>
                @include('pdfs.teachingPointAdjustments', ['pointsAdjustments' => $report['points_adjustments'] ?? []])
            @endforeach
        </section>
    @empty
        <p class="empty-box">Keine Kurse vorhanden.</p>
    @endforelse
</body>
</html>
