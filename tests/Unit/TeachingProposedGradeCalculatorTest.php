<?php

use App\Services\TeachingProposedGradeCalculator;

function tpgcDefinitions(): array
{
    return [
        ['id' => 1, 'teaching_entry_area_id' => 12, 'category' => 'Benotung', 'name' => 'Test', 'short_name' => 'T', 'properties_mode' => 'points', 'maximum_points' => 100],
        ['id' => 2, 'teaching_entry_area_id' => 12, 'category' => 'Benotung', 'name' => 'Mitarbeit', 'short_name' => 'M', 'properties_mode' => 'plus_minus', 'sign_scale' => [['property' => '++', 'evaluation' => 1.5]]],
        ['id' => 3, 'teaching_entry_area_id' => 12, 'category' => 'Benotung', 'name' => 'Mündlich', 'short_name' => 'MÜ', 'properties_mode' => 'grades'],
        ['id' => 4, 'teaching_entry_area_id' => 12, 'category' => 'Benotung', 'name' => 'Projekt', 'short_name' => 'P', 'properties_mode' => 'grades'],
        ['id' => 50, 'teaching_entry_area_id' => 12, 'category' => 'Benotung', 'name' => 'Prüfung', 'short_name' => 'PRF', 'properties_mode' => 'grades'],
        ['id' => 51, 'teaching_entry_area_id' => 12, 'category' => 'Benotung', 'name' => 'Schriftliche Leistung', 'short_name' => 'Prüfung', 'properties_mode' => 'grades'],
    ];
}

function tpgcType(int $id, array $values = [], array $overrides = []): array
{
    $definition = null;
    foreach (tpgcDefinitions() as $candidate) {
        if ($candidate['id'] === $id) {
            $definition = $candidate;
            break;
        }
    }
    $entries = [];
    foreach ($values as $value) {
        if (is_array($value)) {
            $entries[] = $value;
        } else {
            $entries[] = ['raw_value' => (string) $value, 'numeric_value' => is_numeric($value) ? (float) $value : null, 'status' => $value === 'NA' ? 'ignored' : 'included'];
        }
    }

    return array_merge([
        'id' => $id,
        'name' => $definition['name'] ?? 'Typ '.$id,
        'short_name' => $definition['short_name'] ?? 'T'.$id,
        'config' => ['properties_mode' => $definition['properties_mode'] ?? 'points', 'maximum_points' => $definition['maximum_points'] ?? 10],
        'status' => 'complete',
        'result' => 3.0,
        'issues' => [],
        'entries' => $entries,
    ], $overrides);
}

function tpgcPeriod(int $semester, array $types = [], array $unassignedTypes = [], array $overrides = []): array
{
    return array_merge([
        'semester' => $semester,
        'result' => 3.4,
        'result_exact' => '17/5',
        'status' => 'complete',
        'issues' => [],
        'parts' => [[
            'id' => 10,
            'name' => 'Altes Modell',
            'status' => 'complete',
            'result' => 3.4,
            'issues' => [],
            'types' => $types,
        ]],
        'unassigned_types' => $unassignedTypes,
        'excluded_entries' => [],
    ], $overrides);
}

function tpgcPointsDraft(array $overrides = []): array
{
    return array_merge(['id' => 'points', 'name' => 'Schriftlich', 'mode' => 'at_50', 'entry_definition_ids' => [1]], $overrides);
}

function tpgcExamDraft(array $overrides = []): array
{
    return array_merge(['id' => 'exam', 'name' => 'Prüfungsteil', 'mode' => 'direct_grade', 'entry_definition_ids' => [50], 'weight' => 999], $overrides);
}

function tpgcMessages(array $result): array
{
    return array_map(fn (array $issue): string => $issue['message'], $result['issues']);
}

