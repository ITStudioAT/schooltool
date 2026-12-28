<?php

namespace App\Services;

use Brick\Math\BigRational;
use Brick\Math\Exception\NumberFormatException;
use Brick\Math\RoundingMode;

class TeachingProposedGradeCalculator
{
    private const POINT_MODES = ['at_50', 'over_50', 'custom_percent', 'custom_points'];

    private const PRESET_THRESHOLDS = [1 => '87.5', 2 => '75', 3 => '62.5', 4 => '50'];

    private const PERIOD_BLOCKER_CODES = ['invalid_period', 'unassigned_date', 'duplicate_work'];

    private const EXAM_GRADING_ROWS = [
        'low-five' => ['label' => 'Schlechter Fünfer (unter 25 %)', 'grades' => [4, 4, 4, 5, 5]],
        'five' => ['label' => 'Normaler Fünfer (ab 25 %)', 'grades' => [3, 4, 4, 4, 5]],
        '4' => ['label' => 'Note 4', 'grades' => [3, 3, 3, 4, 4]],
        '3' => ['label' => 'Note 3', 'grades' => [2, 2, 3, 3, 4]],
        '2' => ['label' => 'Note 2', 'grades' => [1, 2, 2, 3, 3]],
        '1' => ['label' => 'Note 1', 'grades' => [1, 1, 2, 2, 2]],
    ];

    /**
     * @param  list<array<string, mixed>>  $periods
     * @param  array<string, mixed>  $area
     * @param  list<array<string, mixed>>  $definitions  Already filtered Benotung definitions of the area (e.g. model toArray()).
     * @return array{periods: list<array{result: int|null, result_exact: string|null, status: string, trace: array, issues: array}>, year: array{result: int|null, result_exact: string|null, status: string, trace: array, issues: array}|null}
     */
    public function calculate(array $periods, array $area, array $definitions, bool $includeYear): array
    {
        $semesterCount = (int) ($area['semester_count'] ?? 1);
        $splitYear = $semesterCount > 1;
        $drafts = array_values(array_filter($area['partial_note_drafts'] ?? [], 'is_array'));
        $definitionsById = [];
        foreach ($definitions as $definition) {
            if (is_array($definition) && isset($definition['id'])) {
                $definitionsById[(string) $definition['id']] = $definition;
            }
        }

        $examDraftIds = [];
        $examIds = [];
        foreach ($drafts as $index => $draft) {
            if ($this->isCourseExamDraft($draft, $definitionsById)) {
                $examDraftIds[$index] = true;
                foreach ($draft['entry_definition_ids'] as $id) {
                    $examIds[(string) $id] = true;
                }
            }
        }
        $baseDrafts = [];
        foreach ($drafts as $index => $draft) {
            if (! isset($examDraftIds[$index])) {
                $baseDrafts[] = $draft;
            }
        }

        $examRows = $this->courseExamRows($periods, $examIds);
        $hasRecordedExam = $examRows !== [];
        $periodInternals = [];
        foreach (array_values($periods) as $index => $period) {
            $period = is_array($period) ? $period : [];
            $semesterNumber = (int) ($period['semester'] ?? ($splitYear ? $index + 1 : 1));
            $label = $splitYear ? "{$semesterNumber}. Semester" : 'Schuljahr';
            $internal = $this->calculatePeriod($period, $label, $baseDrafts, $definitionsById, $examIds, $hasRecordedExam);
            if (! $splitYear) {
                $internal = $this->applyCourseExam($internal, $examRows, $internal['points']);
            }
            $internal['semester_number'] = $semesterNumber;
            $periodInternals[] = $internal;
        }

        $year = null;
        if ($includeYear) {
            if (! $splitYear) {
                $yearInternal = $periodInternals[0] ?? $this->emptyResult('Schuljahr');
            } else {
                $yearBase = $this->proposedYear($periodInternals, $area, $hasRecordedExam);
                $allPoints = array_merge(...array_map(fn (array $period): array => $period['points'], $periodInternals));
                $yearInternal = $this->applyCourseExam($yearBase, $examRows, $allPoints);
            }
            $year = $this->publicShape($yearInternal);
        }

        return [
            'periods' => array_map(fn (array $period): array => $this->publicShape($period), $periodInternals),
            'year' => $year,
        ];
    }

    /** @param array<string, mixed> $draft */
    private function isCourseExamDraft(array $draft, array $definitionsById): bool
    {
        $ids = $draft['entry_definition_ids'] ?? null;
        if (($draft['mode'] ?? null) !== 'direct_grade' || ! is_array($ids) || count($ids) !== 1) {
            return false;
        }
        $definition = $definitionsById[(string) $ids[0]] ?? null;
        if ($definition === null) {
            return false;
        }

        return $this->isExamName($definition['name'] ?? null) || $this->isExamName($definition['short_name'] ?? null);
    }

