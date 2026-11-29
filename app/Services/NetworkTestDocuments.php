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
            ['id' => 'angaben', 'label' => 'Angaben (Testdefinition)', 'format' => 'PDF'],
            ['id' => 'beurteilungsgrundlage', 'label' => 'Beurteilungsgrundlage', 'format' => 'PDF'],
        ];
        if ($this->questionSections($test, solutions: true) !== []) {
            array_splice($documents, 1, 0, [['id' => 'musterloesungen', 'label' => 'Musterlösungen (Fragenpool)', 'format' => 'PDF']]);
        }

        return $documents;
    }

    /** @return array{string, string} */
    public function build(NetworkTest $test, string $document): array
    {
        abort_unless(in_array($document, array_column($this->available($test), 'id'), true), 404);
        if ($document === 'beurteilungsgrundlage') {
            return [$this->assessment->render($test), NetworkTestAssessmentPdf::FILENAME];
        }

        $solutions = $document === 'musterloesungen';
        $bytes = $this->assessment->renderDocument($test, [
            'title' => $solutions ? 'Musterlösungen aus dem gespeicherten Fragenpool' : 'Angaben aus der gespeicherten Testdefinition',
            'practice' => $solutions ? null : $this->practice($test),
            'sections' => $this->questionSections($test, $solutions),
            'solutions' => $solutions,
        ]);

        return [$bytes, ($solutions ? 'Musterloesungen' : 'Angaben').'-Netzwerktest-'.$test->id.'.pdf'];
    }

    private function practice(NetworkTest $test): array
    {
        $roomTitle = array_column($this->tests->roomPlans(), 'title', 'id')[$test->room_plan] ?? 'Raumplan '.$test->room_plan;

        return [
            'room' => $test->room_plan_mode === 'random' ? 'Der Raumplan wird pro Versuch zugeordnet.' : 'Raumplan: '.$roomTitle,
            'points' => $test->points['build'] ?? 0,
            'steps' => json_decode(file_get_contents(resource_path('js/pages/admin/teachingTools/networkRoomPlanTaskSteps.json')),
                true, flags: JSON_THROW_ON_ERROR),
        ];
    }

    private function questionSections(NetworkTest $test, bool $solutions): array
    {
        $sections = [];
        foreach (self::Sections as $key => $label) {
            $count = $test->question_counts[$key] ?? 0;
            if ($count === 0) {
                continue;
            }
            $questions = [];
            foreach ($test->question_pools[$key] ?? [] as $question) {
                if (! filled($question['question'] ?? null) || ($solutions && ! filled($question['answer'] ?? null))) {
                    continue;
                }
                $questions[] = [
                    'question' => $question['question'],
                    'answer' => $solutions ? $question['answer'] : null,
                ];
            }
            if (! $solutions || $questions !== []) {
                $sections[] = [
                    'label' => $label,
                    'count' => $count,
                    'points' => $test->points[$key] ?? 0,
                    'questions' => $questions,
                ];
            }
        }

        return $sections;
    }
}