it('returns empty results without data and without any fallback to legacy grades', function () {
    $area = ['id' => 12, 'semester_count' => 1, 'partial_note_drafts' => [tpgcPointsDraft()]];
    $period = tpgcPeriod(1, [tpgcType(1)]);

    $result = (new TeachingProposedGradeCalculator)->calculate([$period], $area, tpgcDefinitions(), true);

    expect($result['periods'])->toHaveCount(1)
        ->and($result['periods'][0]['status'])->toBe('empty')
        ->and($result['periods'][0]['result'])->toBeNull()
        ->and($result['periods'][0]['result_exact'])->toBeNull()
        ->and($result['periods'][0]['issues'])->toBe([])
        ->and($result['periods'][0]['trace']['rule_label'])->toBeString()->not->toBeEmpty()
        ->and($result['year']['status'])->toBe('empty')
        ->and($result['year']['result'])->toBeNull();

    $missingSetup = (new TeachingProposedGradeCalculator)->calculate(
        [tpgcPeriod(1, [tpgcType(1, ['100'])])],
        ['id' => 12, 'semester_count' => 1, 'partial_note_drafts' => []],
        tpgcDefinitions(),
        false,
    );

    expect($missingSetup['periods'][0]['status'])->toBe('incomplete')
        ->and($missingSetup['periods'][0]['result'])->toBeNull()
        ->and(implode(' ', tpgcMessages($missingSetup['periods'][0])))->toContain('noch keine neue Berechnung eingerichtet')
        ->and($missingSetup['year'])->toBeNull();
});

it('weights groups, direct grades and semesters with exact BigRational intermediates', function () {
    $area = [
        'id' => 12,
        'semester_count' => 2,
        'semester_1_weight' => 75,
        'semester_2_weight' => 25,
        'partial_note_drafts' => [
            tpgcPointsDraft(),
            ['id' => 'balance', 'name' => 'Mitarbeit', 'mode' => 'sign_grade', 'entry_definition_ids' => [2], 'weight' => 3, 'thresholds' => [1 => 3, 2 => 1, 3 => 0, 4 => -1]],
            ['id' => 'direct', 'name' => 'Mündlich', 'mode' => 'direct_grade', 'entry_definition_ids' => [3]],
            ['id' => 'group', 'name' => 'Fachleistung', 'mode' => 'draft_group', 'member_ids' => ['points', 'balance'], 'weight' => 3],
        ],
    ];
    $periods = [
        tpgcPeriod(1, [tpgcType(1, ['100']), tpgcType(2, ['++']), tpgcType(3, ['4'])]),
        tpgcPeriod(2, [tpgcType(1, ['80']), tpgcType(2, ['0']), tpgcType(3, ['5'])]),
    ];

    $result = (new TeachingProposedGradeCalculator)->calculate($periods, $area, tpgcDefinitions(), true);

    $groupContributors = array_values(array_filter(
        $result['periods'][0]['trace']['contributors'],
        fn (array $contributor): bool => $contributor['name'] === 'Fachleistung',
    ));

    expect(array_column($result['periods'], 'result'))->toBe([2, 3])
        ->and(array_column($result['periods'], 'result_exact'))->toBe(['37/16', '53/16'])
        ->and(array_column($result['periods'], 'status'))->toBe(['complete', 'complete'])
        ->and($groupContributors)->toHaveCount(1)
        ->and($groupContributors[0]['value_exact'])->toBe('7/4')
        ->and($result['year']['status'])->toBe('complete')
        ->and($result['year']['result'])->toBe(3)
        ->and($result['year']['result_exact'])->toBe('41/16')
        ->and($result['year']['trace']['contributors'])->toHaveCount(2);
});

it('applies exact point modes and custom thresholds', function (string $mode, array $values, int $expected, ?array $thresholds = null) {
    $draft = tpgcPointsDraft(['mode' => $mode]);
    if ($thresholds !== null) {
        $draft['thresholds'] = $thresholds;
    }
    $area = ['id' => 12, 'semester_count' => 1, 'partial_note_drafts' => [$draft]];

    $result = (new TeachingProposedGradeCalculator)->calculate([tpgcPeriod(1, [tpgcType(1, $values)])], $area, tpgcDefinitions(), false);

    expect($result['periods'][0]['status'])->toBe('complete')
        ->and($result['periods'][0]['result'])->toBe($expected)
        ->and($result['year'])->toBeNull();
})->with([
    'at_50 at exactly 50 percent' => ['at_50', ['50'], 4],
    'over_50 at exactly 50 percent' => ['over_50', ['50'], 5],
    'over_50 just above 50 percent' => ['over_50', ['50.0001'], 4],
    'exact mean of summed points at 50' => ['at_50', ['100', '0'], 4],
    'comma decimal points' => ['at_50', ['24,999'], 5],
    'custom_percent threshold' => ['custom_percent', ['75'], 1, [1 => 75, 2 => 60, 3 => 40, 4 => 20]],
    'custom_percent below threshold' => ['custom_percent', ['74.99'], 2, [1 => 75, 2 => 60, 3 => 40, 4 => 20]],
    'custom_points compares raw points not percent' => ['custom_points', ['50'], 3, [1 => 75, 2 => 60, 3 => 40, 4 => 20]],
]);