    private function isExamName(mixed $name): bool
    {
        return is_string($name) && mb_strtolower(trim($name), 'UTF-8') === 'prüfung';
    }

    private function isRecordedAssessment(array $entry): bool
    {
        return ($entry['status'] ?? null) !== 'ignored' && trim((string) ($entry['raw_value'] ?? '')) !== '';
    }

    /** @param list<array<string, mixed>> $periods */
    private function courseExamRows(array $periods, array $examIds): array
    {
        if ($examIds === []) {
            return [];
        }
        $rows = [];
        foreach ($periods as $period) {
            if (! is_array($period)) {
                continue;
            }
            foreach ($this->reportTypes($period) as $type) {
                if (! isset($examIds[(string) $type['id']])) {
                    continue;
                }
                foreach ($type['entries'] ?? [] as $entry) {
                    if (is_array($entry) && $this->isRecordedAssessment($entry)) {
                        $rows[] = $entry;
                    }
                }
            }
        }

        return $rows;
    }

    /** @return list<array<string, mixed>> */
    private function reportTypes(array $period): array
    {
        $types = [];
        foreach ($period['parts'] ?? [] as $part) {
            if (! is_array($part)) {
                continue;
            }
            foreach ($part['types'] ?? [] as $type) {
                if (is_array($type) && isset($type['id'])) {
                    $types[(string) $type['id']] = $type;
                }
            }
        }
        foreach ($period['unassigned_types'] ?? [] as $type) {
            if (is_array($type) && isset($type['id'])) {
                $types[(string) $type['id']] = $type;
            }
        }

        return array_values($types);
    }

    /** @param array<string, mixed>|null $type */
    private function availableRows(?array $type): array
    {
        if ($type === null) {
            return [];
        }

        return array_values(array_filter(
            $type['entries'] ?? [],
            fn ($row): bool => is_array($row) && ($row['status'] ?? null) !== 'ignored',
        ));
    }

