<?php

namespace App\Services;

use App\Models\NetworkTest;

class NetworkTestDocuments
{
    private const Sections = ['device' => 'Fragen zu Geräten', 'additional' => 'Weitere Fragen'];

    public function __construct(private NetworkTestAssessmentPdf $assessment, private NetworkTestService $tests) {}

    public function available(NetworkTest $test): array
    {
        $documents = [
            ['id' => 'angaben', 'label' => 'Angaben (Testdefinition)', 'format' => 'Markdown'],
            ['id' => 'beurteilungsgrundlage', 'label' => 'Beurteilungsgrundlage', 'format' => 'PDF'],
        ];
        if ($this->questionSections($test, solutions: true) !== []) {
            array_splice($documents, 1, 0, [['id' => 'musterloesungen', 'label' => 'Musterlösungen (Fragenpool)', 'format' => 'Markdown']]);
        }

        return $documents;
    }

    /** @return array{string, string, string} */
    public function build(NetworkTest $test, string $document): array
    {
        abort_unless(in_array($document, array_column($this->available($test), 'id'), true), 404);
        if ($document === 'beurteilungsgrundlage') {
            return [$this->assessment->render($test), NetworkTestAssessmentPdf::FILENAME, 'application/pdf'];
        }
        $solutions = $document === 'musterloesungen';
        $title = $solutions ? 'Musterlösungen aus dem gespeicherten Fragenpool' : 'Angaben aus der gespeicherten Testdefinition';
        $lines = ["# {$title}", $test->title,
            'Diese Fassung zeigt den gespeicherten Pool. Persönlich gezogene Aufgaben und Raumplanvarianten ergeben sich erst beim Test.'];
        if (! $solutions) {
            $roomTitle = array_column($this->tests->roomPlans(), 'title', 'id')[$test->room_plan] ?? 'Raumplan '.$test->room_plan;
            $lines[] = 'Dauer: '.$test->duration_minutes.' Minuten';
            $lines[] = '## Netzwerk bauen';
            $lines[] = $test->room_plan_mode === 'random' ? 'Der Raumplan wird pro Versuch zugeordnet.' : 'Raumplan: '.$roomTitle;
            $lines[] = 'Maximum: '.($test->points['build'] ?? 0).' Punkte';
            $steps = json_decode(file_get_contents(resource_path('js/pages/admin/teachingTools/networkRoomPlanTaskSteps.json')),
                true, flags: JSON_THROW_ON_ERROR);
            foreach ($steps as $step) {
                $lines[] = '### '.$step['title'];
                $lines[] = $step['text'];
            }
        }
        foreach ($this->questionSections($test, $solutions) as $section) {
            array_push($lines, ...$section);
        }

        return [implode("\n\n", $lines)."\n", ($solutions ? 'Musterloesungen' : 'Angaben').'-Netzwerktest-'.$test->id.'.md', 'text/markdown; charset=UTF-8'];
    }

    private function questionSections(NetworkTest $test, bool $solutions): array
    {
        $sections = [];
        foreach (self::Sections as $key => $label) {
            $count = $test->question_counts[$key] ?? 0;
            if ($count === 0) {
                continue;
            }
            $lines = ['## '.$label];
            if (! $solutions) {
                $lines[] = "Pro Versuch {$count} · Maximum: ".($test->points[$key] ?? 0).' Punkte';
            }
            foreach ($test->question_pools[$key] ?? [] as $question) {
                if (! filled($question['question'] ?? null) || ($solutions && ! filled($question['answer'] ?? null))) {
                    continue;
                }
                $lines[] = '- '.$question['question'].($solutions ? "\n  Musterlösung: ".$question['answer'] : '');
            }
            if (count($lines) > ($solutions ? 1 : 2)) {
                $sections[] = $lines;
            } elseif (! $solutions) {
                $sections[] = [...$lines, 'Für diesen Bereich ist kein Fragenpool in dieser Fassung gespeichert.'];
            }
        }

        return $sections;
    }
}