it('rejects non descending or missing custom thresholds without fallback', function (array $thresholds) {
    $area = ['id' => 12, 'semester_count' => 1, 'partial_note_drafts' => [tpgcPointsDraft(['mode' => 'custom_percent', 'thresholds' => $thresholds])]];

    $result = (new TeachingProposedGradeCalculator)->calculate([tpgcPeriod(1, [tpgcType(1, ['80'])])], $area, tpgcDefinitions(), false);

    expect($result['periods'][0]['status'])->toBe('incomplete')
        ->and($result['periods'][0]['result'])->toBeNull()
        ->and(implode(' ', tpgcMessages($result['periods'][0])))->toContain('Notengrenzen sind nicht auswertbar');
})->with([
    'duplicate limit' => [[1 => 50, 2 => 50, 3 => 30, 4 => 20]],
    'ascending limits' => [[1 => 20, 2 => 40, 3 => 60, 4 => 80]],
    'missing limit' => [[1 => 80, 2 => 60, 3 => 40]],
]);

it('evaluates sign balances with sign_scale, unicode minus and standard sign symbols', function (array $values, ?int $expectedGrade) {
    $definitions = tpgcDefinitions();
    $area = [
        'id' => 12,
        'semester_count' => 1,
        'partial_note_drafts' => [[
            'id' => 'sign', 'name' => 'Mitarbeit', 'mode' => 'sign_grade', 'entry_definition_ids' => [2],
            'thresholds' => [1 => 3, 2 => 1, 3 => 0, 4 => -1],
        ]],
    ];

    $result = (new TeachingProposedGradeCalculator)->calculate([tpgcPeriod(1, [tpgcType(2, $values)])], $area, $definitions, false);
    $period = $result['periods'][0];

    if ($expectedGrade === null) {
        expect($period['status'])->toBe('incomplete')
            ->and($period['result'])->toBeNull()
            ->and(implode(' ', tpgcMessages($period)))->toContain('Saldo oder die Notengrenzen sind nicht auswertbar');
    } else {
        expect($period['status'])->toBe('complete')
            ->and($period['result'])->toBe($expectedGrade)
            ->and($period['result_exact'])->toBe((string) $expectedGrade);
    }
})->with([
    'custom scale ++ is 1.5' => [['++'], 2],
    'single + is always 1' => [['+'], 2],
    'multiple rows sum' => [['+', '+'], 2],
    'triple plus counts 3' => [['+++'], 1],
    'tilde counts 0.5 each' => [['~', '~'], 2],
    'unicode minus counts -1 each' => [['−−'], 5],
    'combined signs sum' => [['-', '0', '~'], 4],
    'ignored NA skipped' => [['NA', '+'], 2],
    'unparseable sign blocks' => [['unbekannt'], null],
]);

it('resolves sign_scale from Eloquent toArray fixed_properties and property_evaluations', function () {
    $definitions = tpgcDefinitions();
    $definitions[1] = [
        'id' => 2, 'category' => 'Benotung', 'properties_mode' => 'plus_minus',
        'fixed_properties' => ['+', '-', '++'],
        'property_evaluations' => [['property' => '++', 'evaluation' => 1.5]],
    ];
    $area = [
        'semester_count' => 1,
        'partial_note_drafts' => [[
            'id' => 'sign', 'name' => 'Mitarbeit', 'mode' => 'sign_grade', 'entry_definition_ids' => [2],
            'thresholds' => [1 => 3, 2 => 1, 3 => 0, 4 => -1],
        ]],
    ];

    $result = (new TeachingProposedGradeCalculator)->calculate([tpgcPeriod(1, [tpgcType(2, ['++'])])], $area, $definitions, false);

    expect($result['periods'][0]['status'])->toBe('complete')
        ->and($result['periods'][0]['result'])->toBe(2);
});