    /**
     * @return array<string, mixed> Internal period result including exact value and evaluated points.
     */
    private function calculatePeriod(array $period, string $label, array $drafts, array $definitionsById, array $examIds, bool $hasRecordedExam): array
    {
        $types = $this->reportTypes($period);
        $typesById = [];
        foreach ($types as $type) {
            $typesById[(string) $type['id']] = $type;
        }
        $rowsFor = fn (string $id): array => $this->availableRows($typesById[$id] ?? null);

        $issues = $this->periodBlockerIssues($period);
        $hasPeriodBlocker = $issues !== [];
        $details = [];
        $available = [];
        $changes = [];
        $pointsById = [];
        $pointDraftSummaries = [];
        $evaluatedPoints = [];

        $pointDraftIds = [];
        foreach ($drafts as $draft) {
            if (in_array($draft['mode'] ?? null, self::POINT_MODES, true) && isset($draft['id'])) {
                $pointDraftIds[(string) $draft['id']] = true;
            }
        }

        foreach ($drafts as $draft) {
            $mode = (string) ($draft['mode'] ?? '');
            if ($mode === 'draft_group') {
                continue;
            }
            $name = (string) ($draft['name'] ?? 'Teilnote');
            $entryIds = is_array($draft['entry_definition_ids'] ?? null) ? $draft['entry_definition_ids'] : [];
            $missingDefinition = false;
            foreach ($entryIds as $id) {
                if (! isset($definitionsById[(string) $id])) {
                    $missingDefinition = true;
                    break;
                }
            }
            if ($entryIds === [] || $missingDefinition) {
                $this->appendIssue($issues, $this->issue('draft_assignment_missing', "{$name}: Die Zuordnung der Leistungsarten fehlt."));

                continue;
            }

            $rows = [];
            foreach ($entryIds as $id) {
                array_push($rows, ...$rowsFor((string) $id));
            }
            if ($rows === []) {
                continue;
            }

            if (in_array($mode, self::POINT_MODES, true)) {
                $points = $this->pointsForDraft($entryIds, $definitionsById, $rowsFor);
                if ($points !== null && isset($draft['id'])) {
                    $pointsById[(string) $draft['id']] = ['draft' => $draft, 'achieved' => $points['achieved'], 'maximum' => $points['maximum']];
                } elseif ($points === null) {
                    $this->appendIssue($issues, $this->issue('draft_points_invalid', "{$name}: Punkte oder erreichbare Höchstwerte fehlen oder sind ungültig."));
                }

                continue;
            }

            if ($mode === 'sign_adjust') {
                $balance = $this->balanceForDraft($entryIds, $definitionsById, $rowsFor);
                $percent = $this->decimal($draft['adjustment_percent'] ?? null);
                $target = (string) ($draft['target_partial_note_id'] ?? '');
                // adjustment_method keeps its stored key; adjustment_percent is expressed in percentage points.
                if ($balance !== null && $percent !== null && $percent->compareTo(0) > 0 && $percent->compareTo(100) <= 0
                    && ($draft['adjustment_method'] ?? null) === 'earned_points_percent' && isset($pointDraftIds[$target])) {
                    $changes[] = ['name' => $name, 'target' => $target, 'maximumFraction' => $balance->multipliedBy($percent)->dividedBy(100)];
                } else {
                    $this->appendIssue($issues, $this->issue('draft_adjustment_invalid', "{$name}: Der Saldo oder die Anpassungsregel ist nicht auswertbar."));
                }

                continue;
            }

            $balance = $mode === 'sign_grade' ? $this->balanceForDraft($entryIds, $definitionsById, $rowsFor) : null;
            $directGrade = $mode === 'direct_grade' && count($rows) === 1 ? (string) ($rows[0]['raw_value'] ?? '') : '';
            $grade = null;
            if ($balance !== null) {
                $grade = $this->thresholdGrade($balance, $draft['thresholds'] ?? null);
            } elseif (preg_match('/\A[1-5]\z/D', $directGrade) === 1) {
                $grade = (int) $directGrade;
            }

            if ($grade !== null) {
                $available[] = ['draft' => $draft, 'value' => BigRational::of($grade)];
                $details[] = $balance !== null
                    ? "{$name}: Saldo {$this->display($balance)} → Note {$grade}"
                    : "{$name}: Note {$grade}";
            } else {
                $message = $mode === 'direct_grade'
                    ? "{$name}: Für die direkte Note wird genau eine Standardnote benötigt."
                    : "{$name}: Der Saldo oder die Notengrenzen sind nicht auswertbar.";
                $this->appendIssue($issues, $this->issue('draft_grade_invalid', $message));
            }
        }

        foreach ($pointsById as $id => $entry) {
            $draft = $entry['draft'];
            $name = (string) ($draft['name'] ?? 'Teilnote');
            $mode = (string) ($draft['mode'] ?? '');
            $achieved = $entry['achieved'];
            $maximum = $entry['maximum'];
            $adjustments = array_values(array_filter($changes, fn (array $change): bool => $change['target'] === $id));

            $delta = BigRational::of(0);
            $adjustmentNames = [];
            foreach ($adjustments as $adjustment) {
                $delta = $delta->plus($maximum->multipliedBy($adjustment['maximumFraction']));
                $adjustmentNames[] = $adjustment['name'];
            }
            $adjusted = $achieved->plus($delta);
            $bounded = $adjusted->compareTo(0) < 0 ? BigRational::of(0) : ($adjusted->compareTo($maximum) > 0 ? $maximum : $adjusted);
            $percentage = $bounded->multipliedBy(100)->dividedBy($maximum);

            $isCustom = in_array($mode, ['custom_points', 'custom_percent'], true);
            $grade = $this->thresholdGrade(
                $mode === 'custom_points' ? $bounded : $percentage,
                $isCustom ? ($draft['thresholds'] ?? null) : self::PRESET_THRESHOLDS,
                $mode === 'over_50',
            );
            if ($grade === null) {
                $this->appendIssue($issues, $this->issue('draft_thresholds_invalid', "{$name}: Die Notengrenzen sind nicht auswertbar."));

                continue;
            }

            $available[] = ['draft' => $draft, 'value' => BigRational::of($grade)];
            if (! $hasPeriodBlocker) {
                $evaluatedPoints[] = ['achieved' => $bounded, 'maximum' => $maximum];
            }

            $before = ['achieved' => $achieved, 'maximum' => $maximum];
            $after = ['achieved' => $bounded, 'maximum' => $maximum];
            $quote = $adjustments !== []
                ? $this->pointsAdjustmentLabel($before, $after, implode(', ', $adjustmentNames))
                : $this->pointsLabel($after);
            $details[] = "{$name}: {$quote} · Note {$grade}";
            $pointDraftSummaries[] = [
                'draft_id' => (string) $draft['id'],
                'name' => $name,
                'mode' => $mode,
                'achieved_exact' => (string) $bounded,
                'maximum_exact' => (string) $maximum,
                'percentage' => $percentage->toScale(2, RoundingMode::HalfUp)->toFloat(),
                'grade' => $grade,
                'adjustments' => $adjustmentNames,
            ];
        }

        foreach ($changes as $change) {
            if (! isset($pointsById[$change['target']])) {
                $details[] = "{$change['name']}: Ohne Punkte in der Zielteilnote nicht angewandt.";
            }
        }

        $claimed = [];
        $root = [];
        foreach ($drafts as $group) {
            if (($group['mode'] ?? null) !== 'draft_group') {
                continue;
            }
            $members = [];
            foreach ($group['member_ids'] ?? [] as $memberId) {
                $members[(string) $memberId] = true;
            }
            $results = [];
            $selectedIds = [];
            foreach ($available as $candidate) {
                $candidateId = (string) $candidate['draft']['id'];
                if (isset($members[$candidateId]) && ! isset($claimed[$candidateId])) {
                    $results[] = ['value' => $candidate['value'], 'weight' => $this->draftWeight($candidate['draft'])];
                    $selectedIds[] = $candidateId;
                }
            }
            foreach ($selectedIds as $selectedId) {
                $claimed[$selectedId] = true;
            }

            $groupResult = $this->weightedMean($results);
            if ($groupResult !== null) {
                $weight = $this->draftWeight($group);
                $name = (string) ($group['name'] ?? 'Gruppe');
                $root[] = ['id' => (string) ($group['id'] ?? ''), 'name' => $name, 'value' => $groupResult, 'weight' => $weight];
                $details[] = "{$name}: gewichteter Rechenwert {$this->display($groupResult)}";
            }
        }

        foreach ($available as $candidate) {
            $draftId = (string) $candidate['draft']['id'];
            if (! isset($claimed[$draftId])) {
                $root[] = [
                    'id' => $draftId,
                    'name' => (string) ($candidate['draft']['name'] ?? 'Teilnote'),
                    'value' => $candidate['value'],
                    'weight' => $this->draftWeight($candidate['draft']),
                ];
            }
        }

        $assigned = $examIds;
        foreach ($drafts as $draft) {
            foreach ($draft['entry_definition_ids'] ?? [] as $id) {
                $assigned[(string) $id] = true;
            }
        }
        $unassignedTypes = array_values(array_filter($types, fn (array $type): bool => ! isset($assigned[(string) $type['id']])));
        $assignedTypes = array_values(array_filter($types, fn (array $type): bool => isset($assigned[(string) $type['id']])));
        foreach ($this->performanceLines($unassignedTypes) as $line) {
            $details[] = "{$line} (keiner neuen Teilnote zugeordnet)";
        }
        array_push($details, ...$this->performanceLines($assignedTypes));

        if ($drafts === [] && $examIds === []) {
            $this->appendIssue($issues, $this->issue('missing_setup', 'Für diesen Eintragsbereich ist noch keine neue Berechnung eingerichtet.'));
        }

        $value = $issues !== [] ? null : $this->weightedMean($root);
        $grade = $value !== null ? $this->displayGrade($value) : null;

        $rootById = [];
        foreach ($root as $contributor) {
            $rootById[$contributor['id']] = $contributor;
        }
        $arranged = [];
        $seenDraftIds = [];
        foreach ($drafts as $draft) {
            $id = (string) ($draft['id'] ?? '');
            if (! isset($seenDraftIds[$id]) && isset($rootById[$id])) {
                $seenDraftIds[$id] = true;
                $arranged[] = $rootById[$id];
            }
        }

        $trace = [
            'method' => 'proposed_part_weighting',
            'rule_label' => 'Gewichteter Mittelwert der neuen Teilnoten aus exakten Notenwerten (Endnote kaufmännisch gerundet)',
            'label' => $label,
            'contributors' => $this->contributorTraces($arranged),
            'details' => $details,
        ];
        if ($value !== null) {
            $title = $hasRecordedExam ? 'Grundnote' : ($label === 'Schuljahr' ? 'Gesamtnote' : 'Semesternote');
            $trace['calculation'] = $this->weightedCalculationLabel($arranged, $value, $title, $grade);
        }
        $pointsSummary = $this->pointsSummary($evaluatedPoints);
        if ($pointsSummary !== null) {
            $trace['points'] = $pointsSummary;
        }
        if ($pointDraftSummaries !== []) {
            $trace['point_drafts'] = $pointDraftSummaries;
        }

        return [
            'result' => $grade,
            'result_exact' => $value !== null ? (string) $value : null,
            'status' => $issues !== [] ? 'incomplete' : ($value !== null ? 'complete' : 'empty'),
            'trace' => $trace,
            'issues' => $issues,
            'value' => $value,
            'points' => $evaluatedPoints,
        ];
    }

