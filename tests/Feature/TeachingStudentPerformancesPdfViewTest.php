<?php

it('renders the performance table with semester numbers, work details and grades', function () {
    $html = view('pdfs.teachingStudentPerformances', ['report' => [
        'course_title' => 'Beispielkurs',
        'school_name' => 'Testschule',
        'schoolyear_name' => '2026/27',
        'generated_at' => '20.12.2026',
        'student_name' => 'Testperson',
        'student_class' => '2A',
        'semester_count' => 2,
        'entries_by_semester' => collect([
            1 => collect([[
                'date' => '11.11.',
                'type_label' => 'Aufgabe',
                'work_title' => 'Beispielarbeit',
                'grade' => 'Gut',
                'description' => 'Abgegeben',
            ]]),
            2 => collect([[
                'date' => '25.02.',
                'type_label' => 'Mitarbeit',
                'work_title' => '',
                'grade' => '',
                'description' => 'Ergebnis ausständig',
            ]]),
        ]),
    ]])->render();

    $document = new DOMDocument;
    $document->loadHTML($html, LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING);
    $xpath = new DOMXPath($document);
    $headings = array_map(fn (DOMNode $element): string => trim($element->textContent), iterator_to_array($xpath->query('//table/thead/tr/th')));
    $text = fn (string $query): string => trim((string) $xpath->evaluate("string($query)"));

    expect($headings)->toBe(['S', 'Datum', 'Eintrag / Arbeit', 'Bewertung', 'Beschreibung'])
        ->and($text('//table/thead/tr/th[1]/@title'))->toBe('Semester')
        ->and($text('//table/tbody/tr[1]/td[1]'))->toBe('1')
        ->and($text('//table/tbody/tr[1]/td[3]/strong'))->toBe('Beispielarbeit')
        ->and($text('//table/tbody/tr[1]/td[4]'))->toBe('Gut')
        ->and($text('//table/tbody/tr[2]/td[1]'))->toBe('2')
        ->and($text('//table/tbody/tr[2]/td[3]'))->toBe('Mitarbeit')
        ->and($text('//table/tbody/tr[2]/td[4]'))->toBe('Offen')
        ->and($text('//h1'))->toBe('Leistungen')
        ->and($text('//p[@class="report-subtitle"]'))->toBe('Beispielkurs')
        ->and($text('//h2'))->toBe('Testperson · 2A')
        ->and($html)->not->toContain('Zusammenfassung', 'Kategoriebewertungen');
});