it('applies sign_adjust percentage point changes with clamping and reports unapplied targets only as detail', function () {
    $baseAdjust = ['id' => 'bonus', 'name' => 'Bonus', 'mode' => 'sign_adjust', 'entry_definition_ids' => [2],
        'target_partial_note_id' => 'points', 'adjustment_method' => 'earned_points_percent'];

    $area = ['semester_count' => 1, 'partial_note_drafts' => [tpgcPointsDraft(), $baseAdjust + ['adjustment_percent' => 5]]];
    $up = (new TeachingProposedGradeCalculator)->calculate([tpgcPeriod(1, [tpgcType(1, ['80']), tpgcType(2, ['+', 'NA'])])], $area, tpgcDefinitions(), false);
    expect($up['periods'][0]['status'])->toBe('complete')
        ->and($up['periods'][0]['result'])->toBe(2)
        ->and($up['periods'][0]['trace']['points']['achieved_exact'])->toBe('85')
        ->and(implode(' ', $up['periods'][0]['trace']['details']))->toContain('+5 Punkte durch Bonus');

    $clampHigh = (new TeachingProposedGradeCalculator)->calculate(
        [tpgcPeriod(1, [tpgcType(1, ['95']), tpgcType(2, ['+'])])],
        ['semester_count' => 1, 'partial_note_drafts' => [tpgcPointsDraft(), $baseAdjust + ['adjustment_percent' => 100]]],
        tpgcDefinitions(),
        false,
    );
    expect($clampHigh['periods'][0]['trace']['points']['achieved_exact'])->toBe('100')
        ->and($clampHigh['periods'][0]['result'])->toBe(1);

    $clampLow = (new TeachingProposedGradeCalculator)->calculate(
        [tpgcPeriod(1, [tpgcType(1, ['10']), tpgcType(2, ['-'])])],
        ['semester_count' => 1, 'partial_note_drafts' => [tpgcPointsDraft(), $baseAdjust + ['adjustment_percent' => 50]]],
        tpgcDefinitions(),
        false,
    );
    expect($clampLow['periods'][0]['trace']['points']['achieved_exact'])->toBe('0')
        ->and($clampLow['periods'][0]['result'])->toBe(5);

    $unappliedTarget = (new TeachingProposedGradeCalculator)->calculate(
        [tpgcPeriod(1, [tpgcType(3, ['3']), tpgcType(2, ['+'])])],
        ['semester_count' => 1, 'partial_note_drafts' => [tpgcPointsDraft(), ['id' => 'direct', 'name' => 'Mündlich', 'mode' => 'direct_grade', 'entry_definition_ids' => [3]], $baseAdjust + ['adjustment_percent' => 10]]],
        tpgcDefinitions(),
        false,
    );
    expect($unappliedTarget['periods'][0]['status'])->toBe('complete')
        ->and($unappliedTarget['periods'][0]['result'])->toBe(3)
        ->and(implode(' ', $unappliedTarget['periods'][0]['trace']['details']))->toContain('Ohne Punkte in der Zielteilnote nicht angewandt.');

    foreach ([0, 101, -5] as $invalidPercent) {
        $invalid = (new TeachingProposedGradeCalculator)->calculate(
            [tpgcPeriod(1, [tpgcType(1, ['80']), tpgcType(2, ['+'])])],
            ['semester_count' => 1, 'partial_note_drafts' => [tpgcPointsDraft(), $baseAdjust + ['adjustment_percent' => $invalidPercent]]],
            tpgcDefinitions(),
            false,
        );
        expect($invalid['periods'][0]['status'])->toBe('incomplete')
            ->and(implode(' ', tpgcMessages($invalid['periods'][0])))->toContain('Anpassungsregel ist nicht auswertbar');
    }
});