    private function proposedYear(array $periodInternals, array $area, bool $hasRecordedExam): array
    {
        $weights = [$this->decimal($area['semester_1_weight'] ?? null), $this->decimal($area['semester_2_weight'] ?? null)];
        $invalidWeights = false;
        $weightSum = BigRational::of(0);
        foreach ($weights as $weight) {
            if ($weight === null || $weight->compareTo(0) < 0) {
                $invalidWeights = true;
            } else {
                $weightSum = $weightSum->plus($weight);
            }
        }

        $grades = array_map(fn (array $period) => $period['value'], $periodInternals);
        $missingPeriod = in_array(null, $grades, true) || count($periodInternals) !== 2;

        if ($missingPeriod || $invalidWeights || $weightSum->compareTo(0) === 0) {
            return [
                'result' => null,
                'result_exact' => null,
                'status' => 'incomplete',
                'trace' => [
                    'method' => 'semester_weighting',
                    'rule_label' => 'Jahresnote aus den beiden gewichteten Semesterwerten',
                ],
                'issues' => [$this->issue('year_prerequisites', 'Für die Gesamtnote werden zwei berechenbare Semester und gültige Semestergewichte benötigt.')],
                'value' => null,
            ];
        }

        $contributors = [];
        foreach ($periodInternals as $index => $period) {
            $semesterNumber = $period['semester_number'] ?? ($index + 1);
            $weight = $weights[$semesterNumber === 2 ? 1 : 0];
            $contributors[] = [
                'id' => "semester-{$semesterNumber}",
                'name' => ($period['trace']['label'] ?? "{$semesterNumber}. Semester"),
                'value' => $period['value'],
                'weight' => $weight,
            ];
        }
        $value = $this->weightedMean($contributors);
        $grade = $value !== null ? $this->displayGrade($value) : null;
        $title = $hasRecordedExam ? 'Jahresgrundnote' : 'Jahresnote';
        $trace = [
            'method' => 'semester_weighting',
            'rule_label' => "{$title} aus gewichteten exakten Semesterrechenwerten",
            'contributors' => $this->contributorTraces($contributors),
        ];
        if ($value !== null) {
            $trace['calculation'] = $this->weightedCalculationLabel($contributors, $value, $title, $grade);
        }

        return [
            'result' => $grade,
            'result_exact' => $value !== null ? (string) $value : null,
            'status' => $value !== null ? 'complete' : 'incomplete',
            'trace' => $trace,
            'issues' => [],
            'value' => $value,
            'points' => [],
        ];
    }

    private function applyCourseExam(array $base, array $rows, array $points): array
    {
        if ($rows === []) {
            return $base;
        }

        $unavailable = function (string $code, string $message) use ($base): array {
            $result = $base;
            $result['result'] = null;
            $result['result_exact'] = null;
            $result['status'] = 'incomplete';
            $result['value'] = null;
            $result['issues'][] = $this->issue($code, $message);

            return $result;
        };

        $raw = trim((string) ($rows[0]['raw_value'] ?? ''));
        if (count($rows) !== 1 || preg_match('/\A[1-5]\z/D', $raw) !== 1) {
            return $unavailable('exam_invalid_grade', 'Die Prüfungstabelle braucht genau eine gültige Prüfungsnote im Schuljahr.');
        }
        if ($base['result'] === null) {
            return $unavailable('exam_missing_base_grade', 'Für die Prüfungstabelle fehlt eine berechenbare Grundnote.');
        }

        $baseGrade = $base['result'];
        $examGrade = (int) $raw;
        $ruleKey = (string) $baseGrade;
        $rule = self::EXAM_GRADING_ROWS[$ruleKey] ?? null;

        if ($baseGrade === 5) {
            $achieved = BigRational::of(0);
            $maximum = BigRational::of(0);
            foreach ($points as $entry) {
                $achieved = $achieved->plus($entry['achieved']);
                $maximum = $maximum->plus($entry['maximum']);
            }

            if ($maximum->compareTo(0) > 0) {
                $ruleKey = $achieved->multipliedBy(4)->compareTo($maximum) < 0 ? 'low-five' : 'five';
                $rule = self::EXAM_GRADING_ROWS[$ruleKey];
            } else {
                $low = self::EXAM_GRADING_ROWS['low-five']['grades'];
                $normal = self::EXAM_GRADING_ROWS['five']['grades'];
                if ($low[$examGrade - 1] !== $normal[$examGrade - 1]) {
                    return $unavailable('exam_five_points_missing', 'Für die Prüfungstabelle fehlt die Punktequote zur Unterscheidung der beiden Fünferstufen.');
                }
                $ruleKey = 'five';
                $rule = ['label' => 'Note 5 (beide Stufen ergeben dieselbe Note)', 'grades' => $normal];
            }
        }

        $grade = $rule['grades'][$examGrade - 1];
        $decision = "Prüfungstabelle: {$rule['label']} + Prüfungsnote {$examGrade} → Gesamtnote {$grade}. Die Prüfung wird nicht gewichtet.";
        $base['trace']['rule_label'] = 'Grundnote aus neuer Berechnung, abschließend Prüfungstabelle ohne Gewichtung der Prüfung';
        $base['trace']['exam_decision'] = $decision;
        $base['trace']['exam'] = [
            'rule' => $ruleKey,
            'rule_label' => $rule['label'],
            'base_grade' => $baseGrade,
            'exam_grade' => $examGrade,
            'result' => $grade,
        ];
        $base['result'] = $grade;
        $base['result_exact'] = null;
        $base['status'] = 'complete';
        $base['value'] = null;

        return $base;
    }