it('ignores legacy part and assignment issues and uses raw_value while honoring ignored rows', function () {
    $area = [
        'id' => 12, 'semester_count' => 1,
        'partial_note_drafts' => [tpgcPointsDraft()],
    ];
    $rows = [
        ['raw_value' => '80', 'numeric_value' => null, 'status' => 'included', 'issues' => [['code' => 'unmapped_value', 'message' => 'Legacy', 'severity' => 'error']]],
        ['raw_value' => '20', 'numeric_value' => 20, 'status' => 'ignored'],
        ['raw_value' => '100', 'numeric_value' => 100, 'status' => 'ignored'],
    ];
    $type = tpgcType(1, $rows, ['status' => 'incomplete', 'issues' => [['code' => 'unmapped_value', 'message' => 'Legacy type issue', 'severity' => 'error']]]);
    $period = tpgcPeriod(1, [$type], [tpgcType(4, ['2'])], [
        'issues' => [['code' => 'unassigned_type', 'message' => 'Bewertete Eintragstypen sind keinem Benotungsteil zugeordnet.', 'severity' => 'error']],
    ]);
    $period['parts'][0]['status'] = 'incomplete';
    $period['parts'][0]['issues'] = [['code' => 'sign_grade_undefined', 'message' => 'Legacy part issue', 'severity' => 'error']];

    $result = (new TeachingProposedGradeCalculator)->calculate([$period], $area, tpgcDefinitions(), false);
    $periodResult = $result['periods'][0];

    expect($periodResult['status'])->toBe('complete')
        ->and($periodResult['result'])->toBe(2)
        ->and($periodResult['issues'])->toBe([])
        ->and($periodResult['trace']['points']['achieved_exact'])->toBe('80')
        ->and(implode(' ', $periodResult['trace']['details']))->toContain('Projekt: 2 (keiner neuen Teilnote zugeordnet)');
});

it('calculates drafts using types from unassigned_types', function () {
    $area = ['semester_count' => 1, 'partial_note_drafts' => [tpgcPointsDraft(['mode' => 'custom_percent', 'thresholds' => [1 => 75, 2 => 60, 3 => 40, 4 => 20]])]];

    $result = (new TeachingProposedGradeCalculator)->calculate(
        [tpgcPeriod(1, [], [tpgcType(1, ['75'])])],
        $area,
        tpgcDefinitions(),
        false,
    );

    expect($result['periods'][0]['status'])->toBe('complete')
        ->and($result['periods'][0]['result'])->toBe(1);
});

it('treats invalid_period, unassigned_date and duplicate_work as safety blockers', function (string $code) {
    $area = ['id' => 12, 'semester_count' => 2, 'semester_1_weight' => 50, 'semester_2_weight' => 50, 'partial_note_drafts' => [tpgcPointsDraft()]];
    $issue = ['code' => $code, 'message' => "Blocker {$code}", 'severity' => 'error'];
    $first = tpgcPeriod(1, [tpgcType(1, ['100'])], [], $code === 'duplicate_work' ? ['excluded_entries' => [['issues' => [$issue]]]] : ['issues' => [$issue]]);
    $second = tpgcPeriod(2, [tpgcType(1, ['100'])]);

    $result = (new TeachingProposedGradeCalculator)->calculate([$first, $second], $area, tpgcDefinitions(), true);

    expect($result['periods'][0]['status'])->toBe('incomplete')
        ->and($result['periods'][0]['result'])->toBeNull()
        ->and($result['periods'][0]['result_exact'])->toBeNull()
        ->and(implode(' ', tpgcMessages($result['periods'][0])))->toContain("Blocker {$code}")
        ->and($result['periods'][1]['status'])->toBe('complete')
        ->and($result['year']['status'])->toBe('incomplete')
        ->and($result['year']['result'])->toBeNull();
})->with(['invalid_period', 'unassigned_date', 'duplicate_work']);

it('applies the full examination matrix at the 25 percent boundary in a one semester year without weighting', function () {
    $matrix = [
        '0' => [4, 4, 4, 5, 5],
        '24.999' => [4, 4, 4, 5, 5],
        '25' => [3, 4, 4, 4, 5],
        '55' => [3, 3, 3, 4, 4],
        '70' => [2, 2, 3, 3, 4],
        '80' => [1, 2, 2, 3, 3],
        '90' => [1, 1, 2, 2, 2],
    ];
    $area = ['id' => 12, 'semester_count' => 1, 'partial_note_drafts' => [
        tpgcPointsDraft(),
        tpgcExamDraft(),
        ['id' => 'existing', 'name' => 'Bestehende Gruppe', 'mode' => 'draft_group', 'member_ids' => ['points', 'exam']],
    ]];
    $calculator = new TeachingProposedGradeCalculator;

    foreach ($matrix as $points => $expectedGrades) {
        foreach ([1, 2, 3, 4, 5] as $examGrade) {
            $period = tpgcPeriod(1, [tpgcType(1, [(string) $points]), tpgcType(50, [(string) $examGrade], ['name' => 'Prüfung'])]);
            $result = $calculator->calculate([$period], $area, tpgcDefinitions(), true);

            expect($result['periods'][0]['result'])->toBe($expectedGrades[$examGrade - 1])
                ->and($result['periods'][0]['result_exact'])->toBeNull()
                ->and($result['periods'][0]['status'])->toBe('complete')
                ->and($result['year']['result'])->toBe($expectedGrades[$examGrade - 1])
                ->and($result['year']['result_exact'])->toBeNull()
                ->and($result['year']['trace']['exam_decision'])->toContain('Die Prüfung wird nicht gewichtet.')
                ->and($result['periods'][0]['trace']['contributors'])->toHaveCount(1);
        }
    }
});