    private function periodBlockerIssues(array $period): array
    {
        $issues = [];
        foreach ($period['issues'] ?? [] as $issue) {
            if (is_array($issue) && in_array($issue['code'] ?? null, self::PERIOD_BLOCKER_CODES, true)) {
                $this->appendIssue($issues, [
                    'code' => (string) $issue['code'],
                    'message' => (string) ($issue['message'] ?? $issue['code']),
                    'severity' => (string) ($issue['severity'] ?? 'error'),
                ]);
            }
        }
        foreach ($period['excluded_entries'] ?? [] as $entry) {
            if (! is_array($entry)) {
                continue;
            }
            foreach ($entry['issues'] ?? [] as $issue) {
                if (is_array($issue) && ($issue['code'] ?? null) === 'duplicate_work') {
                    $this->appendIssue($issues, [
                        'code' => 'duplicate_work',
                        'message' => (string) ($issue['message'] ?? 'Doppelte Arbeit'),
                        'severity' => (string) ($issue['severity'] ?? 'error'),
                    ]);
                }
            }
        }

        return $issues;
    }

    private function appendIssue(array &$issues, array $issue): void
    {
        foreach ($issues as $existing) {
            if ($existing['code'] === $issue['code'] && $existing['message'] === $issue['message']) {
                return;
            }
        }
        $issues[] = $issue;
    }

    private function issue(string $code, string $message): array
    {
        return ['code' => $code, 'message' => $message, 'severity' => 'error'];
    }

    private function pointsForDraft(array $entryIds, array $definitionsById, callable $rowsFor): ?array
    {
        $achieved = BigRational::of(0);
        $maximum = BigRational::of(0);
        foreach ($entryIds as $id) {
            $limit = $this->decimal($definitionsById[(string) $id]['maximum_points'] ?? null);
            foreach ($rowsFor((string) $id) as $row) {
                $value = $this->decimal($row['raw_value'] ?? null);
                if ($limit === null || $limit->compareTo(0) <= 0 || $value === null
                    || $value->compareTo(0) < 0 || $value->compareTo($limit) > 0) {
                    return null;
                }
                $achieved = $achieved->plus($value);
                $maximum = $maximum->plus($limit);
            }
        }

        return ['achieved' => $achieved, 'maximum' => $maximum];
    }

    private function balanceForDraft(array $entryIds, array $definitionsById, callable $rowsFor): ?BigRational
    {
        $sum = BigRational::of(0);
        $count = 0;
        foreach ($entryIds as $id) {
            $entry = $definitionsById[(string) $id] ?? null;
            if ($entry === null) {
                return null;
            }
            foreach ($rowsFor((string) $id) as $row) {
                $value = $this->simulationSignValue($entry, $row['raw_value'] ?? null);
                if ($value === null) {
                    return null;
                }
                $sum = $sum->plus($value);
                $count++;
            }
        }

        return $count > 0 ? $sum : null;
    }

    /** Rules from gradingSimulation.js (simulationSignValue / simulationSignBalance). */
    private function simulationSignValue(array $entry, mixed $raw): ?BigRational
    {
        $property = trim((string) ($raw ?? ''));
        $signs = str_replace('−', '-', $property);
        if ($signs === '+') {
            return BigRational::of(1);
        }
        if ($signs === '-') {
            return BigRational::of(-1);
        }

        if (($entry['properties_mode'] ?? null) === 'plus_minus') {
            $scale = $this->effectiveSignScale($entry);
            if (is_array($scale)) {
                foreach ($scale as $option) {
                    if (is_array($option) && ($option['property'] ?? null) === $property) {
                        return $this->decimal($option['evaluation'] ?? null);
                    }
                }
            }
        }

        if ($signs === '0') {
            return BigRational::of(0);
        }
        if ($signs === '~') {
            return BigRational::of('0.5');
        }
        if (preg_match('/\A\+{1,50}\z/D', $signs) === 1) {
            return BigRational::of(strlen($signs));
        }
        if (preg_match('/\A-{1,50}\z/D', $signs) === 1) {
            return BigRational::of(-strlen($signs));
        }

        return null;
    }

    /**
     * Supports explicit sign_scale arrays as well as plain Eloquent toArray() attributes
     * (fixed_properties + property_evaluations, see TeachingEntryDefinition::signScale()).
     */
    private function effectiveSignScale(array $entry): ?array
    {
        if (array_key_exists('sign_scale', $entry)) {
            return is_array($entry['sign_scale']) ? $entry['sign_scale'] : null;
        }
        if (($entry['properties_mode'] ?? null) !== 'plus_minus'
            || (isset($entry['category']) && $entry['category'] !== 'Benotung')) {
            return null;
        }

        $fixed = is_array($entry['fixed_properties'] ?? null) ? $entry['fixed_properties'] : [];
        if (! in_array('+', $fixed, true) || ! in_array('-', $fixed, true)) {
            return null;
        }

        $evaluations = [];
        foreach ($entry['property_evaluations'] ?? [] as $item) {
            if (is_array($item) && isset($item['property']) && is_string($item['property'])) {
                $evaluations[$item['property']] = $item['evaluation'] ?? null;
            }
        }

        $scale = [];
        $seen = [];
        foreach ($fixed as $property) {
            if (! is_string($property) || $property === '+' || $property === '-' || isset($seen[$property])) {
                continue;
            }
            $seen[$property] = true;
            $raw = $evaluations[$property] ?? null;
            $value = match ($raw) {
                'positive' => 1,
                'negative' => -1,
                'neutral' => 0,
                default => (is_int($raw) || is_float($raw)) && is_finite((float) $raw) ? $raw : null,
            };
            if ($value === null) {
                continue;
            }
            $scale[] = ['property' => $property, 'evaluation' => $value];
        }

        return $scale;
    }

    private function thresholdGrade(BigRational $value, mixed $thresholds, bool $strictPass = false): ?int
    {
        if (is_object($thresholds)) {
            $thresholds = (array) $thresholds;
        }
        if (! is_array($thresholds)) {
            return null;
        }
        $limits = [];
        foreach ([1, 2, 3, 4] as $grade) {
            $limit = $this->decimal($thresholds[$grade] ?? null);
            if ($limit === null || ($limits !== [] && $limit->compareTo($limits[count($limits) - 1]) >= 0)) {
                return null;
            }
            $limits[] = $limit;
        }

        foreach ($limits as $index => $limit) {
            $comparison = $value->compareTo($limit);
            if ($comparison > 0 || ($comparison === 0 && ! ($strictPass && $index === 3))) {
                return $index + 1;
            }
        }

        return 5;
    }

    private function draftWeight(array $draft): BigRational
    {
        $value = $this->decimal($draft['weight'] ?? null);

        return $value !== null && $value->compareTo(0) > 0 && $value->compareTo(1000) <= 0 ? $value : BigRational::of(1);
    }

    /** @param list<array{value: BigRational, weight: BigRational}> $items */
    private function weightedMean(array $items): ?BigRational
    {
        $totalWeight = BigRational::of(0);
        $weighted = BigRational::of(0);
        foreach ($items as $item) {
            $totalWeight = $totalWeight->plus($item['weight']);
            $weighted = $weighted->plus($item['value']->multipliedBy($item['weight']));
        }

        return $totalWeight->compareTo(0) > 0 ? $weighted->dividedBy($totalWeight) : null;
    }

    private function displayGrade(BigRational $value): int
    {
        return $value->toScale(0, RoundingMode::HalfUp)->toInt();
    }

    /** Exact JSON-decimal parser equivalent to jsonDecimal() in gradingSimulation.js. */
    private function decimal(mixed $value): ?BigRational
    {
        if (! is_int($value) && ! is_float($value) && ! is_string($value)) {
            return null;
        }
        if (is_float($value) && ! is_finite($value)) {
            return null;
        }
        $text = str_replace(',', '.', trim((string) $value));
        if (preg_match('/\A(-?)(\d+)(?:\.(\d+))?(?:e([+-]?\d+))?\z/iD', $text, $matches) !== 1) {
            return null;
        }
        if (isset($matches[4]) && $matches[4] !== '' && abs((int) $matches[4]) > 10000) {
            return null;
        }

        try {
            return BigRational::of($text);
        } catch (NumberFormatException) {
            return null;
        }
    }

    private function display(BigRational $value): string
    {
        if ($value->compareTo(0) < 0) {
            return '−'.$this->display($value->negated());
        }
        $denominator = $value->getDenominator()->toInt();
        while ($denominator % 2 === 0) {
            $denominator = intdiv($denominator, 2);
        }
        while ($denominator % 5 === 0) {
            $denominator = intdiv($denominator, 5);
        }
        if ($denominator !== 1) {
            return (string) $value;
        }

        $decimal = $value->toScale(10, RoundingMode::Down);
        $trimmed = rtrim(rtrim((string) $decimal, '0'), '.');

        return str_replace('.', ',', $trimmed === '' || $trimmed === '-0' ? '0' : $trimmed);
    }

    private function calculationLabel(BigRational $value): string
    {
        $label = $this->display($value);
        if (! str_contains($label, '/')) {
            return $label;
        }

        return 'rund '.str_replace('.', ',', (string) round($value->toFloat(), 2));
    }

    private function weightedCalculationLabel(array $contributors, BigRational $value, string $title, ?int $grade): string
    {
        $totalWeight = BigRational::of(0);
        foreach ($contributors as $contributor) {
            $totalWeight = $totalWeight->plus($contributor['weight']);
        }
        $terms = [];
        foreach ($contributors as $contributor) {
            $share = $totalWeight->compareTo(0) > 0
                ? $contributor['weight']->multipliedBy(100)->dividedBy($totalWeight)
                : BigRational::of(0);
            $terms[] = "{$contributor['name']} {$this->calculationLabel($contributor['value'])} × {$this->calculationLabel($share)} % (Gewicht {$this->calculationLabel($contributor['weight'])})";
        }

        return "{$title}: ".implode(' + ', $terms)." = {$this->calculationLabel($value)}".($grade !== null ? " → Note {$grade}" : '');
    }