it('applies one examination only after combining two semesters and never on isolated semesters without year', function () {
    $area = ['id' => 12, 'semester_count' => 2, 'semester_1_weight' => 50, 'semester_2_weight' => 50,
        'partial_note_drafts' => [tpgcPointsDraft(), tpgcExamDraft()]];
    $period1 = tpgcPeriod(1, [tpgcType(1, ['55'])]);
    $period2 = tpgcPeriod(2, [tpgcType(1, ['55']), tpgcType(50, ['1'])]);

    $split = (new TeachingProposedGradeCalculator)->calculate([$period1, $period2], $area, tpgcDefinitions(), true);
    expect(array_column($split['periods'], 'result'))->toBe([4, 4])
        ->and($split['periods'][0]['result_exact'])->toBe('4')
        ->and($split['periods'][1]['result_exact'])->toBe('4')
        ->and($split['periods'][1]['trace'])->not->toHaveKey('exam')
        ->and($split['year']['result'])->toBe(3)
        ->and($split['year']['result_exact'])->toBeNull();

    $isolated = (new TeachingProposedGradeCalculator)->calculate([$period2], $area, tpgcDefinitions(), false);
    expect($isolated['periods'])->toHaveCount(1)
        ->and($isolated['periods'][0]['result'])->toBe(4)
        ->and($isolated['periods'][0]['result_exact'])->toBe('4')
        ->and($isolated['periods'][0]['trace'])->not->toHaveKey('exam')
        ->and($isolated['year'])->toBeNull();
});

it('recognizes exam drafts only by direct_grade and an exact Prüfung name or short_name', function () {
    $areaOrdinary = ['semester_count' => 1, 'partial_note_drafts' => [
        tpgcPointsDraft(),
        tpgcExamDraft(['name' => 'Prüfung', 'entry_definition_ids' => [3], 'weight' => 1]),
    ]];
    $ordinary = (new TeachingProposedGradeCalculator)->calculate(
        [tpgcPeriod(1, [tpgcType(1, ['55']), tpgcType(3, ['1'])])],
        $areaOrdinary,
        tpgcDefinitions(),
        true,
    );
    // Weighted normally: (4 + 1) / 2 = 5/2 → Note 3; the exam table is not applied.
    expect($ordinary['periods'][0]['result'])->toBe(3)
        ->and($ordinary['periods'][0]['result_exact'])->toBe('5/2')
        ->and($ordinary['periods'][0]['trace'])->not->toHaveKey('exam');

    $shortNameExam = (new TeachingProposedGradeCalculator)->calculate(
        [tpgcPeriod(1, [tpgcType(1, ['55']), tpgcType(51, ['1'])])],
        ['semester_count' => 1, 'partial_note_drafts' => [tpgcPointsDraft(), tpgcExamDraft(['entry_definition_ids' => [51]])]],
        tpgcDefinitions(),
        true,
    );
    expect($shortNameExam['periods'][0]['result'])->toBe(3)
        ->and($shortNameExam['periods'][0]['result_exact'])->toBeNull();

    $multiDefinitionExam = (new TeachingProposedGradeCalculator)->calculate(
        [tpgcPeriod(1, [tpgcType(1, ['55']), tpgcType(50, ['1']), tpgcType(3, ['4'])])],
        ['semester_count' => 1, 'partial_note_drafts' => [tpgcPointsDraft(), tpgcExamDraft(['entry_definition_ids' => [50, 3]])]],
        tpgcDefinitions(),
        true,
    );
    expect($multiDefinitionExam['periods'][0]['status'])->toBe('incomplete')
        ->and(implode(' ', tpgcMessages($multiDefinitionExam['periods'][0])))->toContain('genau eine Standardnote')
        ->and(implode(' ', tpgcMessages($multiDefinitionExam['periods'][0])))->not->toContain('Prüfungstabelle braucht');
});