    private function pointsPercentage(array $points): ?float
    {
        $maximum = BigRational::of(0);
        $achieved = BigRational::of(0);
        foreach ($points as $point) {
            $maximum = $maximum->plus($point['maximum']);
            $achieved = $achieved->plus($point['achieved']);
        }
        if ($maximum->compareTo(0) === 0) {
            return null;
        }

        return $achieved->multipliedBy(100)->dividedBy($maximum)->toScale(2, RoundingMode::HalfUp)->toFloat();
    }

    private function percentageLabel(array $points): string
    {
        return str_replace('.', ',', (string) ($this->pointsPercentage([$points]) ?? 0)).' %';
    }

    private function pointsLabel(array $points): string
    {
        return "{$this->display($points['achieved'])} / {$this->display($points['maximum'])} Punkte ({$this->percentageLabel($points)})";
    }

    private function pointsAdjustmentLabel(array $before, array $after, string $source): string
    {
        $change = $after['achieved']->minus($before['achieved']);
        $sign = $change->compareTo(0) > 0 ? '+' : '';

        return "Vorher: {$this->pointsLabel($before)} → Nachher: {$this->pointsLabel($after)}"
            ." · Änderung: {$sign}{$this->display($change)} Punkte".($source !== '' ? " durch {$source}" : '');
    }

    private function pointsSummary(array $evaluatedPoints): ?array
    {
        if ($evaluatedPoints === []) {
            return null;
        }
        $achieved = BigRational::of(0);
        $maximum = BigRational::of(0);
        foreach ($evaluatedPoints as $entry) {
            $achieved = $achieved->plus($entry['achieved']);
            $maximum = $maximum->plus($entry['maximum']);
        }
        $percentage = $maximum->compareTo(0) > 0
            ? $achieved->multipliedBy(100)->dividedBy($maximum)->toScale(2, RoundingMode::HalfUp)->toFloat()
            : null;

        return [
            'achieved' => $achieved->toFloat(),
            'achieved_exact' => (string) $achieved,
            'maximum' => $maximum->toFloat(),
            'maximum_exact' => (string) $maximum,
            'percentage' => $percentage,
        ];
    }

    private function contributorTraces(array $contributors): array
    {
        return array_map(fn (array $contributor): array => [
            'id' => (string) $contributor['id'],
            'name' => (string) $contributor['name'],
            'value' => $contributor['value']->toFloat(),
            'value_exact' => (string) $contributor['value'],
            'weight' => $contributor['weight']->toFloat(),
            'weight_exact' => (string) $contributor['weight'],
            'configured_weight_exact' => (string) $contributor['weight'],
        ], $contributors);
    }

    private function performanceLines(array $types): array
    {
        $lines = [];
        foreach ($types as $type) {
            $entries = is_array($type['entries'] ?? null) ? $type['entries'] : [];
            if (($this->isExamName($type['name'] ?? null) || $this->isExamName($type['short_name'] ?? null))
                && ! array_filter($entries, fn ($entry): bool => is_array($entry) && $this->isRecordedAssessment($entry))) {
                continue;
            }
            $values = [];
            foreach ($entries as $entry) {
                if (! is_array($entry)) {
                    continue;
                }
                $rawValue = $entry['raw_value'] ?? null;
                $points = ($type['config']['properties_mode'] ?? null) === 'points' ? $this->decimal($rawValue) : null;
                $raw = $points !== null ? $this->display($points) : ($rawValue !== null ? (string) $rawValue : 'ohne Wert');
                $values[] = ($entry['status'] ?? null) === 'ignored' ? "{$raw} (nicht gewertet)" : $raw;
            }
            if ($values !== []) {
                $name = ($type['name'] ?? null) ?: (($type['short_name'] ?? null) ?: 'Leistungsart');
                $lines[] = "{$name}: ".implode(' · ', $values);
            }
        }

        return $lines;
    }

    private function emptyResult(string $label): array
    {
        return [
            'result' => null,
            'result_exact' => null,
            'status' => 'empty',
            'trace' => [
                'method' => 'proposed_part_weighting',
                'rule_label' => 'Noch keine Bewertungen für die neue Berechnung vorhanden',
                'label' => $label,
            ],
            'issues' => [],
            'value' => null,
            'points' => [],
        ];
    }

    private function publicShape(array $internal): array
    {
        return [
            'result' => $internal['result'],
            'result_exact' => $internal['result_exact'],
            'status' => $internal['status'],
            'trace' => $internal['trace'],
            'issues' => array_values($internal['issues']),
        ];
    }
}