it('does not pick an exam grade from empty or ignored rows but blocks multiple or invalid recorded grades', function () {
    $area = ['semester_count' => 1, 'partial_note_drafts' => [tpgcPointsDraft(), tpgcExamDraft()]];
    $calculator = new TeachingProposedGradeCalculator;

    $unrecorded = $calculator->calculate([tpgcPeriod(1, [tpgcType(1, ['55']), tpgcType(50, ['', 'NA'])])], $area, tpgcDefinitions(), true);
    expect($unrecorded['periods'][0]['result'])->toBe(4)
        ->and($unrecorded['periods'][0]['result_exact'])->toBe('4')
        ->and($unrecorded['periods'][0]['trace'])->not->toHaveKey('exam');

    foreach ([
        [tpgcType(50, ['1', '3'])],
        [tpgcType(50, ['2,5'])],
    ] as $examTypes) {
        $failed = $calculator->calculate([tpgcPeriod(1, array_merge([tpgcType(1, ['55'])], $examTypes))], $area, tpgcDefinitions(), true);
        expect($failed['periods'][0]['status'])->toBe('incomplete')
            ->and($failed['periods'][0]['result'])->toBeNull()
            ->and($failed['periods'][0]['result_exact'])->toBeNull()
            ->and(implode(' ', tpgcMessages($failed['periods'][0])))->toContain('genau eine gültige Prüfungsnote');
    }

    $multipleSemesterExams = (new TeachingProposedGradeCalculator)->calculate(
        [tpgcPeriod(1, [tpgcType(1, ['55']), tpgcType(50, ['1'])]), tpgcPeriod(2, [tpgcType(1, ['55']), tpgcType(50, ['2'])])],
        ['semester_count' => 2, 'semester_1_weight' => 50, 'semester_2_weight' => 50, 'partial_note_drafts' => [tpgcPointsDraft(), tpgcExamDraft()]],
        tpgcDefinitions(),
        true,
    );
    expect($multipleSemesterExams['year']['status'])->toBe('incomplete')
        ->and(implode(' ', tpgcMessages($multipleSemesterExams['year'])))->toContain('genau eine gültige Prüfungsnote');
});

it('requires a base grade and distinguishes the two failing grade rows via exact summed points', function () {
    $calculator = new TeachingProposedGradeCalculator;
    $examOnly = $calculator->calculate(
        [tpgcPeriod(1, [tpgcType(50, ['1'])])],
        ['semester_count' => 1, 'partial_note_drafts' => [tpgcExamDraft()]],
        tpgcDefinitions(),
        true,
    );
    expect($examOnly['periods'][0]['status'])->toBe('incomplete')
        ->and(implode(' ', tpgcMessages($examOnly['periods'][0])))->toContain('Grundnote');

    $noPointArea = ['semester_count' => 1, 'partial_note_drafts' => [
        ['id' => 'base', 'name' => 'Mündlich', 'mode' => 'direct_grade', 'entry_definition_ids' => [3]],
        tpgcExamDraft(),
    ]];
    foreach ([1 => null, 2 => 4, 3 => 4, 4 => null, 5 => 5] as $examGrade => $expected) {
        $result = $calculator->calculate(
            [tpgcPeriod(1, [tpgcType(3, ['5']), tpgcType(50, [(string) $examGrade])])],
            $noPointArea,
            tpgcDefinitions(),
            true,
        );
        if ($expected === null) {
            expect($result['periods'][0]['result'])->toBeNull()
                ->and($result['periods'][0]['status'])->toBe('incomplete')
                ->and(implode(' ', tpgcMessages($result['periods'][0])))->toContain('Unterscheidung der beiden Fünferstufen');
        } else {
            expect($result['periods'][0]['result'])->toBe($expected)
                ->and($result['periods'][0]['result_exact'])->toBeNull();
        }
    }

    // Semester 1: 20/100 = 20% (Note 5), semester 2: 4/10 = 40% (Note 5).
    // Summed points give 24/110 (21.82% < 25% -> low-five), whereas averaging percentages would give 30%.
    $unequalMaximums = (new TeachingProposedGradeCalculator)->calculate(
        [tpgcPeriod(1, [tpgcType(1, ['20']), tpgcType(50, ['1'])]), tpgcPeriod(2, [tpgcType(6, ['4'])])],
        ['semester_count' => 2, 'semester_1_weight' => 50, 'semester_2_weight' => 50, 'partial_note_drafts' => [
            tpgcPointsDraft(['entry_definition_ids' => [1, 6]]),
            tpgcExamDraft(),
        ]],
        array_merge(tpgcDefinitions(), [
            ['id' => 6, 'category' => 'Benotung', 'name' => 'Kurztest', 'short_name' => 'KT', 'properties_mode' => 'points', 'maximum_points' => 10],
        ]),
        true,
    );
    expect($unequalMaximums['periods'][0]['result'])->toBe(5)
        ->and($unequalMaximums['periods'][1]['result'])->toBe(5)
        ->and($unequalMaximums['year']['result'])->toBe(4)
        ->and($unequalMaximums['year']['result_exact'])->toBeNull();

    // Two entries of the same draft sum points and maxima per assessment (25/200 = 12.5% -> low-five).
    $multipleRows = $calculator->calculate(
        [tpgcPeriod(1, [tpgcType(1, ['25', '0']), tpgcType(50, ['1'])])],
        ['semester_count' => 1, 'partial_note_drafts' => [tpgcPointsDraft(), tpgcExamDraft()]],
        tpgcDefinitions(),
        true,
    );
    expect($multipleRows['periods'][0]['result'])->toBe(4);
});

it('requires two calculable semesters and valid weights for a two semester year', function (array $weightPair, int $secondStatusExpectation) {
    $area = [
        'semester_count' => 2,
        'semester_1_weight' => $weightPair[0],
        'semester_2_weight' => $weightPair[1],
        'partial_note_drafts' => [tpgcPointsDraft()],
    ];
    $secondValues = $secondStatusExpectation === 0 ? ['100'] : ['unbrauchbar'];

    $result = (new TeachingProposedGradeCalculator)->calculate(
        [tpgcPeriod(1, [tpgcType(1, ['100'])]), tpgcPeriod(2, [tpgcType(1, $secondValues)])],
        $area,
        tpgcDefinitions(),
        true,
    );

    expect($result['periods'][0]['status'])->toBe('complete')
        ->and($result['year']['status'])->toBe('incomplete')
        ->and($result['year']['result'])->toBeNull()
        ->and($result['year']['result_exact'])->toBeNull()
        ->and(implode(' ', tpgcMessages($result['year'])))->toContain('zwei berechenbare Semester und gültige Semestergewichte');
})->with([
    'zero sum weights' => [[0, 0], 0],
    'negative weight' => [[-10, 50], 0],
    'non numeric weight' => [['abc', 50], 0],
    'incomplete second semester' => [[50, 50], 1],
]);

it('preserves input period order and maps semester weights to their semester number', function () {
    $area = [
        'semester_count' => 2,
        'semester_1_weight' => 75,
        'semester_2_weight' => 25,
        'partial_note_drafts' => [
            ['id' => 'direct', 'name' => 'Mündlich', 'mode' => 'direct_grade', 'entry_definition_ids' => [3]],
        ],
    ];
    // Reversed input order: semester 2 (grade 2) first, semester 1 (grade 4) second.
    $periods = [
        tpgcPeriod(2, [tpgcType(3, ['2'])]),
        tpgcPeriod(1, [tpgcType(3, ['4'])]),
    ];

    $result = (new TeachingProposedGradeCalculator)->calculate($periods, $area, tpgcDefinitions(), true);

    expect(array_column($result['periods'], 'result'))->toBe([2, 4])
        ->and($result['periods'][0]['trace']['label'])->toBe('2. Semester')
        ->and($result['periods'][1]['trace']['label'])->toBe('1. Semester')
        // (4*75 + 2*25) / 100 = 3.5 -> exact 7/2, rounded HalfUp to 4.
        ->and($result['year']['result_exact'])->toBe('7/2')
        ->and($result['year']['result'])->toBe(4);
});
