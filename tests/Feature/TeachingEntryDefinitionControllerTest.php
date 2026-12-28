<?php

use App\Http\Requests\Admin\Teaching\UpdateTeachingEntryDefinitionRequest;
use App\Models\Licence;
use App\Models\School;
use App\Models\SchoolTool;
use App\Models\Schoolyear;
use App\Models\TeachingCourse;
use App\Models\TeachingCourseStudentEntry;
use App\Models\TeachingCourseWork;
use App\Models\TeachingEntryArea;
use App\Models\TeachingEntryDefinition;
use App\Models\TeachingEntryGradingPart;
use App\Models\User;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Database\Schema\Grammars\SQLiteGrammar;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Fluent;
use Spatie\Permission\Models\Role;

trait RefreshTeachingEntryDefinitionDatabase
{
    use RefreshDatabase;

    protected function migrateFreshUsing(): array
    {
        if (config('database.default') !== 'sqlite') {
            return [];
        }

        return [
            '--realpath' => true,
            '--path' => array_values(array_filter(
                glob(database_path('migrations/*.php')),
                fn (string $path): bool => basename($path) !== '2026_07_27_154239_enforce_restaurant_booking_slot_uniqueness.php',
            )),
        ];
    }

    public function beforeRefreshingDatabase(): void
    {
        if (config('database.default') !== 'sqlite') {
            return;
        }

        $pdo = DB::connection()->getPdo();
        $pdo->sqliteCreateFunction('DATE_FORMAT', fn (?string $date, string $format): ?string => $date === null
            ? null
            : date(strtr($format, ['%Y' => 'Y', '%m' => 'm', '%d' => 'd']), strtotime($date)), 2);
        $pdo->sqliteCreateFunction('CONCAT_WS', fn (string $separator, mixed ...$values): string => implode($separator, array_filter($values, fn (mixed $value): bool => $value !== null)));
        $pdo->sqliteCreateFunction('SHA2', fn (?string $value, int $bits): ?string => $value === null ? null : hash('sha'.$bits, $value), 2);
        $pdo->sqliteCreateFunction('NOW', fn (): string => date('Y-m-d H:i:s'), 0);
        DB::connection()->setSchemaGrammar(new class(DB::connection()) extends SQLiteGrammar
        {
            public function compileFulltext(Blueprint $blueprint, Fluent $command): string
            {
                return $this->compileIndex($blueprint, $command);
            }

            public function compileDropFullText(Blueprint $blueprint, Fluent $command): string
            {
                return $this->compileDropIndex($blueprint, $command);
            }
        });
    }
}

uses(RefreshTeachingEntryDefinitionDatabase::class);

test('inherits points individual weighting from the parent while preserving cached child choices', function () {
    $part = TeachingEntryGradingPart::factory()->create([
        'school_id' => $this->school->id, 'schoolyear_id' => $this->schoolyear->id,
        'user_id' => $this->teacher->id, 'teaching_entry_area_id' => $this->area->id,
        'allowed_entry_types' => 'points', 'points_assessment_mode' => 'individual', 'individual_points_weighting_mode' => 'weighted',
    ]);
    $entry = teachingEntryFor($this->teacher, $this->schoolyear, $this->area, [
        'teaching_entry_grading_part_id' => $part->id, 'properties_mode' => 'points', 'maximum_points' => 10,
        'grading_part_assessment_mode' => 'other', 'grading_part_other_assessment_mode' => 'points',
    ]);
    $url = "/api/admin/teaching/entry_definitions/{$entry->id}/calculation-settings";
    $this->actingAs($this->teacher, 'sanctum')->putJson($url, ['grading_part_weight' => 3])
        ->assertOk()->assertJsonPath('data.grading_part_weight', 3)->assertJsonPath('data.grading_part_assessment_mode', 'other');
    $this->putJson($url, ['grading_part_assessment_mode' => 'weighted'])->assertUnprocessable()->assertJsonValidationErrors('grading_part_assessment_mode');
    $this->putJson($url, ['grading_part_other_assessment_mode' => 'weighted'])->assertUnprocessable()->assertJsonValidationErrors('grading_part_other_assessment_mode');
    $part->update(['individual_points_weighting_mode' => 'points']);
    $this->putJson($url, ['grading_part_weight' => 4])->assertUnprocessable()->assertJsonValidationErrors('grading_part_weight');
    expect($entry->fresh()->grading_part_other_assessment_mode)->toBe('points');
});

test('saves the points other weighting selection and reuses its integer weight', function () {
    $part = TeachingEntryGradingPart::factory()->create([
        'school_id' => $this->school->id, 'schoolyear_id' => $this->schoolyear->id,
        'user_id' => $this->teacher->id, 'teaching_entry_area_id' => $this->area->id,
    ]);
    $entry = teachingEntryFor($this->teacher, $this->schoolyear, $this->area, [
        'teaching_entry_grading_part_id' => $part->id, 'properties_mode' => 'points', 'maximum_points' => 10,
    ]);
    $url = "/api/admin/teaching/entry_definitions/{$entry->id}/calculation-settings";
    $this->actingAs($this->teacher, 'sanctum')->putJson($url, [
        'grading_part_assessment_mode' => 'other', 'grading_part_other_assessment_mode' => 'weighted',
    ])->assertOk()->assertJsonPath('data.grading_part_weight', 1)->assertJsonPath('data.grading_part_other_assessment_mode', 'weighted');
    $this->putJson($url, ['grading_part_weight' => 3])->assertOk()->assertJsonPath('data.grading_part_weight', 3);
    $this->putJson($url, ['grading_part_other_assessment_mode' => 'points'])->assertOk()->assertJsonPath('data.grading_part_weight', 3);
    $this->putJson($url, ['grading_part_other_assessment_mode' => 'weighted'])->assertOk()->assertJsonPath('data.grading_part_weight', 3);
    expect($entry->fresh()->grading_part_other_assessment_mode)->toBe('weighted')->and((float) $entry->fresh()->grading_part_weight)->toBe(3.0);
    $this->putJson($url, ['grading_part_weight' => 1.5])->assertUnprocessable()->assertJsonValidationErrors('grading_part_weight');
});

test('rejects other weighting selection for nonpoint entry types', function (string $mode) {
    $part = TeachingEntryGradingPart::factory()->create([
        'school_id' => $this->school->id, 'schoolyear_id' => $this->schoolyear->id,
        'user_id' => $this->teacher->id, 'teaching_entry_area_id' => $this->area->id,
    ]);
    $entry = teachingEntryFor($this->teacher, $this->schoolyear, $this->area, ['teaching_entry_grading_part_id' => $part->id, 'properties_mode' => $mode]);
    $this->actingAs($this->teacher, 'sanctum')->putJson("/api/admin/teaching/entry_definitions/{$entry->id}/calculation-settings", [
        'grading_part_assessment_mode' => 'other', 'grading_part_other_assessment_mode' => 'weighted',
    ])->assertUnprocessable()->assertJsonValidationErrors('grading_part_other_assessment_mode');
})->with(['plus', 'plus_minus', 'free', 'fixed']);

test('stores balance adjustment amounts and preserves cached amounts across selections', function () {
    $part = TeachingEntryGradingPart::factory()->create([
        'school_id' => $this->school->id, 'schoolyear_id' => $this->schoolyear->id,
        'user_id' => $this->teacher->id, 'teaching_entry_area_id' => $this->area->id,
    ]);
    $entry = teachingEntryFor($this->teacher, $this->schoolyear, $this->area, ['teaching_entry_grading_part_id' => $part->id, 'properties_mode' => 'plus_minus']);
    $url = "/api/admin/teaching/entry_definitions/{$entry->id}/calculation-settings";
    $this->actingAs($this->teacher, 'sanctum')->putJson($url, [
        'grading_part_assessment_mode' => 'other', 'grading_part_other_assessment_mode' => 'balance_adjustment',
        'grading_part_plus_adjustment' => '0,25', 'grading_part_minus_adjustment' => 0,
    ])->assertOk()->assertJsonPath('data.grading_part_plus_adjustment', 0.25)->assertJsonPath('data.grading_part_minus_adjustment', 0);
    $this->putJson($url, ['grading_part_assessment_mode' => 'weighted'])->assertOk()->assertJsonPath('data.grading_part_plus_adjustment', 0.25);
    $this->putJson($url, ['grading_part_assessment_mode' => 'other'])->assertOk();
    $this->putJson($url, ['grading_part_other_assessment_mode' => 'balance_rounding'])->assertOk()->assertJsonPath('data.grading_part_plus_adjustment', 0.25);
    $this->putJson($url, ['grading_part_other_assessment_mode' => 'balance_adjustment'])->assertOk();
    $this->putJson("/api/admin/teaching/entry_definitions/{$entry->id}", validEntryPayload($this->area, ['properties_mode' => 'free']))
        ->assertOk()->assertJsonPath('data.grading_part_other_assessment_mode', null)->assertJsonPath('data.grading_part_plus_adjustment', 0.25);
});

test('validates balance adjustment pair and applicable modes', function (string $mode, array $fields) {
    $part = TeachingEntryGradingPart::factory()->create([
        'school_id' => $this->school->id, 'schoolyear_id' => $this->schoolyear->id,
        'user_id' => $this->teacher->id, 'teaching_entry_area_id' => $this->area->id,
    ]);
    $entry = teachingEntryFor($this->teacher, $this->schoolyear, $this->area, ['teaching_entry_grading_part_id' => $part->id, 'properties_mode' => $mode]);
    $this->actingAs($this->teacher, 'sanctum')->putJson("/api/admin/teaching/entry_definitions/{$entry->id}/calculation-settings", [
        'grading_part_assessment_mode' => 'other', 'grading_part_other_assessment_mode' => 'balance_adjustment', ...$fields,
    ])->assertUnprocessable();
})->with([
    ['plus_minus', []], ['plus_minus', ['grading_part_plus_adjustment' => 1]],
    ['plus_minus', ['grading_part_plus_adjustment' => -1, 'grading_part_minus_adjustment' => 0]],
    ['plus_minus', ['grading_part_plus_adjustment' => true, 'grading_part_minus_adjustment' => 0]],
    ['plus_minus', ['grading_part_plus_adjustment' => '1e999', 'grading_part_minus_adjustment' => 0]],
    ['points', ['grading_part_plus_adjustment' => 1, 'grading_part_minus_adjustment' => 1]],
    ['free', ['grading_part_plus_adjustment' => 1, 'grading_part_minus_adjustment' => 1]],
]);

test('stores planned standard grade occurrences on one type and preserves them on unrelated edits', function (string $mode, ?int $count) {
    $entry = teachingEntryFor($this->teacher, $this->schoolyear, $this->area);
    $other = teachingEntryFor($this->teacher, $this->schoolyear, $this->area, ['short_name' => 'ZZ']);
    $payload = validEntryPayload($this->area, ['properties_mode' => 'fixed', 'fixed_properties' => ['1', '2', '3', '4', '5'], 'standard_grade_occurrences' => ['mode' => $mode, 'count' => $count]]);
    $this->actingAs($this->teacher, 'sanctum')->putJson("/api/admin/teaching/entry_definitions/{$entry->id}", $payload)
        ->assertOk()->assertJsonPath('data.standard_grade_occurrences.mode', $mode)->assertJsonPath('data.standard_grade_occurrences.count', $count);
    $this->postJson('/api/admin/teaching/entry_definitions', [...$payload, 'short_name' => 'N1', 'name' => 'Neuer Standardnotentyp'])
        ->assertCreated()->assertJsonPath('data.standard_grade_occurrences.mode', $mode)->assertJsonPath('data.standard_grade_occurrences.count', $count);
    unset($payload['standard_grade_occurrences']);
    $payload['description'] = 'Neue Beschreibung';
    $this->putJson("/api/admin/teaching/entry_definitions/{$entry->id}", $payload)->assertOk()->assertJsonPath('data.standard_grade_occurrences.mode', $mode);
    expect($entry->fresh()->standard_grade_occurrences)->toEqual(['mode' => $mode, 'count' => $count])->and($other->fresh()->standard_grade_occurrences)->toBeNull();
})->with([['single', null], ['fixed', 2], ['fixed', 3], ['unlimited', null]]);

test('rejects invalid planned counts and counts for non standard types', function (array $config, bool $supported) {
    expect(Validator::make(['standard_grade_occurrences' => $config],
        UpdateTeachingEntryDefinitionRequest::standardGradeOccurrenceRules($supported))->fails())->toBeTrue();
})->with([[['mode' => 'fixed', 'count' => 1], true], [['mode' => 'fixed', 'count' => 2.5], true], [['mode' => 'fixed'], true],
    [['mode' => 'fixed', 'count' => 'Infinity'], true], [['mode' => 'single', 'count' => 2], true], [['mode' => 'single'], false]]);

test('supports the combined balance rounding choice only for plus minus entries', function (string $mode, string $selection, bool $valid) {
    $part = TeachingEntryGradingPart::factory()->create([
        'school_id' => $this->school->id, 'schoolyear_id' => $this->schoolyear->id,
        'user_id' => $this->teacher->id, 'teaching_entry_area_id' => $this->area->id,
    ]);
    $entry = teachingEntryFor($this->teacher, $this->schoolyear, $this->area, [
        'teaching_entry_grading_part_id' => $part->id, 'properties_mode' => $mode,
        'maximum_points' => $mode === 'points' ? 10 : null,
        'grading_part_assessment_mode' => 'other',
    ]);
    $url = "/api/admin/teaching/entry_definitions/{$entry->id}/calculation-settings";
    $this->actingAs($this->teacher, 'sanctum');
    $response = $this->putJson($url, ['grading_part_other_assessment_mode' => $selection]);
    if (! $valid) {
        $response->assertUnprocessable()->assertJsonValidationErrors('grading_part_other_assessment_mode');

        return;
    }
    $response->assertOk()->assertJsonPath('data.grading_part_other_assessment_mode', 'balance_rounding');
    $this->putJson($url, ['grading_part_assessment_mode' => 'weighted'])->assertOk()->assertJsonPath('data.grading_part_other_assessment_mode', 'balance_rounding');
    $this->putJson("/api/admin/teaching/entry_definitions/{$entry->id}", validEntryPayload($this->area, ['properties_mode' => 'plus_minus']))
        ->assertOk()->assertJsonPath('data.grading_part_other_assessment_mode', 'balance_rounding');
    $this->putJson("/api/admin/teaching/entry_definitions/{$entry->id}", validEntryPayload($this->area, ['properties_mode' => 'points', 'maximum_points' => 10]))
        ->assertOk()->assertJsonPath('data.grading_part_other_assessment_mode', null);
    expect($entry->fresh()->grading_part_other_assessment_mode)->toBeNull();
})->with([
    ['plus_minus', 'balance_rounding', true], ['plus_minus', 'points', false], ['points', 'balance_rounding', false],
    ['plus', 'balance_rounding', false], ['free', 'balance_rounding', false], ['fixed', 'balance_rounding', false],
]);

test('preserves assigned type group restrictions when editing configured properties', function () {
    $part = TeachingEntryGradingPart::factory()->create(['school_id' => $this->school->id, 'schoolyear_id' => $this->schoolyear->id,
        'user_id' => $this->teacher->id, 'teaching_entry_area_id' => $this->area->id, 'allowed_entry_types' => 'signs']);
    $entry = teachingEntryFor($this->teacher, $this->schoolyear, $this->area, [
        'teaching_entry_grading_part_id' => $part->id, 'properties_mode' => 'free', 'fixed_properties' => ['+', '-'],
    ]);
    $url = "/api/admin/teaching/entry_definitions/{$entry->id}";
    $this->actingAs($this->teacher, 'sanctum')->putJson($url, validEntryPayload($this->area, [
        'properties_mode' => 'free', 'fixed_properties' => ['+', 'F'],
    ]))->assertUnprocessable()->assertJsonValidationErrors('properties_mode');
    expect($entry->fresh()->fixed_properties)->toBe(['+', '-'])
        ->and($entry->fresh()->teaching_entry_grading_part_id)->toBe($part->id);
    $this->putJson($url, validEntryPayload($this->area, [
        'properties_mode' => 'fixed', 'fixed_properties' => ['++++', '−−'],
    ]))->assertOk();
    $this->putJson($url, validEntryPayload($this->area, ['properties_mode' => 'points', 'maximum_points' => 10]))
        ->assertUnprocessable()->assertJsonValidationErrors('properties_mode');
});

test('only point entry types support the other assessment points selection', function (string $mode) {
    $part = TeachingEntryGradingPart::factory()->create([
        'school_id' => $this->school->id, 'schoolyear_id' => $this->schoolyear->id,
        'user_id' => $this->teacher->id, 'teaching_entry_area_id' => $this->area->id,
    ]);
    $entry = teachingEntryFor($this->teacher, $this->schoolyear, $this->area, [
        'teaching_entry_grading_part_id' => $part->id, 'properties_mode' => $mode,
        'grading_part_assessment_mode' => 'other', 'grading_part_other_assessment_mode' => 'points',
        'property_evaluations' => [['property' => 'done', 'evaluation' => 5]],
    ]);
    $url = "/api/admin/teaching/entry_definitions/{$entry->id}/calculation-settings";
    $this->actingAs($this->teacher, 'sanctum')->putJson($url, ['grading_part_other_assessment_mode' => 'points'])
        ->assertUnprocessable()->assertJsonValidationErrors('grading_part_other_assessment_mode');
    $this->putJson($url, ['grading_part_weight' => 2])->assertOk()->assertJsonPath('data.grading_part_other_assessment_mode', null);
})->with(['free', 'fixed', 'plus', 'plus_minus']);

test('clears the other points selection when editing an entry away from points', function () {
    $entry = teachingEntryFor($this->teacher, $this->schoolyear, $this->area, [
        'properties_mode' => 'points', 'maximum_points' => 10,
        'grading_part_assessment_mode' => 'other', 'grading_part_other_assessment_mode' => 'points',
    ]);
    $this->actingAs($this->teacher, 'sanctum')->putJson("/api/admin/teaching/entry_definitions/{$entry->id}", validEntryPayload($this->area, ['properties_mode' => 'free']))
        ->assertOk()->assertJsonPath('data.grading_part_other_assessment_mode', null)
        ->assertJsonPath('data.grading_part_assessment_mode', 'other');
    expect($entry->fresh()->grading_part_other_assessment_mode)->toBeNull();
});

test('persists the other assessment points selection and preserves it while weighted', function () {
    $part = TeachingEntryGradingPart::factory()->create([
        'school_id' => $this->school->id, 'schoolyear_id' => $this->schoolyear->id,
        'user_id' => $this->teacher->id, 'teaching_entry_area_id' => $this->area->id,
    ]);
    $entry = teachingEntryFor($this->teacher, $this->schoolyear, $this->area, ['teaching_entry_grading_part_id' => $part->id, 'properties_mode' => 'points', 'maximum_points' => 10]);
    expect($entry->grading_part_other_assessment_mode)->toBeNull();
    $url = "/api/admin/teaching/entry_definitions/{$entry->id}/calculation-settings";
    $this->actingAs($this->teacher, 'sanctum')->putJson($url, ['grading_part_assessment_mode' => 'other', 'grading_part_other_assessment_mode' => 'points'])
        ->assertOk()->assertJsonPath('data.grading_part_other_assessment_mode', 'points');
    $this->putJson($url, ['grading_part_assessment_mode' => 'weighted'])->assertOk()->assertJsonPath('data.grading_part_other_assessment_mode', 'points');
    $this->putJson($url, ['grading_part_assessment_mode' => 'other'])->assertOk();
    $this->putJson($url, ['grading_part_other_assessment_mode' => null])->assertOk()->assertJsonPath('data.grading_part_other_assessment_mode', null);
});

test('validates the other assessment points selection and assignment', function (bool $assigned, string $mode, mixed $selection) {
    $part = $assigned ? TeachingEntryGradingPart::factory()->create([
        'school_id' => $this->school->id, 'schoolyear_id' => $this->schoolyear->id,
        'user_id' => $this->teacher->id, 'teaching_entry_area_id' => $this->area->id,
    ]) : null;
    $entry = teachingEntryFor($this->teacher, $this->schoolyear, $this->area, [
        'teaching_entry_grading_part_id' => $part?->id, 'grading_part_assessment_mode' => $mode,
    ]);
    $this->actingAs($this->teacher, 'sanctum')->putJson("/api/admin/teaching/entry_definitions/{$entry->id}/calculation-settings", ['grading_part_other_assessment_mode' => $selection])
        ->assertUnprocessable()->assertJsonValidationErrors('grading_part_other_assessment_mode');
})->with([[true, 'weighted', 'points'], [true, 'other', 'invalid'], [false, 'other', 'points'], [false, 'other', null]]);

test('saves grading part assessment controls without requiring unfinished property calculations', function (string $mode) {
    $part = TeachingEntryGradingPart::factory()->create([
        'school_id' => $this->school->id, 'schoolyear_id' => $this->schoolyear->id,
        'user_id' => $this->teacher->id, 'teaching_entry_area_id' => $this->area->id,
    ]);
    $entry = teachingEntryFor($this->teacher, $this->schoolyear, $this->area, [
        'properties_mode' => $mode, 'maximum_points' => $mode === 'points' ? 10 : null,
        'teaching_entry_grading_part_id' => $part->id,
    ]);
    expect($entry->grading_part_assessment_mode)->toBe('weighted')->and((float) $entry->grading_part_weight)->toBe(1.0);
    $url = "/api/admin/teaching/entry_definitions/{$entry->id}/calculation-settings";
    $this->actingAs($this->teacher, 'sanctum')->putJson($url, ['grading_part_weight' => 2])
        ->assertOk()->assertJsonPath('data.grading_part_weight', 2);
    $this->putJson($url, ['grading_part_assessment_mode' => 'other'])->assertOk()
        ->assertJsonPath('data.grading_part_assessment_mode', 'other')->assertJsonPath('data.grading_part_weight', 2);
    $this->putJson($url, ['property_evaluations' => []])->assertOk()->assertJsonPath('data.grading_part_assessment_mode', 'other');
    $entry->refresh()->update(['teaching_entry_grading_part_id' => null]);
    expect($entry->fresh()->grading_part_assessment_mode)->toBe('other')->and((float) $entry->fresh()->grading_part_weight)->toBe(2.0);
})->with(['free', 'fixed', 'plus', 'plus_minus', 'points']);

test('rejects grading part controls without an owned assignment', function (bool $foreign) {
    $part = $foreign ? TeachingEntryGradingPart::factory()->create([
        'school_id' => $this->school->id, 'schoolyear_id' => $this->schoolyear->id,
        'user_id' => $this->otherTeacher->id, 'teaching_entry_area_id' => $this->foreignArea->id,
    ]) : null;
    $entry = teachingEntryFor($this->teacher, $this->schoolyear, $this->area, ['teaching_entry_grading_part_id' => $part?->id]);
    $this->actingAs($this->teacher, 'sanctum')->putJson("/api/admin/teaching/entry_definitions/{$entry->id}/calculation-settings", [
        'grading_part_assessment_mode' => 'other', 'grading_part_weight' => 2,
    ])->assertUnprocessable()->assertJsonValidationErrors(['grading_part_assessment_mode', 'grading_part_weight']);
})->with([false, true]);

test('validates within part weight and assessment mode', function (array $payload, string $field) {
    $part = TeachingEntryGradingPart::factory()->create([
        'school_id' => $this->school->id, 'schoolyear_id' => $this->schoolyear->id,
        'user_id' => $this->teacher->id, 'teaching_entry_area_id' => $this->area->id,
    ]);
    $entry = teachingEntryFor($this->teacher, $this->schoolyear, $this->area, ['teaching_entry_grading_part_id' => $part->id]);
    $this->actingAs($this->teacher, 'sanctum')->putJson("/api/admin/teaching/entry_definitions/{$entry->id}/calculation-settings", $payload)
        ->assertUnprocessable()->assertJsonValidationErrors($field);
})->with([
    [['grading_part_weight' => 0], 'grading_part_weight'], [['grading_part_weight' => -1], 'grading_part_weight'],
    [['grading_part_weight' => '1e999'], 'grading_part_weight'], [['grading_part_weight' => 1.2345], 'grading_part_weight'],
    [['grading_part_weight' => 1.5], 'grading_part_weight'], [['grading_part_weight' => '1,5'], 'grading_part_weight'],
    [['grading_part_weight' => true], 'grading_part_weight'], [['grading_part_weight' => 10000000], 'grading_part_weight'],
    [['grading_part_assessment_mode' => 'invalid'], 'grading_part_assessment_mode'],
]);

test('prevents an assigned restricted entry from leaving points mode', function () {
    $part = TeachingEntryGradingPart::factory()->create([
        'school_id' => $this->school->id, 'schoolyear_id' => $this->schoolyear->id,
        'user_id' => $this->teacher->id, 'teaching_entry_area_id' => $this->area->id, 'allowed_entry_types' => 'points',
    ]);
    $entry = teachingEntryFor($this->teacher, $this->schoolyear, $this->area, [
        'properties_mode' => 'points', 'maximum_points' => 10, 'teaching_entry_grading_part_id' => $part->id,
    ]);
    $this->actingAs($this->teacher, 'sanctum')->putJson("/api/admin/teaching/entry_definitions/{$entry->id}", validEntryPayload($this->area, ['properties_mode' => 'free']))
        ->assertUnprocessable()->assertJsonValidationErrors('properties_mode');
    expect($entry->fresh()->properties_mode)->toBe('points')->and($entry->fresh()->teaching_entry_grading_part_id)->toBe($part->id);
});

test('persists independent plus summation setting and resets it when leaving plus mode', function (bool $allowsMaximum) {
    $entry = teachingEntryFor($this->teacher, $this->schoolyear, $this->area, [
        'properties_mode' => 'plus', 'allows_maximum_plus' => $allowsMaximum,
        'maximum_plus_grading_mode' => $allowsMaximum ? 'standard_percentage' : 'other',
        'property_evaluations' => [['property' => 'NA', 'evaluation' => 'ignored']],
    ]);
    expect($entry->sum_plus_evaluations)->toBeFalse();
    $this->actingAs($this->teacher, 'sanctum');
    $url = "/api/admin/teaching/entry_definitions/{$entry->id}/calculation-settings";
    foreach ([true, false, true] as $sum) {
        $this->putJson($url, ['sum_plus_evaluations' => $sum])->assertOk()
            ->assertJsonPath('data.sum_plus_evaluations', $sum)
            ->assertJsonPath('data.allows_maximum_plus', $allowsMaximum)
            ->assertJsonPath('data.maximum_plus_grading_mode', $allowsMaximum ? 'standard_percentage' : 'other')
            ->assertJsonPath('data.property_evaluations.0.evaluation', 'ignored');
        expect($entry->fresh()->sum_plus_evaluations)->toBe($sum);
    }
    $this->putJson($url, ['property_evaluations' => []])->assertOk()->assertJsonPath('data.sum_plus_evaluations', true);
    $this->putJson("/api/admin/teaching/entry_definitions/{$entry->id}", validEntryPayload($this->area, ['properties_mode' => 'free']))
        ->assertOk()->assertJsonPath('data.sum_plus_evaluations', false);
})->with([true, false]);

test('validates plus summation flag and rejects enabling it for other modes', function (string $mode, mixed $value) {
    $entry = teachingEntryFor($this->teacher, $this->schoolyear, $this->area, ['properties_mode' => $mode]);
    $this->actingAs($this->teacher, 'sanctum')->putJson("/api/admin/teaching/entry_definitions/{$entry->id}/calculation-settings", ['sum_plus_evaluations' => $value])
        ->assertUnprocessable()->assertJsonValidationErrors('sum_plus_evaluations');
    expect($entry->fresh()->sum_plus_evaluations)->toBeFalse();
})->with([['plus', null], ['plus', 'invalid'], ['free', true], ['fixed', true], ['plus_minus', true], ['points', true]]);

test('persists decimal point maximum and explicit grade thresholds independently from raw scoring', function () {
    $payload = validEntryPayload($this->area, ['properties_mode' => 'points', 'maximum_points' => 10.5]);
    $this->actingAs($this->teacher, 'sanctum');
    $id = $this->postJson('/api/admin/teaching/entry_definitions', $payload)->assertCreated()
        ->assertJsonPath('data.maximum_points', 10.5)->assertJsonPath('data.calculation_mode', 'points')
        ->assertJsonPath('data.points_grade_thresholds', null)->json('data.id');
    $thresholds = ['1' => 9.5, '2' => 8, '3' => 6.5, '4' => 5];
    $this->putJson("/api/admin/teaching/entry_definitions/{$id}/calculation-settings", ['points_grade_thresholds' => $thresholds])
        ->assertOk()->assertJsonPath('data.points_grade_thresholds.1', 9.5);
    $entry = TeachingEntryDefinition::findOrFail($id);
    expect($entry->resolvePropertyEvaluation('6.5'))->toBe(6.5)
        ->and($entry->resolvePropertyEvaluation('11'))->toBeNull()
        ->and($entry->gradeForPoints(9.5))->toBe(1)->and($entry->gradeForPoints(8))->toBe(2)
        ->and($entry->gradeForPoints(6.5))->toBe(3)->and($entry->gradeForPoints(5))->toBe(4)
        ->and($entry->gradeForPoints(4.9))->toBe(5)->and($entry->gradeForPoints(11))->toBeNull()
        ->and($entry->supportsFreeGrading())->toBeFalse();
    $this->putJson("/api/admin/teaching/entry_definitions/{$id}", $payload)->assertOk()->assertJsonPath('data.points_grade_thresholds.1', 9.5);
    $this->putJson("/api/admin/teaching/entry_definitions/{$id}", [...$payload, 'maximum_points' => 8])
        ->assertOk()->assertJsonPath('data.points_grade_thresholds', null);
    $this->putJson("/api/admin/teaching/entry_definitions/{$id}", [...$payload, 'properties_mode' => 'free'])
        ->assertOk()->assertJsonPath('data.maximum_points', null)->assertJsonPath('data.points_grade_thresholds', null);
});

test('rejects invalid maximum points on create and update', function (mixed $maximum) {
    $entry = teachingEntryFor($this->teacher, $this->schoolyear, $this->area);
    $payload = validEntryPayload($this->area, ['properties_mode' => 'points', 'maximum_points' => $maximum]);
    $this->actingAs($this->teacher, 'sanctum')->postJson('/api/admin/teaching/entry_definitions', $payload)
        ->assertUnprocessable()->assertJsonValidationErrors('maximum_points');
    $this->putJson("/api/admin/teaching/entry_definitions/{$entry->id}", $payload)
        ->assertUnprocessable()->assertJsonValidationErrors('maximum_points');
})->with([null, 0, -1, 'abc', '1e999', true]);

test('rejects incomplete unordered or out of range point thresholds', function (mixed $thresholds) {
    $entry = teachingEntryFor($this->teacher, $this->schoolyear, $this->area, ['properties_mode' => 'points', 'maximum_points' => 10]);
    $this->actingAs($this->teacher, 'sanctum')->putJson("/api/admin/teaching/entry_definitions/{$entry->id}/calculation-settings", ['points_grade_thresholds' => $thresholds])
        ->assertUnprocessable();
    expect($entry->fresh()->points_grade_thresholds)->toBeNull();
})->with([[null], [[]], [[1 => 9, 2 => 8, 3 => 7]], [[1 => 11, 2 => 8, 3 => 7, 4 => 6]], [[1 => 9, 2 => 9, 3 => 7, 4 => 6]], [[1 => 9, 2 => 8, 3 => 7, 4 => -1]], [[1 => '1e999', 2 => 8, 3 => 7, 4 => 6]]]);

beforeEach(function () {
    Role::firstOrCreate(['name' => 'teacher', 'guard_name' => 'web']);
    Role::firstOrCreate(['name' => 'user', 'guard_name' => 'web']);
    $this->school = School::factory()->create();
    $this->schoolyear = Schoolyear::factory()->create(['school_id' => $this->school->id]);
    SchoolTool::factory()->create([
        'school_id' => $this->school->id,
        'active_schoolyear_id' => $this->schoolyear->id,
        'teaching_visible_admin' => true,
    ]);
    $licence = Licence::firstOrCreate(['name' => 'Lehrertool'], ['long_name' => 'Lehrertool', 'is_selectable' => true]);
    $this->school->licences()->attach($licence->id, ['valid_until' => now()->addYear()->toDateString()]);
    $this->teacher = User::factory()->create(['school_id' => $this->school->id, 'schoolyear_id' => $this->schoolyear->id]);
    $this->teacher->assignRole('teacher');
    $this->otherTeacher = User::factory()->create(['school_id' => $this->school->id, 'schoolyear_id' => $this->schoolyear->id]);
    $this->otherTeacher->assignRole('teacher');
    $this->area = definitionAreaFor($this->teacher, $this->schoolyear, 'Unterstufe');
    $this->otherArea = definitionAreaFor($this->teacher, $this->schoolyear, 'Oberstufe');
    $this->foreignArea = definitionAreaFor($this->otherTeacher, $this->schoolyear, 'Fremd');
});

test('sign property modes persist and retain compatible calculation mappings', function (string $mode) {
    $this->actingAs($this->teacher, 'sanctum');
    $payload = validEntryPayload($this->area, ['properties_mode' => $mode, 'fixed_properties' => []]);
    $id = $this->postJson('/api/admin/teaching/entry_definitions', $payload)
        ->assertCreated()->assertJsonPath('data.properties_mode', $mode)->json('data.id');
    $mapping = [['property' => '+++', 'evaluation' => 3]];
    $this->putJson("/api/admin/teaching/entry_definitions/{$id}/calculation-settings", [
        'property_evaluations' => $mapping,
    ])->assertOk();
    $this->putJson("/api/admin/teaching/entry_definitions/{$id}", $payload)
        ->assertOk()->assertJsonPath('data.properties_mode', $mode)
        ->assertJsonPath('data.property_evaluations', $mapping);
    $this->putJson("/api/admin/teaching/entry_definitions/{$id}/calculation-settings", [
        'property_evaluations' => [['property' => '+-', 'evaluation' => 0]],
    ])->assertUnprocessable()->assertJsonValidationErrors('property_evaluations.0.property');
})->with(['plus', 'plus_minus']);

test('switching sign modes removes only incompatible calculation mappings', function () {
    $this->actingAs($this->teacher, 'sanctum');
    $mapping = [['property' => '+++', 'evaluation' => 3], ['property' => '--', 'evaluation' => -2]];
    $entry = teachingEntryFor($this->teacher, $this->schoolyear, $this->area, [
        'properties_mode' => 'plus_minus', 'fixed_properties' => [], 'property_evaluations' => $mapping,
        'calculation_mode' => 'individual',
    ]);
    $this->putJson("/api/admin/teaching/entry_definitions/{$entry->id}", validEntryPayload($this->area, [
        'properties_mode' => 'plus', 'fixed_properties' => [],
    ]))->assertOk()->assertJsonPath('data.property_evaluations', [$mapping[0]])
        ->assertJsonPath('data.calculation_mode', 'plus_minus');
});

function definitionAreaFor(User $user, Schoolyear $schoolyear, string $name): TeachingEntryArea
{
    return TeachingEntryArea::query()->create([
        'school_id' => $user->school_id,
        'schoolyear_id' => $schoolyear->id,
        'user_id' => $user->id,
        'name' => $name,
    ]);
}

function teachingEntryFor(User $user, Schoolyear $year, TeachingEntryArea $area, array $attributes = []): TeachingEntryDefinition
{
    $propertiesMode = $attributes['properties_mode'] ?? 'fixed';

    return TeachingEntryDefinition::query()->create([
        'school_id' => $user->school_id,
        'schoolyear_id' => $year->id,
        'user_id' => $user->id,
        'teaching_entry_area_id' => $area->id,
        'short_name' => 'M',
        'name' => 'Mitarbeit',
        'description' => null,
        'category' => 'Benotung',
        'has_properties' => true,
        'properties_mode' => $propertiesMode,
        'fixed_properties' => in_array($propertiesMode, ['fixed', 'free'], true) ? ['+', '-'] : [],
        'has_notifications' => false,
        'notification_recipients' => [],
        'has_table_marking' => false,
        'table_marking_color' => null,
        ...$attributes,
    ]);
}

function definitionCourseFor(User $user, Schoolyear $schoolyear, TeachingEntryArea $area, array $attributes = []): TeachingCourse
{
    return TeachingCourse::factory()->create([
        'school_id' => $user->school_id,
        'schoolyear_id' => $schoolyear->id,
        'user_id' => $user->id,
        'teaching_entry_area_id' => $area->id,
        ...$attributes,
    ]);
}

function definitionStudentEntryFor(TeachingCourse $course, User $student, string $type, ?string $grade = '+'): TeachingCourseStudentEntry
{
    return TeachingCourseStudentEntry::query()->create([
        'teaching_course_id' => $course->id,
        'user_id' => $student->id,
        'type' => $type,
        'grade' => $grade,
    ]);
}

function validEntryPayload(TeachingEntryArea $area, array $attributes = []): array
{
    return [
        'teaching_entry_area_id' => $area->id,
        'short_name' => 'A',
        'name' => 'Abfrage',
        'description' => null,
        'category' => 'Benotung',
        'has_properties' => true,
        'properties_mode' => 'fixed',
        'fixed_properties' => ['+', '-'],
        'has_notifications' => false,
        'notification_recipients' => [],
        'has_table_marking' => false,
        'table_marking_color' => null,
        ...$attributes,
    ];
}

test('entry definitions require authentication and a teaching role', function () {
    $this->getJson('/api/admin/teaching/entry_definitions')->assertUnauthorized();
    $user = User::factory()->create(['school_id' => $this->school->id, 'schoolyear_id' => $this->schoolyear->id]);
    $user->assignRole('user');
    $this->actingAs($user, 'sanctum')->getJson('/api/admin/teaching/entry_definitions')->assertForbidden();
});

test('index returns only owned definitions', function () {
    $entry = teachingEntryFor($this->teacher, $this->schoolyear, $this->area);
    teachingEntryFor($this->otherTeacher, $this->schoolyear, $this->foreignArea);

    $this->actingAs($this->teacher, 'sanctum')
        ->getJson('/api/admin/teaching/entry_definitions')
        ->assertOk()
        ->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.id', $entry->id)
        ->assertJsonPath('data.0.teaching_entry_area_id', $this->area->id)
        ->assertJsonPath('data.0.has_table_marking', false)
        ->assertJsonPath('data.0.table_marking_color', null);
});

test('store creates and normalizes a definition', function () {
    $response = $this->actingAs($this->teacher, 'sanctum')->postJson(
        '/api/admin/teaching/entry_definitions',
        validEntryPayload($this->area, [
            'short_name' => 'ab123',
            'name' => '  Kurze Abfrage  ',
            'description' => '  Wiederholt die Grundlagen.  ',
        ])
    );

    $response->assertCreated()
        ->assertJsonPath('data.short_name', 'AB123')
        ->assertJsonPath('data.name', 'Kurze Abfrage')
        ->assertJsonPath('data.description', 'Wiederholt die Grundlagen.')
        ->assertJsonPath('data.teaching_entry_area_id', $this->area->id);

    expect(TeachingEntryDefinition::query()->findOrFail($response->json('data.id'))->description)
        ->toBe('Wiederholt die Grundlagen.');
});

test('update clears a blank description and descriptions are limited to 1024 characters', function () {
    $entry = teachingEntryFor($this->teacher, $this->schoolyear, $this->area, [
        'description' => 'Bisherige Beschreibung',
    ]);
    $this->actingAs($this->teacher, 'sanctum');

    $this->putJson(
        "/api/admin/teaching/entry_definitions/{$entry->id}",
        validEntryPayload($this->area, ['short_name' => 'M', 'description' => '   '])
    )->assertOk()
        ->assertJsonPath('data.description', null);

    expect($entry->refresh()->description)->toBeNull();

    $this->postJson(
        '/api/admin/teaching/entry_definitions',
        validEntryPayload($this->area, ['description' => str_repeat('a', 1025)])
    )->assertUnprocessable()
        ->assertJsonValidationErrors('description');
});

test('store and update preserve zero as a fixed property', function () {
    $response = $this->actingAs($this->teacher, 'sanctum')->postJson(
        '/api/admin/teaching/entry_definitions',
        validEntryPayload($this->area, ['fixed_properties' => ['0', ' 1 ']])
    );

    $response->assertCreated()
        ->assertJsonPath('data.fixed_properties', ['0', '1']);

    $entryId = $response->json('data.id');

    $this->putJson(
        "/api/admin/teaching/entry_definitions/{$entryId}",
        validEntryPayload($this->area, ['fixed_properties' => ['0', ' 2 ']])
    )->assertOk()
        ->assertJsonPath('data.fixed_properties', ['0', '2']);
});

test('grading entries persist an allowed table marking color', function (string $color) {
    $response = $this->actingAs($this->teacher, 'sanctum')->postJson(
        '/api/admin/teaching/entry_definitions',
        validEntryPayload($this->area, [
            'has_table_marking' => true,
            'table_marking_color' => $color,
        ])
    );

    $response->assertCreated()
        ->assertJsonPath('data.has_table_marking', true)
        ->assertJsonPath('data.table_marking_color', $color);

    $entry = TeachingEntryDefinition::query()->findOrFail($response->json('data.id'));

    expect($entry->has_table_marking)->toBeTrue()
        ->and($entry->table_marking_color)->toBe($color);
})->with(TeachingEntryDefinition::TableMarkingColors);

test('table marking requires one of the five configured colors', function () {
    $this->actingAs($this->teacher, 'sanctum');

    $this->postJson('/api/admin/teaching/entry_definitions', validEntryPayload($this->area, [
        'has_table_marking' => true,
        'table_marking_color' => null,
    ]))->assertUnprocessable()->assertJsonValidationErrors('table_marking_color');

    $this->postJson('/api/admin/teaching/entry_definitions', validEntryPayload($this->area, [
        'has_table_marking' => true,
        'table_marking_color' => 'teal',
    ]))->assertUnprocessable()->assertJsonValidationErrors('table_marking_color');
});

test('disabled and non grading entries clear table marking', function () {
    $entry = teachingEntryFor($this->teacher, $this->schoolyear, $this->area, [
        'has_table_marking' => true,
        'table_marking_color' => 'purple',
    ]);
    $this->actingAs($this->teacher, 'sanctum');

    $this->putJson(
        "/api/admin/teaching/entry_definitions/{$entry->id}",
        validEntryPayload($this->area, [
            'short_name' => 'M',
            'has_table_marking' => false,
            'table_marking_color' => 'red',
        ])
    )->assertOk()
        ->assertJsonPath('data.has_table_marking', false)
        ->assertJsonPath('data.table_marking_color', null);

    $this->putJson(
        "/api/admin/teaching/entry_definitions/{$entry->id}",
        validEntryPayload($this->area, [
            'short_name' => 'M',
            'category' => 'Verhalten',
            'has_table_marking' => true,
            'table_marking_color' => 'green',
        ])
    )->assertOk()
        ->assertJsonPath('data.has_table_marking', false)
        ->assertJsonPath('data.table_marking_color', null);
});

test('store persists scoped notification recipients for behaviour entries and removes properties', function () {
    $response = $this->actingAs($this->teacher, 'sanctum')->postJson(
        '/api/admin/teaching/entry_definitions',
        validEntryPayload($this->area, [
            'category' => 'Verhalten',
            'has_properties' => true,
            'has_notifications' => true,
            'notification_recipients' => ['class_teacher', 'parents'],
        ])
    );

    $response->assertCreated()
        ->assertJsonPath('data.has_properties', false)
        ->assertJsonPath('data.properties_mode', 'free')
        ->assertJsonPath('data.fixed_properties', [])
        ->assertJsonPath('data.has_notifications', true)
        ->assertJsonPath('data.notification_recipients', ['class_teacher', 'parents']);

    $entry = TeachingEntryDefinition::query()->findOrFail($response->json('data.id'));

    expect($entry->user_id)->toBe($this->teacher->id)
        ->and($entry->school_id)->toBe($this->school->id)
        ->and($entry->schoolyear_id)->toBe($this->schoolyear->id)
        ->and($entry->notification_recipients)->toBe(['class_teacher', 'parents']);
});

test('notification recipients are validated', function () {
    $this->actingAs($this->teacher, 'sanctum')->postJson(
        '/api/admin/teaching/entry_definitions',
        validEntryPayload($this->area, [
            'category' => 'Weitere',
            'has_notifications' => true,
            'notification_recipients' => ['parents', 'unknown'],
        ])
    )->assertUnprocessable()->assertJsonValidationErrors('notification_recipients.1');
});

test('edu.FLOW information persists independently of notification delivery', function () {
    $this->actingAs($this->teacher, 'sanctum');
    $url = '/api/admin/teaching/entry_definitions';
    $payload = validEntryPayload($this->area, [
        'category' => 'Verhalten',
        'has_notifications' => false,
    ]);

    $id = $this->postJson($url, $payload)->assertCreated()
        ->assertJsonPath('data.eduflow_info', false)
        ->json('data.id');

    $this->putJson("$url/$id", [...$payload, 'eduflow_info' => true])->assertOk()
        ->assertJsonPath('data.eduflow_info', true)
        ->assertJsonPath('data.has_notifications', false)
        ->assertJsonPath('data.notification_recipients', []);
    $this->getJson($url)->assertOk()->assertJsonPath('data.0.eduflow_info', true);

    $this->putJson("$url/$id", $payload)->assertOk()->assertJsonPath('data.eduflow_info', true);
    $this->putJson("$url/$id", [...$payload, 'eduflow_info' => false])->assertOk()
        ->assertJsonPath('data.eduflow_info', false);
    $this->getJson($url)->assertOk()->assertJsonPath('data.0.eduflow_info', false);

    $this->putJson("$url/$id", [...$payload, 'eduflow_info' => 'invalid'])->assertUnprocessable()
        ->assertJsonValidationErrors('eduflow_info');
    $this->putJson("$url/$id", validEntryPayload($this->area, ['eduflow_info' => true]))->assertOk()
        ->assertJsonPath('data.eduflow_info', false);
});

test('grading entries and disabled notifications clear recipients', function () {
    $entry = teachingEntryFor($this->teacher, $this->schoolyear, $this->area, [
        'category' => 'Verhalten',
        'has_notifications' => true,
        'notification_recipients' => ['parents'],
    ]);

    $this->actingAs($this->teacher, 'sanctum')->putJson(
        "/api/admin/teaching/entry_definitions/{$entry->id}",
        validEntryPayload($this->area, [
            'short_name' => 'M',
            'has_notifications' => true,
            'notification_recipients' => ['student'],
        ])
    )->assertOk()
        ->assertJsonPath('data.has_notifications', false)
        ->assertJsonPath('data.notification_recipients', []);

    $this->putJson(
        "/api/admin/teaching/entry_definitions/{$entry->id}",
        validEntryPayload($this->area, [
            'short_name' => 'M',
            'category' => 'Weitere',
            'has_notifications' => false,
            'notification_recipients' => ['class_teacher'],
        ])
    )->assertOk()
        ->assertJsonPath('data.has_notifications', false)
        ->assertJsonPath('data.notification_recipients', []);
});

test('short names are unique within an area and foreign areas are rejected', function () {
    teachingEntryFor($this->teacher, $this->schoolyear, $this->area);
    $this->actingAs($this->teacher, 'sanctum');

    $this->postJson('/api/admin/teaching/entry_definitions', validEntryPayload($this->area, ['short_name' => 'M']))
        ->assertUnprocessable()->assertJsonValidationErrors('short_name');
    $this->postJson('/api/admin/teaching/entry_definitions', validEntryPayload($this->otherArea, ['short_name' => 'M']))
        ->assertCreated();
    $this->postJson('/api/admin/teaching/entry_definitions', validEntryPayload($this->foreignArea))
        ->assertUnprocessable()->assertJsonValidationErrors('teaching_entry_area_id');
});

test('updating accepts and stores five characters but rejects six', function () {
    $entry = teachingEntryFor($this->teacher, $this->schoolyear, $this->area);
    $this->actingAs($this->teacher, 'sanctum');
    $url = "/api/admin/teaching/entry_definitions/{$entry->id}";

    $this->putJson($url, validEntryPayload($this->area, ['short_name' => 'test1']))
        ->assertOk()->assertJsonPath('data.short_name', 'TEST1');
    $this->putJson($url, validEntryPayload($this->area, ['short_name' => 'test12']))
        ->assertUnprocessable()->assertJsonValidationErrors('short_name');
    expect($entry->refresh()->short_name)->toBe('TEST1');
});

test('update can move an entry to another area and clears irrelevant properties', function () {
    $entry = teachingEntryFor($this->teacher, $this->schoolyear, $this->area);
    $response = $this->actingAs($this->teacher, 'sanctum')->putJson(
        "/api/admin/teaching/entry_definitions/{$entry->id}",
        validEntryPayload($this->otherArea, [
            'short_name' => 'I', 'name' => 'Information', 'category' => 'Weitere',
            'has_properties' => true, 'properties_mode' => 'fixed', 'fixed_properties' => ['ignored'],
            'has_notifications' => true, 'notification_recipients' => ['student'],
        ])
    );

    $response->assertOk()
        ->assertJsonPath('data.teaching_entry_area_id', $this->otherArea->id)
        ->assertJsonPath('data.properties_mode', 'free')
        ->assertJsonPath('data.fixed_properties', [])
        ->assertJsonPath('data.has_notifications', true)
        ->assertJsonPath('data.notification_recipients', ['student']);
});

test('changing an assigned entry area or category clears its grading part assignment', function (array $payloadOverrides) {
    $gradingPart = TeachingEntryGradingPart::factory()->create([
        'school_id' => $this->school->id,
        'schoolyear_id' => $this->schoolyear->id,
        'user_id' => $this->teacher->id,
        'teaching_entry_area_id' => $this->area->id,
    ]);
    $entry = teachingEntryFor($this->teacher, $this->schoolyear, $this->area, [
        'teaching_entry_grading_part_id' => $gradingPart->id,
    ]);

    $this->actingAs($this->teacher, 'sanctum')
        ->putJson(
            "/api/admin/teaching/entry_definitions/{$entry->id}",
            validEntryPayload($this->area, ['short_name' => 'M', ...$payloadOverrides])
        )
        ->assertOk()
        ->assertJsonPath('data.teaching_entry_grading_part_id', null);

    expect($entry->refresh()->teaching_entry_grading_part_id)->toBeNull();
})->with([
    'area changes' => fn () => ['teaching_entry_area_id' => $this->otherArea->id],
    'category changes' => [['category' => 'Verhalten']],
]);

test('update and destroy reject foreign entries and destroy removes an owned entry', function () {
    $foreign = teachingEntryFor($this->otherTeacher, $this->schoolyear, $this->foreignArea);
    $owned = teachingEntryFor($this->teacher, $this->schoolyear, $this->area, ['short_name' => 'A']);
    $this->actingAs($this->teacher, 'sanctum');

    $this->putJson("/api/admin/teaching/entry_definitions/{$foreign->id}", validEntryPayload($this->area))->assertForbidden();
    $this->deleteJson("/api/admin/teaching/entry_definitions/{$foreign->id}")->assertForbidden();
    $this->deleteJson("/api/admin/teaching/entry_definitions/{$owned->id}")->assertNoContent();
    $this->assertModelMissing($owned);
});

test('index marks grading definitions used by course student entries or ungraded works without n+1 queries', function () {
    $student = User::factory()->create(['school_id' => $this->school->id, 'schoolyear_id' => $this->schoolyear->id]);
    $course = definitionCourseFor($this->teacher, $this->schoolyear, $this->area);

    $usedByEntry = teachingEntryFor($this->teacher, $this->schoolyear, $this->area, ['short_name' => 'M', 'name' => 'Mitarbeit']);
    $usedByWork = teachingEntryFor($this->teacher, $this->schoolyear, $this->area, ['short_name' => 'SA', 'name' => 'Schularbeit']);
    $unused = teachingEntryFor($this->teacher, $this->schoolyear, $this->area, ['short_name' => 'FR', 'name' => 'Freiwillige Übung']);

    definitionStudentEntryFor($course, $student, 'M');
    TeachingCourseWork::factory()->create([
        'teaching_course_id' => $course->id,
        'type' => 'SA',
        'title' => 'Unbenotete Schularbeit',
    ]);

    $response = $this->actingAs($this->teacher, 'sanctum')
        ->getJson('/api/admin/teaching/entry_definitions')
        ->assertOk()
        ->assertJsonCount(3, 'data');

    $byId = collect($response->json('data'))->keyBy('id');
    expect($byId[$usedByEntry->id]['is_in_use'])->toBeTrue()
        ->and($byId[$usedByWork->id]['is_in_use'])->toBeTrue()
        ->and($byId[$unused->id]['is_in_use'])->toBeFalse()
        ->and(TeachingCourseStudentEntry::query()->where('type', 'SA')->exists())->toBeFalse();

    DB::enableQueryLog();
    $this->getJson('/api/admin/teaching/entry_definitions')->assertOk();
    $baselineQueryCount = count(DB::getQueryLog());
    DB::disableQueryLog();
    DB::flushQueryLog();

    foreach (['Z1', 'Z2', 'Z3'] as $code) {
        teachingEntryFor($this->teacher, $this->schoolyear, $this->area, ['short_name' => $code, 'name' => 'Typ '.$code]);
    }
    definitionStudentEntryFor($course, $student, 'Z1');
    TeachingCourseWork::factory()->create(['teaching_course_id' => $course->id, 'type' => 'Z2']);

    DB::enableQueryLog();
    $expanded = $this->getJson('/api/admin/teaching/entry_definitions')->assertOk();
    $expandedQueryCount = count(DB::getQueryLog());
    DB::disableQueryLog();
    DB::flushQueryLog();

    $byId = collect($expanded->json('data'))->keyBy('id');
    $byCode = collect($expanded->json('data'))->keyBy('short_name');
    expect($byId[$usedByEntry->id]['is_in_use'])->toBeTrue()
        ->and($byId[$usedByWork->id]['is_in_use'])->toBeTrue()
        ->and($byId[$unused->id]['is_in_use'])->toBeFalse()
        ->and($byCode['Z1']['is_in_use'])->toBeTrue()
        ->and($byCode['Z2']['is_in_use'])->toBeTrue()
        ->and($byCode['Z3']['is_in_use'])->toBeFalse()
        ->and($expandedQueryCount)->toBe($baselineQueryCount);
});

test('destroy blocks used grading definitions with 409 and leaves all rows intact', function (string $source) {
    $student = User::factory()->create(['school_id' => $this->school->id, 'schoolyear_id' => $this->schoolyear->id]);
    $course = definitionCourseFor($this->teacher, $this->schoolyear, $this->area);
    $entry = teachingEntryFor($this->teacher, $this->schoolyear, $this->area, ['short_name' => 'M']);

    $studentEntry = null;
    $work = null;
    if ($source !== 'work') {
        $studentEntry = definitionStudentEntryFor($course, $student, 'M', $source === 'ungraded entry' ? null : '+');
    }
    if ($source === 'work') {
        $work = TeachingCourseWork::factory()->create(['teaching_course_id' => $course->id, 'type' => 'M']);
    }

    $this->actingAs($this->teacher, 'sanctum')
        ->getJson('/api/admin/teaching/entry_definitions')
        ->assertOk()
        ->assertJsonPath('data.0.is_in_use', true);

    $this->deleteJson("/api/admin/teaching/entry_definitions/{$entry->id}")
        ->assertConflict()
        ->assertJsonPath('message', 'Diese Leistungsart wird in diesem Schuljahr bereits verwendet und kann nicht gelöscht werden.');

    $this->assertModelExists($entry);
    if ($studentEntry !== null) {
        $this->assertModelExists($studentEntry);
    }
    if ($work !== null) {
        $this->assertModelExists($work);
    }
})->with(['student entry', 'ungraded entry', 'work']);

test('matching type outside the same area schoolyear school or teacher or outside grading does not block deletion', function (string $scenario, string $category, string $shortName) {
    $student = User::factory()->create(['school_id' => $this->school->id, 'schoolyear_id' => $this->schoolyear->id]);
    $overrides = match ($scenario) {
        'other area' => ['teaching_entry_area_id' => $this->otherArea->id],
        'other schoolyear' => ['schoolyear_id' => Schoolyear::factory()->create(['school_id' => $this->school->id])->id],
        'other teacher' => ['user_id' => $this->otherTeacher->id],
        'other school' => ['school_id' => School::factory()->create()->id],
        'same context' => [],
        default => throw new InvalidArgumentException("Unknown scenario {$scenario}"),
    };
    $categoryAttributes = $category === 'Benotung' ? [] : ['has_properties' => false, 'has_notifications' => false];
    $entry = teachingEntryFor($this->teacher, $this->schoolyear, $this->area, [
        'short_name' => $shortName,
        'category' => $category,
        ...$categoryAttributes,
    ]);

    $course = definitionCourseFor($this->teacher, $this->schoolyear, $this->area, $overrides);
    definitionStudentEntryFor($course, $student, $shortName);
    TeachingCourseWork::factory()->create(['teaching_course_id' => $course->id, 'type' => $shortName]);

    $this->actingAs($this->teacher, 'sanctum')
        ->getJson('/api/admin/teaching/entry_definitions')
        ->assertOk()
        ->assertJsonPath('data.0.is_in_use', false);

    $this->putJson("/api/admin/teaching/entry_definitions/{$entry->id}", validEntryPayload($this->area, [
        'short_name' => $shortName, 'category' => $category,
    ]))->assertOk()->assertJsonPath('data.is_in_use', false);

    $this->deleteJson("/api/admin/teaching/entry_definitions/{$entry->id}")->assertNoContent();
    $this->assertModelMissing($entry);
})->with([
    'other area' => ['other area', 'Benotung', 'M'],
    'other schoolyear' => ['other schoolyear', 'Benotung', 'M'],
    'other teacher' => ['other teacher', 'Benotung', 'M'],
    'other school' => ['other school', 'Benotung', 'M'],
    'behaviour category' => ['same context', 'Verhalten', 'BV'],
    'other category with grading type' => ['same context', 'Weitere', 'M'],
]);

test('update returns fresh is_in_use after short name area or category changes and destroy follows new state', function () {
    $course = definitionCourseFor($this->teacher, $this->schoolyear, $this->area);
    TeachingCourseWork::factory()->create(['teaching_course_id' => $course->id, 'type' => 'SA']);

    $entry = teachingEntryFor($this->teacher, $this->schoolyear, $this->area, ['short_name' => 'M']);
    $this->actingAs($this->teacher, 'sanctum');

    $this->putJson("/api/admin/teaching/entry_definitions/{$entry->id}", validEntryPayload($this->area, ['short_name' => 'sa']))
        ->assertOk()
        ->assertJsonPath('data.short_name', 'SA')
        ->assertJsonPath('data.is_in_use', true);
    $this->deleteJson("/api/admin/teaching/entry_definitions/{$entry->id}")->assertConflict();

    $this->putJson("/api/admin/teaching/entry_definitions/{$entry->id}", validEntryPayload($this->otherArea, ['short_name' => 'SA']))
        ->assertOk()
        ->assertJsonPath('data.teaching_entry_area_id', $this->otherArea->id)
        ->assertJsonPath('data.is_in_use', false);

    $this->putJson("/api/admin/teaching/entry_definitions/{$entry->id}", validEntryPayload($this->area, ['short_name' => 'SA']))
        ->assertOk()
        ->assertJsonPath('data.is_in_use', true);

    $this->putJson("/api/admin/teaching/entry_definitions/{$entry->id}", validEntryPayload($this->area, [
        'short_name' => 'SA', 'category' => 'Verhalten',
    ]))->assertOk()
        ->assertJsonPath('data.category', 'Verhalten')
        ->assertJsonPath('data.is_in_use', false);

    $this->deleteJson("/api/admin/teaching/entry_definitions/{$entry->id}")->assertNoContent();
    $this->assertModelMissing($entry);
});

test('store returns is_in_use while calculation settings resource responses omit it', function () {
    $this->actingAs($this->teacher, 'sanctum');
    $id = $this->postJson('/api/admin/teaching/entry_definitions', validEntryPayload($this->area))
        ->assertCreated()
        ->assertJsonPath('data.is_in_use', false)
        ->json('data.id');

    $this->putJson("/api/admin/teaching/entry_definitions/{$id}/calculation-settings", [
        'property_evaluations' => [['property' => '+', 'evaluation' => 1]],
    ])->assertOk()
        ->assertJsonPath('data.short_name', 'A')
        ->assertJsonMissingPath('data.is_in_use');
});

test('destroy checks ownership before blocking a used definition', function () {
    $foreign = teachingEntryFor($this->otherTeacher, $this->schoolyear, $this->foreignArea, ['short_name' => 'F']);
    $foreignCourse = definitionCourseFor($this->otherTeacher, $this->schoolyear, $this->foreignArea);
    TeachingCourseWork::factory()->create(['teaching_course_id' => $foreignCourse->id, 'type' => 'F']);

    $this->actingAs($this->teacher, 'sanctum')
        ->deleteJson("/api/admin/teaching/entry_definitions/{$foreign->id}")
        ->assertForbidden();

    $this->assertModelExists($foreign);
});

test('calculation settings save explicit property evaluations without changing the entry definition', function () {
    $entry = teachingEntryFor($this->teacher, $this->schoolyear, $this->area, ['fixed_properties' => ['+', '-', '0', 'X']]);
    $evaluations = [
        ['property' => '+', 'evaluation' => -0.5],
        ['property' => '-', 'evaluation' => 1],
        ['property' => '0', 'evaluation' => 0],
        ['property' => 'X', 'evaluation' => 'ignored'],
    ];

    $this->actingAs($this->teacher, 'sanctum')
        ->putJson("/api/admin/teaching/entry_definitions/{$entry->id}/calculation-settings", [
            'property_evaluations' => $evaluations,
            'name' => 'Must not change',
            'fixed_properties' => ['Other'],
            'teaching_entry_area_id' => $this->otherArea->id,
        ])
        ->assertOk()
        ->assertJsonPath('data.property_evaluations', $evaluations)
        ->assertJsonPath('data.name', 'Mitarbeit')
        ->assertJsonPath('data.fixed_properties', ['+', '-', '0', 'X'])
        ->assertJsonPath('data.teaching_entry_area_id', $this->area->id);

    expect($entry->refresh()->property_evaluations)->toBe($evaluations);
    $this->getJson('/api/admin/teaching/entry_definitions')->assertOk()->assertJsonPath('data.0.property_evaluations', $evaluations);

    $this->putJson("/api/admin/teaching/entry_definitions/{$entry->id}/calculation-settings", ['property_evaluations' => [$evaluations[2]]])
        ->assertOk()->assertJsonPath('data.property_evaluations', [$evaluations[2]]);
    $this->putJson("/api/admin/teaching/entry_definitions/{$entry->id}/calculation-settings", ['property_evaluations' => []])
        ->assertOk()->assertJsonPath('data.property_evaluations', []);
});

test('calculation settings reject malformed or unknown property evaluations', function (array $payload, string $error) {
    $entry = teachingEntryFor($this->teacher, $this->schoolyear, $this->area, ['fixed_properties' => ['+', '-', '01']]);

    $this->actingAs($this->teacher, 'sanctum')
        ->putJson("/api/admin/teaching/entry_definitions/{$entry->id}/calculation-settings", $payload)
        ->assertUnprocessable()
        ->assertJsonValidationErrors($error);

    expect($entry->refresh()->property_evaluations)->toBeNull();
})->with([
    'missing list' => [[], 'property_evaluations'],
    'null list' => [['property_evaluations' => null], 'property_evaluations'],
    'unknown property' => [['property_evaluations' => [['property' => 'Other', 'evaluation' => 1]]], 'property_evaluations.0.property'],
    'numeric property requires exact match' => [['property_evaluations' => [['property' => '1', 'evaluation' => 1]]], 'property_evaluations.0.property'],
    'unknown evaluation' => [['property_evaluations' => [['property' => '+', 'evaluation' => 'automatic']]], 'property_evaluations.0.evaluation'],
    'old label not accepted on write' => [['property_evaluations' => [['property' => '+', 'evaluation' => 'positive']]], 'property_evaluations.0.evaluation'],
    'infinite number string' => [['property_evaluations' => [['property' => '+', 'evaluation' => '1e999']]], 'property_evaluations.0.evaluation'],
    'boolean is not a number' => [['property_evaluations' => [['property' => '+', 'evaluation' => true]]], 'property_evaluations.0.evaluation'],
    'array is not a number' => [['property_evaluations' => [['property' => '+', 'evaluation' => [1]]]], 'property_evaluations.0.evaluation'],
    'missing evaluation' => [['property_evaluations' => [['property' => '+']]], 'property_evaluations.0.evaluation'],
    'unexpected nested field' => [['property_evaluations' => [['property' => '+', 'evaluation' => 1, 'weight' => 5]]], 'property_evaluations.0'],
    'duplicate property' => [['property_evaluations' => [
        ['property' => '+', 'evaluation' => 1],
        ['property' => '+', 'evaluation' => -1],
    ]], 'property_evaluations.0.property'],
]);

test('calculation settings require a grading entry with properties', function (array $attributes) {
    $entry = teachingEntryFor($this->teacher, $this->schoolyear, $this->area, $attributes);

    $this->actingAs($this->teacher, 'sanctum')
        ->putJson("/api/admin/teaching/entry_definitions/{$entry->id}/calculation-settings", ['property_evaluations' => []])
        ->assertUnprocessable()
        ->assertJsonValidationErrors('property_evaluations');
})->with([
    'behaviour entry' => [['category' => 'Verhalten']],
    'other entry' => [['category' => 'Weitere']],
    'disabled properties' => [['has_properties' => false]],
]);

test('calculation settings enforce authentication role owner school and schoolyear', function () {
    $entry = teachingEntryFor($this->teacher, $this->schoolyear, $this->area);
    $payload = ['property_evaluations' => [['property' => '+', 'evaluation' => 1]]];
    $url = "/api/admin/teaching/entry_definitions/{$entry->id}/calculation-settings";
    $this->putJson($url, $payload)->assertUnauthorized();

    $this->actingAs($this->otherTeacher, 'sanctum')->putJson($url, $payload)->assertForbidden();
    $this->teacher->syncRoles(['user']);
    $this->actingAs($this->teacher, 'sanctum')->putJson($url, $payload)->assertForbidden();
    $this->teacher->syncRoles(['teacher']);

    $entry->update(['schoolyear_id' => Schoolyear::factory()->create(['school_id' => $this->school->id])->id]);
    $this->putJson($url, $payload)->assertForbidden();
    $entry->update(['schoolyear_id' => $this->schoolyear->id, 'school_id' => School::factory()->create()->id]);
    $this->putJson($url, $payload)->assertForbidden();

    expect($entry->refresh()->property_evaluations)->toBeNull();
});

test('general definition updates preserve classifications and prune removed properties', function () {
    $positive = ['property' => '+', 'evaluation' => 1];
    $negative = ['property' => '-', 'evaluation' => -1];
    $entry = teachingEntryFor($this->teacher, $this->schoolyear, $this->area, ['property_evaluations' => [$positive, $negative]]);
    $this->actingAs($this->teacher, 'sanctum');

    $this->putJson("/api/admin/teaching/entry_definitions/{$entry->id}", validEntryPayload($this->area, [
        'name' => 'Renamed',
    ]))->assertOk()->assertJsonPath('data.property_evaluations', [$positive, $negative]);

    $this->putJson("/api/admin/teaching/entry_definitions/{$entry->id}", validEntryPayload($this->area, [
        'fixed_properties' => ['-', 'New'],
    ]))->assertOk()->assertJsonPath('data.property_evaluations', [$negative]);

    $this->putJson("/api/admin/teaching/entry_definitions/{$entry->id}", validEntryPayload($this->area, [
        'category' => 'Weitere',
    ]))->assertOk()->assertJsonPath('data.property_evaluations', []);
});

test('legacy classifications display as numbers and remain intact in storage through general edits', function () {
    $legacy = [
        ['property' => '+', 'evaluation' => 'positive'],
        ['property' => '-', 'evaluation' => 'negative'],
        ['property' => '0', 'evaluation' => 'neutral'],
        ['property' => 'X', 'evaluation' => 'ignored'],
    ];
    $normalized = [
        ['property' => '+', 'evaluation' => 1],
        ['property' => '-', 'evaluation' => -1],
        ['property' => '0', 'evaluation' => 0],
        ['property' => 'X', 'evaluation' => 'ignored'],
    ];
    $entry = teachingEntryFor($this->teacher, $this->schoolyear, $this->area, [
        'fixed_properties' => ['+', '-', '0', 'X'],
        'property_evaluations' => $legacy,
    ]);

    $this->actingAs($this->teacher, 'sanctum')->getJson('/api/admin/teaching/entry_definitions')
        ->assertOk()->assertJsonPath('data.0.property_evaluations', $normalized);
    expect($entry->refresh()->property_evaluations)->toBe($legacy);

    $this->putJson("/api/admin/teaching/entry_definitions/{$entry->id}", validEntryPayload($this->area, [
        'name' => 'Renamed', 'fixed_properties' => ['+', '-', '0', 'X'],
    ]))->assertOk()->assertJsonPath('data.property_evaluations', $normalized);
    expect($entry->refresh()->property_evaluations)->toBe($legacy);
});

test('numeric strings are persisted as finite numbers', function (string $input, int|float $expected) {
    $entry = teachingEntryFor($this->teacher, $this->schoolyear, $this->area);
    $evaluations = [['property' => '+', 'evaluation' => $input]];

    $this->actingAs($this->teacher, 'sanctum')
        ->putJson("/api/admin/teaching/entry_definitions/{$entry->id}/calculation-settings", ['property_evaluations' => $evaluations])
        ->assertOk()->assertJsonPath('data.property_evaluations.0.evaluation', $expected);
    expect($entry->refresh()->property_evaluations[0]['evaluation'])->toBe($expected);
})->with([
    'signed integer' => ['+1', 1],
    'decimal' => ['-1.25', -1.25],
    'zero' => ['0', 0],
    'large finite number' => ['1000000', 1000000],
]);

test('free entry property suggestions persist and do not restrict individual mappings', function () {
    $this->actingAs($this->teacher, 'sanctum');
    $payload = validEntryPayload($this->area, [
        'properties_mode' => 'free', 'fixed_properties' => ['  Schnell  ', 'Genau'],
    ]);
    $id = $this->postJson('/api/admin/teaching/entry_definitions', $payload)
        ->assertCreated()->assertJsonPath('data.fixed_properties', ['Schnell', 'Genau'])
        ->assertJsonPath('data.calculation_mode', 'individual')->json('data.id');
    $mappings = [
        ['property' => 'Schnell', 'evaluation' => 2],
        ['property' => 'Andere freie Eingabe', 'evaluation' => 1],
    ];
    $this->putJson("/api/admin/teaching/entry_definitions/{$id}/calculation-settings", ['property_evaluations' => $mappings])
        ->assertOk()->assertJsonPath('data.property_evaluations', $mappings);
    $this->putJson("/api/admin/teaching/entry_definitions/{$id}", [
        ...$payload, 'fixed_properties' => ['Genau', '  Fehlerfrei  '],
    ])->assertOk()->assertJsonPath('data.fixed_properties', ['Genau', 'Fehlerfrei'])
        ->assertJsonPath('data.property_evaluations', $mappings)
        ->assertJsonPath('data.properties_mode', 'free')
        ->assertJsonPath('data.calculation_mode', 'individual');
    $this->putJson("/api/admin/teaching/entry_definitions/{$id}", [
        ...$payload, 'fixed_properties' => [],
    ])->assertOk()->assertJsonPath('data.fixed_properties', [])
        ->assertJsonPath('data.property_evaluations', $mappings);
});

test('special properties always expose all codes for grading while legacy selections are validated only', function () {
    $this->actingAs($this->teacher, 'sanctum');
    $payload = validEntryPayload($this->area);
    $id = $this->postJson('/api/admin/teaching/entry_definitions', $payload)->assertCreated()
        ->assertJsonPath('data.enabled_special_properties', ['NA', 'VL', 'F'])->json('data.id');
    $entry = TeachingEntryDefinition::query()->findOrFail($id);
    expect($entry->getRawOriginal('enabled_special_properties'))->toBeNull();

    $legacyId = $this->postJson('/api/admin/teaching/entry_definitions', [
        ...$payload, 'short_name' => 'B', 'enabled_special_properties' => ['F'],
    ])->assertCreated()->assertJsonPath('data.enabled_special_properties', ['NA', 'VL', 'F'])->json('data.id');
    expect(TeachingEntryDefinition::query()->findOrFail($legacyId)->getRawOriginal('enabled_special_properties'))->toBeNull();
    $this->postJson('/api/admin/teaching/entry_definitions', [
        ...$payload, 'short_name' => 'C', 'enabled_special_properties' => ['X'],
    ])->assertUnprocessable()->assertJsonValidationErrors('enabled_special_properties.0');

    $entry->update(['enabled_special_properties' => ['F']]);
    $this->putJson("/api/admin/teaching/entry_definitions/{$id}", [...$payload, 'enabled_special_properties' => ['F']])
        ->assertOk()->assertJsonPath('data.enabled_special_properties', ['NA', 'VL', 'F']);
    $this->putJson("/api/admin/teaching/entry_definitions/{$id}", $payload)
        ->assertOk()->assertJsonPath('data.enabled_special_properties', ['NA', 'VL', 'F']);
    $this->putJson("/api/admin/teaching/entry_definitions/{$id}", [...$payload, 'enabled_special_properties' => []])
        ->assertOk()->assertJsonPath('data.enabled_special_properties', ['NA', 'VL', 'F']);
    expect($entry->fresh()->getRawOriginal('enabled_special_properties'))->toBe('["F"]');

    foreach ([['X'], ['F', 'F']] as $invalid) {
        $this->putJson("/api/admin/teaching/entry_definitions/{$id}", [...$payload, 'enabled_special_properties' => $invalid])
            ->assertUnprocessable()->assertJsonValidationErrors('enabled_special_properties.0');
    }
    expect($entry->fresh()->getRawOriginal('enabled_special_properties'))->toBe('["F"]');

    $this->putJson("/api/admin/teaching/entry_definitions/{$id}", validEntryPayload($this->area, [
        'category' => 'Weitere', 'has_notifications' => false, 'enabled_special_properties' => ['VL'],
    ]))->assertOk()->assertJsonPath('data.enabled_special_properties', ['VL']);
    $this->putJson("/api/admin/teaching/entry_definitions/{$id}", validEntryPayload($this->area, [
        'category' => 'Weitere', 'has_notifications' => false,
    ]))->assertOk()->assertJsonPath('data.enabled_special_properties', ['VL']);
    expect($entry->fresh()->getRawOriginal('enabled_special_properties'))->toBe('["VL"]');
});

test('grading index and update keep all special mappings and domain settings despite historical lists and category switch', function () {
    $part = TeachingEntryGradingPart::factory()->create([
        'school_id' => $this->school->id, 'schoolyear_id' => $this->schoolyear->id,
        'user_id' => $this->teacher->id, 'teaching_entry_area_id' => $this->area->id,
    ]);
    $mappings = [
        ['property' => 'NA', 'evaluation' => 2],
        ['property' => 'VL', 'evaluation' => 'ignored'],
        ['property' => 'F', 'evaluation' => -1],
        ['property' => '+', 'evaluation' => 1],
    ];
    $specialMappings = array_slice($mappings, 0, 3);
    $disabled = teachingEntryFor($this->teacher, $this->schoolyear, $this->area, [
        'short_name' => 'M1',
        'enabled_special_properties' => [],
        'property_evaluations' => $mappings,
        'teaching_entry_grading_part_id' => $part->id,
    ]);
    $partial = teachingEntryFor($this->teacher, $this->schoolyear, $this->area, [
        'short_name' => 'M2',
        'properties_mode' => 'free',
        'enabled_special_properties' => ['F'],
        'property_evaluations' => $specialMappings,
    ]);
    $standard = teachingEntryFor($this->teacher, $this->schoolyear, $this->area, [
        'short_name' => 'SG',
        'fixed_properties' => ['1', '2', '3', '4', '5'],
        'enabled_special_properties' => ['F'],
        'standard_grade_occurrences' => ['mode' => 'fixed', 'count' => 2],
    ]);
    $behaviour = teachingEntryFor($this->teacher, $this->schoolyear, $this->area, [
        'short_name' => 'BV',
        'category' => 'Verhalten',
        'has_properties' => false,
        'properties_mode' => 'free',
        'fixed_properties' => [],
        'enabled_special_properties' => ['VL'],
    ]);

    $this->actingAs($this->teacher, 'sanctum');
    $index = $this->getJson('/api/admin/teaching/entry_definitions')->assertOk();
    $byId = collect($index->json('data'))->keyBy('id');
    expect($byId[$disabled->id]['enabled_special_properties'])->toBe(['NA', 'VL', 'F'])
        ->and($byId[$disabled->id]['property_evaluations'])->toBe($mappings)
        ->and($byId[$partial->id]['enabled_special_properties'])->toBe(['NA', 'VL', 'F'])
        ->and($byId[$partial->id]['property_evaluations'])->toBe($specialMappings)
        ->and($byId[$standard->id]['enabled_special_properties'])->toBe(['NA', 'VL', 'F'])
        ->and($byId[$behaviour->id]['enabled_special_properties'])->toBe(['VL']);

    $this->putJson("/api/admin/teaching/entry_definitions/{$disabled->id}", validEntryPayload($this->area, [
        'short_name' => 'M1',
        'enabled_special_properties' => ['F'],
        'property_evaluations' => $mappings,
    ]))->assertOk()
        ->assertJsonPath('data.enabled_special_properties', ['NA', 'VL', 'F'])
        ->assertJsonPath('data.property_evaluations', $mappings)
        ->assertJsonPath('data.teaching_entry_grading_part_id', $part->id);

    $this->putJson("/api/admin/teaching/entry_definitions/{$partial->id}", validEntryPayload($this->area, [
        'short_name' => 'M2',
        'properties_mode' => 'free',
        'enabled_special_properties' => [],
    ]))->assertOk()
        ->assertJsonPath('data.enabled_special_properties', ['NA', 'VL', 'F'])
        ->assertJsonPath('data.property_evaluations', $specialMappings);

    $this->putJson("/api/admin/teaching/entry_definitions/{$standard->id}", validEntryPayload($this->area, [
        'short_name' => 'SG',
        'fixed_properties' => ['1', '2', '3', '4', '5'],
        'enabled_special_properties' => ['VL'],
        'standard_grade_occurrences' => ['mode' => 'fixed', 'count' => 3],
    ]))->assertOk()
        ->assertJsonPath('data.enabled_special_properties', ['NA', 'VL', 'F'])
        ->assertJsonPath('data.standard_grade_occurrences.count', 3);

    $this->putJson("/api/admin/teaching/entry_definitions/{$behaviour->id}", validEntryPayload($this->area, [
        'short_name' => 'BV',
        'category' => 'Benotung',
        'properties_mode' => 'free',
        'fixed_properties' => [],
        'enabled_special_properties' => ['F'],
        'property_evaluations' => $specialMappings,
    ]))->assertOk()
        ->assertJsonPath('data.enabled_special_properties', ['NA', 'VL', 'F'])
        ->assertJsonPath('data.property_evaluations', $specialMappings);

    expect($disabled->fresh()->getRawOriginal('enabled_special_properties'))->toBe('[]')
        ->and($partial->fresh()->getRawOriginal('enabled_special_properties'))->toBe('["F"]')
        ->and($standard->fresh()->getRawOriginal('enabled_special_properties'))->toBe('["F"]')
        ->and($disabled->fresh()->teaching_entry_grading_part_id)->toBe($part->id)
        ->and($standard->fresh()->standard_grade_occurrences)->toEqual(['mode' => 'fixed', 'count' => 3]);
});

test('inline grading mappings accept all special codes against the full list and reject other invalid codes', function () {
    $this->actingAs($this->teacher, 'sanctum');
    $specialMappings = [
        ['property' => 'NA', 'evaluation' => 2],
        ['property' => 'VL', 'evaluation' => -1],
        ['property' => 'F', 'evaluation' => 'ignored'],
    ];
    $payload = validEntryPayload($this->area, [
        'fixed_properties' => ['+', '-'],
        'enabled_special_properties' => ['NA'],
        'property_evaluations' => $specialMappings,
    ]);

    $id = $this->postJson('/api/admin/teaching/entry_definitions', $payload)
        ->assertCreated()
        ->assertJsonPath('data.enabled_special_properties', ['NA', 'VL', 'F'])
        ->assertJsonPath('data.property_evaluations', $specialMappings)
        ->json('data.id');

    $updatedMappings = [
        ['property' => 'NA', 'evaluation' => 3],
        ['property' => 'VL', 'evaluation' => 'ignored'],
        ['property' => 'F', 'evaluation' => 0],
    ];
    $this->putJson("/api/admin/teaching/entry_definitions/{$id}", [
        ...$payload, 'enabled_special_properties' => [], 'property_evaluations' => $updatedMappings,
    ])->assertOk()
        ->assertJsonPath('data.enabled_special_properties', ['NA', 'VL', 'F'])
        ->assertJsonPath('data.property_evaluations', $updatedMappings);

    $this->putJson("/api/admin/teaching/entry_definitions/{$id}", [
        ...$payload, 'property_evaluations' => [['property' => 'NB', 'evaluation' => 1]],
    ])->assertUnprocessable()->assertJsonValidationErrors('property_evaluations.0.property');
    $this->postJson('/api/admin/teaching/entry_definitions', [
        ...$payload, 'short_name' => 'D', 'property_evaluations' => [['property' => 'NA', 'evaluation' => 'positive']],
    ])->assertUnprocessable()->assertJsonValidationErrors('property_evaluations.0.evaluation');

    $plusEntry = teachingEntryFor($this->teacher, $this->schoolyear, $this->area, [
        'short_name' => 'P', 'properties_mode' => 'plus', 'fixed_properties' => [], 'enabled_special_properties' => ['F'],
    ]);
    $this->putJson("/api/admin/teaching/entry_definitions/{$plusEntry->id}/calculation-settings", [
        'property_evaluations' => $specialMappings,
    ])->assertOk()->assertJsonPath('data.property_evaluations', $specialMappings);
    $this->putJson("/api/admin/teaching/entry_definitions/{$plusEntry->id}/calculation-settings", [
        'property_evaluations' => [['property' => 'NA+', 'evaluation' => 1]],
    ])->assertUnprocessable()->assertJsonValidationErrors('property_evaluations.0.property');
});

test('free grading saves two independent threshold sets and maps boundary totals', function (string $mode) {
    $entry = teachingEntryFor($this->teacher, $this->schoolyear, $this->area, ['properties_mode' => $mode, 'fixed_properties' => ['erledigt', 'nicht erledigt']]);
    $this->actingAs($this->teacher, 'sanctum');
    $url = "/api/admin/teaching/entry_definitions/{$entry->id}/calculation-settings";
    expect($entry->free_grading_mode)->toBe('deficit_points')->and($entry->gradeForFreePointDeficit(0))->toBeNull();
    $this->putJson($url, ['free_grading_mode' => 'deficit_points'])->assertUnprocessable()->assertJsonValidationErrors('free_deficit_grade_thresholds');
    $missing = [1 => 0.5, 2 => 1.5, 3 => 3.5, 4 => 5.5];
    $points = [1 => 10.5, 2 => 5, 3 => 0, 4 => -2.5];
    $this->putJson($url, ['free_grading_mode' => 'deficit_points', 'free_deficit_grade_thresholds' => $missing])
        ->assertOk()->assertJsonPath('data.free_deficit_grade_thresholds', $missing);
    $entry->refresh();
    foreach ([0 => 1, 1 => 2, 2 => 3, 3 => 3, 4 => 4, 5 => 4, 6 => 5] as $count => $grade) {
        expect($entry->gradeForFreePointDeficit($count))->toBe($grade);
    }
    expect($entry->gradeForFreePointDeficit(0.5))->toBe(1)
        ->and($entry->gradeForFreePointDeficit(0.6))->toBe(2)
        ->and($entry->gradeForFreePointDeficit(5.5))->toBe(4)
        ->and($entry->gradeForFreePointDeficit(5.6))->toBe(5);
    $this->putJson($url, ['free_grading_mode' => 'points', 'free_points_grade_thresholds' => $points])
        ->assertOk()->assertJsonPath('data.free_points_grade_thresholds', $points)->assertJsonPath('data.free_deficit_grade_thresholds', $missing);
    $entry->refresh();
    foreach ([[11, 1], [10.5, 1], [5, 2], [0, 3], [-2.5, 4], [-3, 5]] as [$total, $grade]) {
        expect($entry->gradeFromPointTotal($total))->toBe($grade);
    }
    $this->putJson($url, ['free_grading_mode' => 'deficit_points'])->assertOk()->assertJsonPath('data.free_points_grade_thresholds', $points);
    $this->putJson("/api/admin/teaching/entry_definitions/{$entry->id}", validEntryPayload($this->area, ['properties_mode' => 'plus', 'fixed_properties' => []]))
        ->assertOk()->assertJsonPath('data.free_grading_mode', null)->assertJsonPath('data.free_deficit_grade_thresholds', null)->assertJsonPath('data.free_points_grade_thresholds', null);
})->with(['free', 'fixed']);

test('free grading rejects invalid thresholds and ineligible modes', function (string $propertyMode, string $gradingMode, array $thresholds) {
    $entry = teachingEntryFor($this->teacher, $this->schoolyear, $this->area, ['properties_mode' => $propertyMode, 'fixed_properties' => ['1', '2', '3', '4', '5']]);
    $field = $gradingMode === 'points' ? 'free_points_grade_thresholds' : 'free_deficit_grade_thresholds';
    $this->actingAs($this->teacher, 'sanctum')->putJson("/api/admin/teaching/entry_definitions/{$entry->id}/calculation-settings", ['free_grading_mode' => $gradingMode, $field => $thresholds])
        ->assertUnprocessable();
    expect($entry->fresh()->{$field})->toBeNull();
})->with([
    ['free', 'deficit_points', [1 => 0, 2 => 0, 3 => 2, 4 => 3]],
    ['free', 'deficit_points', [1 => -1, 2 => 1, 3 => 2, 4 => 3]],
    ['free', 'deficit_points', [1 => 0, 2 => '1e999', 3 => 2, 4 => 3]],
    ['free', 'points', [1 => 0, 2 => 1, 3 => 2, 4 => 3]],
    ['free', 'points', [1 => '1e999', 2 => 1, 3 => 0, 4 => -1]],
    ['plus', 'deficit_points', [1 => 0, 2 => 1, 3 => 2, 4 => 3]],
    ['fixed', 'deficit_points', [1 => 0, 2 => 1, 3 => 2, 4 => 3]],
]);

test('other plus grading requires thresholds saves boundaries and preserves them in standard mode', function () {
    $entry = teachingEntryFor($this->teacher, $this->schoolyear, $this->area, ['properties_mode' => 'plus', 'fixed_properties' => []]);
    $this->actingAs($this->teacher, 'sanctum');
    $url = "/api/admin/teaching/entry_definitions/{$entry->id}/calculation-settings";
    expect($entry->maximum_plus_grade_thresholds)->toBeNull()->and($entry->gradeForPlusCount(10))->toBeNull();
    $this->putJson($url, ['allows_maximum_plus' => false])->assertUnprocessable()->assertJsonValidationErrors('maximum_plus_grade_thresholds');
    $thresholds = [1 => 8, 2 => 6, 3 => 4, 4 => 2];
    $this->putJson($url, ['allows_maximum_plus' => false, 'maximum_plus_grading_mode' => 'other', 'maximum_plus_grade_thresholds' => $thresholds])
        ->assertOk()->assertJsonPath('data.maximum_plus_grade_thresholds', $thresholds);
    $entry->refresh();
    foreach ([10 => 1, 8 => 1, 7 => 2, 6 => 2, 5 => 3, 4 => 3, 3 => 4, 2 => 4, 1 => 5, 0 => 5] as $count => $grade) {
        expect($entry->gradeForPlusCount($count))->toBe($grade);
    }
    expect($entry->resolvePropertyEvaluation('+++'))->toBe(3);
    $this->putJson($url, ['allows_maximum_plus' => true, 'maximum_plus_grading_mode' => 'standard_percentage'])
        ->assertOk()->assertJsonPath('data.maximum_plus_grade_thresholds', $thresholds);
    expect($entry->fresh()->gradeForPlusCount(8))->toBeNull();
});

test('other plus grading rejects incomplete negative fractional and unordered thresholds', function (mixed $thresholds) {
    $entry = teachingEntryFor($this->teacher, $this->schoolyear, $this->area, ['properties_mode' => 'plus']);
    $this->actingAs($this->teacher, 'sanctum')->putJson("/api/admin/teaching/entry_definitions/{$entry->id}/calculation-settings", [
        'allows_maximum_plus' => false, 'maximum_plus_grade_thresholds' => $thresholds,
    ])->assertUnprocessable();
    expect($entry->fresh()->maximum_plus_grade_thresholds)->toBeNull();
})->with([
    [null], [[1 => 8, 2 => 6, 3 => 4]], [[1 => 8, 2 => 6, 3 => 4, 4 => -1]],
    [[1 => 8, 2 => 6, 3 => 4.5, 4 => 2]], [[1 => 8, 2 => 8, 3 => 4, 4 => 2]],
    [[1 => 2, 2 => 4, 3 => 6, 4 => 8]], [[1 => 8, 2 => 6, 3 => 4, 4 => 2, 5 => 0]],
]);

test('maximum plus grading choice defaults persists and clears when changing property type', function () {
    $entry = teachingEntryFor($this->teacher, $this->schoolyear, $this->area, ['properties_mode' => 'plus', 'fixed_properties' => [], 'maximum_plus_grade_thresholds' => [1 => 8, 2 => 6, 3 => 4, 4 => 2]]);
    $this->actingAs($this->teacher, 'sanctum');
    $url = "/api/admin/teaching/entry_definitions/{$entry->id}/calculation-settings";
    expect($entry->maximum_plus_grading_mode)->toBe('other');
    $this->putJson($url, ['allows_maximum_plus' => true])->assertOk()->assertJsonPath('data.maximum_plus_grading_mode', 'standard_percentage');
    $this->putJson($url, ['maximum_plus_grading_mode' => 'other'])->assertOk()->assertJsonPath('data.maximum_plus_grading_mode', 'other');
    $this->putJson($url, ['allows_maximum_plus' => true])->assertOk()->assertJsonPath('data.maximum_plus_grading_mode', 'other');
    $this->putJson($url, ['allows_maximum_plus' => false, 'maximum_plus_grading_mode' => null])->assertOk()->assertJsonPath('data.maximum_plus_grading_mode', 'other');
    expect($entry->fresh()->getRawOriginal('maximum_plus_grading_mode'))->toBe('other');
    $this->putJson($url, ['allows_maximum_plus' => true, 'maximum_plus_grading_mode' => 'other'])->assertOk();
    $this->putJson("/api/admin/teaching/entry_definitions/{$entry->id}", validEntryPayload($this->area, ['properties_mode' => 'plus_minus', 'fixed_properties' => []]))
        ->assertOk()->assertJsonPath('data.maximum_plus_grading_mode', null);
    expect($entry->fresh()->getRawOriginal('maximum_plus_grading_mode'))->toBeNull();
});

test('maximum plus grading choice rejects invalid or inapplicable selections', function (string $mode, bool $enabled, string $choice) {
    $entry = teachingEntryFor($this->teacher, $this->schoolyear, $this->area, ['properties_mode' => $mode, 'allows_maximum_plus' => $enabled]);
    $this->actingAs($this->teacher, 'sanctum')->putJson("/api/admin/teaching/entry_definitions/{$entry->id}/calculation-settings", ['maximum_plus_grading_mode' => $choice])
        ->assertUnprocessable()->assertJsonValidationErrors('maximum_plus_grading_mode');
})->with([['plus', true, 'invalid'], ['plus', false, 'standard_percentage'], ['plus_minus', true, 'standard_percentage'], ['free', false, 'other']]);

test('existing maximum plus permission exposes standard percentage default without a stored choice', function () {
    $entry = teachingEntryFor($this->teacher, $this->schoolyear, $this->area, ['properties_mode' => 'plus', 'allows_maximum_plus' => true]);
    expect($entry->maximum_plus_grading_mode)->toBe('standard_percentage')
        ->and($entry->getRawOriginal('maximum_plus_grading_mode'))->toBeNull();
    $this->actingAs($this->teacher, 'sanctum')->getJson('/api/admin/teaching/entry_definitions')
        ->assertOk()->assertJsonPath('data.0.maximum_plus_grading_mode', 'standard_percentage');
});

test('special properties use explicit evaluations without numeric defaults in every mode', function (string $mode, array $properties) {
    $entry = teachingEntryFor($this->teacher, $this->schoolyear, $this->area, [
        'properties_mode' => $mode, 'fixed_properties' => $properties, 'enabled_special_properties' => [],
    ]);
    expect($entry->enabled_special_properties)->toBe(['NA', 'VL', 'F'])
        ->and($entry->resolvePropertyEvaluation('NA'))->toBeNull()
        ->and($entry->resolvePropertyEvaluation('VL'))->toBeNull()
        ->and($entry->resolvePropertyEvaluation('F'))->toBeNull();

    $this->actingAs($this->teacher, 'sanctum')->putJson("/api/admin/teaching/entry_definitions/{$entry->id}/calculation-settings", [
        'property_evaluations' => [
            ['property' => 'NA', 'evaluation' => 'ignored'],
            ['property' => 'VL', 'evaluation' => 0],
            ['property' => 'F', 'evaluation' => 1],
        ],
    ])->assertOk();
    expect($entry->fresh()->resolvePropertyEvaluation('NA'))->toBe('ignored');

    $entry->update(['enabled_special_properties' => ['VL']]);
    $fresh = $entry->fresh();
    expect($fresh->getRawOriginal('enabled_special_properties'))->toBe('["VL"]')
        ->and($fresh->enabled_special_properties)->toBe(['NA', 'VL', 'F'])
        ->and($fresh->resolvePropertyEvaluation('NA'))->toBe('ignored')
        ->and($fresh->resolvePropertyEvaluation('VL'))->toBe(0)
        ->and($fresh->resolvePropertyEvaluation('F'))->toBe(1);

    $this->putJson("/api/admin/teaching/entry_definitions/{$entry->id}/calculation-settings", [
        'property_evaluations' => [
            ['property' => 'NA', 'evaluation' => 5],
            ['property' => 'VL', 'evaluation' => 'ignored'],
            ['property' => 'F', 'evaluation' => -2],
        ],
    ])->assertOk();
    expect($entry->fresh()->resolvePropertyEvaluation('NA'))->toBe(5)
        ->and($entry->fresh()->resolvePropertyEvaluation('VL'))->toBe('ignored')
        ->and($entry->fresh()->resolvePropertyEvaluation('F'))->toBe(-2)
        ->and($entry->fresh()->getRawOriginal('enabled_special_properties'))->toBe('["VL"]');
})->with([['free', []], ['plus', []], ['plus_minus', []], ['fixed', ['1', '2', '3', '4', '5']]]);

test('plus entries persist maximum-plus permission independently and reset it when changing type', function () {
    $entry = teachingEntryFor($this->teacher, $this->schoolyear, $this->area, ['properties_mode' => 'plus', 'fixed_properties' => [], 'maximum_plus_grade_thresholds' => [1 => 8, 2 => 6, 3 => 4, 4 => 2]]);
    $otherEntry = teachingEntryFor($this->teacher, $this->schoolyear, $this->otherArea, ['properties_mode' => 'plus']);
    $this->actingAs($this->teacher, 'sanctum');
    expect($entry->allows_maximum_plus)->toBeFalse();
    $url = "/api/admin/teaching/entry_definitions/{$entry->id}/calculation-settings";
    $this->putJson($url, ['allows_maximum_plus' => true])->assertOk()->assertJsonPath('data.allows_maximum_plus', true);
    expect($entry->fresh()->allows_maximum_plus)->toBeTrue()
        ->and($otherEntry->fresh()->allows_maximum_plus)->toBeFalse();
    $this->putJson("/api/admin/teaching/entry_definitions/{$entry->id}", validEntryPayload($this->area, ['properties_mode' => 'plus', 'fixed_properties' => []]))
        ->assertOk()->assertJsonPath('data.allows_maximum_plus', true);
    $this->putJson($url, ['allows_maximum_plus' => false])->assertOk()->assertJsonPath('data.allows_maximum_plus', false);
    $this->putJson($url, ['allows_maximum_plus' => true])->assertOk();
    $this->putJson("/api/admin/teaching/entry_definitions/{$entry->id}", validEntryPayload($this->area, ['properties_mode' => 'plus_minus', 'fixed_properties' => []]))
        ->assertOk()->assertJsonPath('data.allows_maximum_plus', false);
    $this->putJson($url, ['allows_maximum_plus' => true])->assertUnprocessable()->assertJsonValidationErrors('allows_maximum_plus');
});

test('maximum-plus permission rejects invalid values and non-plus entries', function (string $mode, mixed $value) {
    $entry = teachingEntryFor($this->teacher, $this->schoolyear, $this->area, ['properties_mode' => $mode]);
    $this->actingAs($this->teacher, 'sanctum')
        ->putJson("/api/admin/teaching/entry_definitions/{$entry->id}/calculation-settings", ['allows_maximum_plus' => $value])
        ->assertUnprocessable()->assertJsonValidationErrors('allows_maximum_plus');
    expect($entry->fresh()->allows_maximum_plus)->toBeFalse();
})->with([['free', true], ['fixed', true], ['plus_minus', true], ['plus', null], ['plus', 'yes']]);

test('custom entry properties and evaluations save together and optional mappings are preserved', function (string $mode) {
    $this->actingAs($this->teacher, 'sanctum');
    $mapping = [['property' => 'erledigt', 'evaluation' => 1], ['property' => 'gefehlt', 'evaluation' => 'ignored']];
    $payload = validEntryPayload($this->area, [
        'properties_mode' => $mode, 'fixed_properties' => ['erledigt', 'nicht erledigt', 'gefehlt'],
        'property_evaluations' => $mapping,
    ]);
    $id = $this->postJson('/api/admin/teaching/entry_definitions', $payload)
        ->assertCreated()->assertJsonPath('data.property_evaluations', $mapping)->json('data.id');
    $mapping[0]['evaluation'] = -2.5;
    $this->putJson("/api/admin/teaching/entry_definitions/{$id}", [...$payload, 'property_evaluations' => $mapping])
        ->assertOk()->assertJsonPath('data.property_evaluations', $mapping);
    unset($payload['property_evaluations']);
    $this->putJson("/api/admin/teaching/entry_definitions/{$id}", $payload)
        ->assertOk()->assertJsonPath('data.property_evaluations', $mapping);
    $this->putJson("/api/admin/teaching/entry_definitions/{$id}", [...$payload, 'property_evaluations' => []])
        ->assertOk()->assertJsonPath('data.property_evaluations', []);
})->with(['free', 'fixed']);

test('entry saves reject invalid evaluations without partially updating properties', function (mixed $value) {
    $this->actingAs($this->teacher, 'sanctum');
    $entry = teachingEntryFor($this->teacher, $this->schoolyear, $this->area, ['properties_mode' => 'free']);
    $payload = validEntryPayload($this->area, [
        'properties_mode' => 'free', 'name' => 'Changed', 'property_evaluations' => [['property' => 'erledigt', 'evaluation' => $value]],
    ]);
    $this->postJson('/api/admin/teaching/entry_definitions', $payload)
        ->assertUnprocessable()->assertJsonValidationErrors('property_evaluations.0.evaluation');
    $this->putJson("/api/admin/teaching/entry_definitions/{$entry->id}", $payload)
        ->assertUnprocessable()->assertJsonValidationErrors('property_evaluations.0.evaluation');
    expect($entry->fresh()->name)->toBe('Mitarbeit');
})->with([true, null, 'positive', '1e999', [[1]]]);

test('automatic property modes reject inline custom mapping overrides', function (string $mode, array $properties) {
    $this->actingAs($this->teacher, 'sanctum');
    $this->postJson('/api/admin/teaching/entry_definitions', validEntryPayload($this->area, [
        'properties_mode' => $mode, 'fixed_properties' => $properties,
        'property_evaluations' => [['property' => '+', 'evaluation' => 99]],
    ]))->assertUnprocessable()->assertJsonValidationErrors('property_evaluations');
})->with([['plus', []], ['plus_minus', []], ['fixed', ['1', '2', '3', '4', '5']]]);

test('grading entries always enable properties before validating the property list', function () {
    $this->actingAs($this->teacher, 'sanctum');
    $payload = validEntryPayload($this->area, ['has_properties' => false]);
    $id = $this->postJson('/api/admin/teaching/entry_definitions', $payload)
        ->assertCreated()->assertJsonPath('data.has_properties', true)->json('data.id');
    TeachingEntryDefinition::findOrFail($id)->update(['has_properties' => false]);
    $this->putJson("/api/admin/teaching/entry_definitions/{$id}", $payload)
        ->assertOk()->assertJsonPath('data.has_properties', true);
    $this->postJson('/api/admin/teaching/entry_definitions', [...$payload, 'short_name' => 'B', 'fixed_properties' => []])
        ->assertUnprocessable()->assertJsonValidationErrors('fixed_properties');
    $this->putJson("/api/admin/teaching/entry_definitions/{$id}", [...$payload, 'fixed_properties' => []])
        ->assertUnprocessable()->assertJsonValidationErrors('fixed_properties');
    $this->putJson("/api/admin/teaching/entry_definitions/{$id}", [...$payload, 'category' => 'Verhalten'])
        ->assertOk()->assertJsonPath('data.has_properties', false)->assertJsonPath('data.fixed_properties', []);
});

test('free property mappings save and survive general edits without changing property mode', function () {
    $entry = teachingEntryFor($this->teacher, $this->schoolyear, $this->area, ['properties_mode' => 'free', 'fixed_properties' => []]);
    $evaluations = [
        ['property' => 'Gut erklärt', 'evaluation' => 1.5],
        ['property' => 'Nicht anwesend', 'evaluation' => 'ignored'],
    ];
    $this->actingAs($this->teacher, 'sanctum');

    $this->putJson("/api/admin/teaching/entry_definitions/{$entry->id}/calculation-settings", ['property_evaluations' => $evaluations])
        ->assertOk()
        ->assertJsonPath('data.property_evaluations', $evaluations)
        ->assertJsonPath('data.properties_mode', 'free')
        ->assertJsonPath('data.fixed_properties', []);
    $this->getJson('/api/admin/teaching/entry_definitions')->assertOk()->assertJsonPath('data.0.property_evaluations', $evaluations);
    $this->putJson("/api/admin/teaching/entry_definitions/{$entry->id}", validEntryPayload($this->area, [
        'name' => 'Renamed free entry', 'properties_mode' => 'free', 'fixed_properties' => [],
    ]))->assertOk()->assertJsonPath('data.property_evaluations', $evaluations);

    $this->putJson("/api/admin/teaching/entry_definitions/{$entry->id}", validEntryPayload($this->area, [
        'properties_mode' => 'fixed', 'fixed_properties' => ['Gut erklärt'],
    ]))->assertOk()->assertJsonPath('data.property_evaluations', [$evaluations[0]]);
});

test('free property mappings reject empty oversized duplicate or too many values', function (array $evaluations, string $error) {
    $entry = teachingEntryFor($this->teacher, $this->schoolyear, $this->area, ['properties_mode' => 'free', 'fixed_properties' => []]);
    $this->actingAs($this->teacher, 'sanctum')
        ->putJson("/api/admin/teaching/entry_definitions/{$entry->id}/calculation-settings", ['property_evaluations' => $evaluations])
        ->assertUnprocessable()->assertJsonValidationErrors($error);
})->with([
    'empty value' => [[['property' => '', 'evaluation' => 1]], 'property_evaluations.0.property'],
    'long value' => [[['property' => str_repeat('x', 51), 'evaluation' => 1]], 'property_evaluations.0.property'],
    'duplicate value' => [[['property' => 'A', 'evaluation' => 1], ['property' => 'A', 'evaluation' => -1]], 'property_evaluations.0.property'],
    'too many values' => [array_map(fn (int $index): array => ['property' => (string) $index, 'evaluation' => 1], range(1, 21)), 'property_evaluations'],
]);

test('free entry calculation cannot be overridden and preserves manual mappings', function () {
    $manual = [['property' => 'Custom', 'evaluation' => 2.5]];
    $entry = teachingEntryFor($this->teacher, $this->schoolyear, $this->area, [
        'properties_mode' => 'free', 'fixed_properties' => [], 'property_evaluations' => $manual,
    ]);
    $otherEntry = teachingEntryFor($this->teacher, $this->schoolyear, $this->otherArea);
    $this->actingAs($this->teacher, 'sanctum');

    $this->putJson("/api/admin/teaching/entry_definitions/{$entry->id}/calculation-settings", ['calculation_mode' => 'plus_minus'])
        ->assertUnprocessable()->assertJsonValidationErrors('calculation_mode');
    expect($otherEntry->refresh()->calculation_mode)->toBe('individual');

    $this->putJson("/api/admin/teaching/entry_definitions/{$entry->id}/calculation-settings", ['property_evaluations' => $manual])
        ->assertOk()->assertJsonPath('data.calculation_mode', 'individual');

    $this->putJson("/api/admin/teaching/entry_definitions/{$entry->id}", validEntryPayload($this->area, [
        'name' => 'Renamed', 'properties_mode' => 'free', 'fixed_properties' => [],
    ]))->assertOk()->assertJsonPath('data.calculation_mode', 'individual');

    $this->putJson("/api/admin/teaching/entry_definitions/{$entry->id}/calculation-settings", ['calculation_mode' => 'individual'])
        ->assertOk()->assertJsonPath('data.calculation_mode', 'individual')->assertJsonPath('data.property_evaluations', $manual);
    expect($entry->refresh()->resolvePropertyEvaluation('Custom'))->toBe(2.5);

    $this->putJson("/api/admin/teaching/entry_definitions/{$entry->id}/calculation-settings", ['calculation_mode' => 'plus_minus'])->assertUnprocessable();
    $this->putJson("/api/admin/teaching/entry_definitions/{$entry->id}", validEntryPayload($this->area))
        ->assertOk()->assertJsonPath('data.calculation_mode', 'individual');

    $this->putJson("/api/admin/teaching/entry_definitions/{$entry->id}", validEntryPayload($this->area, ['has_properties' => false]))
        ->assertOk()->assertJsonPath('data.calculation_mode', 'individual');
});

test('calculation mode validates supported modes', function () {
    $entry = teachingEntryFor($this->teacher, $this->schoolyear, $this->area);
    $this->actingAs($this->teacher, 'sanctum');

    foreach (['automatic', null] as $mode) {
        $this->putJson("/api/admin/teaching/entry_definitions/{$entry->id}/calculation-settings", ['calculation_mode' => $mode])
            ->assertUnprocessable()->assertJsonValidationErrors('calculation_mode');
    }

    expect($entry->refresh()->calculation_mode)->toBe('individual');
});

test('standard plus minus evaluation resolves signs dynamically', function (string $property, ?int $expected) {
    $entry = new TeachingEntryDefinition([
        'category' => 'Benotung', 'has_properties' => true, 'properties_mode' => 'plus_minus', 'calculation_mode' => 'individual',
    ]);

    expect($entry->resolvePropertyEvaluation($property))->toBe($expected);
})->with([
    'one plus' => ['+', 1],
    'two pluses' => ['++', 2],
    'three pluses' => ['+++', 3],
    'no fixed limit' => [str_repeat('+', 40), 40],
    'one minus' => ['-', -1],
    'three minuses' => ['---', -3],
    'unicode minus' => ['−−', -2],
    'mixed signs' => ['++−', null],
    'zero' => ['0', null],
    'trimmed signs' => [' ++ ', 2],
    'unknown text' => ['Gut', null],
    'empty' => ['', null],
    'numeric text is not signs' => ['2', null],
    'spaced signs' => ['+ +', null],
]);

test('individual evaluation retains legacy explicit mapping without applying standard signs', function () {
    $entry = new TeachingEntryDefinition([
        'category' => 'Benotung', 'has_properties' => true, 'properties_mode' => 'free',
        'property_evaluations' => [
            ['property' => 'Good', 'evaluation' => 'positive'],
            ['property' => 'Bad', 'evaluation' => 'negative'],
            ['property' => 'Zero', 'evaluation' => 'neutral'],
            ['property' => 'Absent', 'evaluation' => 'ignored'],
        ],
    ]);

    expect($entry->calculation_mode)->toBe('individual')
        ->and($entry->resolvePropertyEvaluation('Good'))->toBe(1)
        ->and($entry->resolvePropertyEvaluation('Bad'))->toBe(-1)
        ->and($entry->resolvePropertyEvaluation('Zero'))->toBe(0)
        ->and($entry->resolvePropertyEvaluation('Absent'))->toBe('ignored')
        ->and($entry->resolvePropertyEvaluation('++'))->toBeNull();
});

test('sign properties derive standard evaluation and ignore stored manual overrides', function () {
    $entry = teachingEntryFor($this->teacher, $this->schoolyear, $this->area, ['properties_mode' => 'plus_minus', 'fixed_properties' => []]);
    $this->actingAs($this->teacher, 'sanctum');

    foreach (['ignored', -2.5] as $evaluation) {
        $this->putJson("/api/admin/teaching/entry_definitions/{$entry->id}/calculation-settings", [
            'calculation_mode' => 'plus_minus',
            'property_evaluations' => [
                ['property' => '--', 'evaluation' => $evaluation],
                ['property' => '++', 'evaluation' => 99],
            ],
        ])->assertOk()->assertJsonPath('data.calculation_mode', 'plus_minus');

        expect($entry->refresh()->resolvePropertyEvaluation('--'))->toBe(-2)
            ->and($entry->resolvePropertyEvaluation('++'))->toBe(2)
            ->and($entry->resolvePropertyEvaluation('0'))->toBeNull()
            ->and($entry->resolvePropertyEvaluation('Unknown'))->toBeNull();
    }
});

test('custom fixed signs keep individual calculation and explicit mappings', function () {
    $entry = teachingEntryFor($this->teacher, $this->schoolyear, $this->area, [
        'properties_mode' => 'fixed', 'fixed_properties' => ['++++', '+++', '++', '+', '0', 'F'],
    ]);
    $this->actingAs($this->teacher, 'sanctum');

    $this->putJson("/api/admin/teaching/entry_definitions/{$entry->id}/calculation-settings", ['property_evaluations' => []])
        ->assertOk()
        ->assertJsonPath('data.calculation_mode', 'individual')
        ->assertJsonPath('data.property_evaluations', [])
        ->assertJsonPath('data.fixed_properties', ['++++', '+++', '++', '+', '0', 'F']);

    expect($entry->refresh()->resolvePropertyEvaluation('++++'))->toBeNull()
        ->and($entry->resolvePropertyEvaluation('F'))->toBeNull();

    $mapping = [['property' => 'F', 'evaluation' => 'ignored']];
    $this->putJson("/api/admin/teaching/entry_definitions/{$entry->id}/calculation-settings", ['property_evaluations' => $mapping])
        ->assertOk()->assertJsonPath('data.property_evaluations', $mapping);
    $this->putJson("/api/admin/teaching/entry_definitions/{$entry->id}", validEntryPayload($this->area, [
        'name' => 'Praktische Übung', 'fixed_properties' => ['++++', '+++', '++', '+', '0', 'F'],
    ]))->assertOk()->assertJsonPath('data.calculation_mode', 'individual')->assertJsonPath('data.property_evaluations', $mapping);

    expect($entry->refresh()->resolvePropertyEvaluation('F'))->toBe('ignored');
});

test('custom grade entries preserve individual mappings despite a legacy standard mode', function (string $propertiesMode) {
    $fixedProperties = $propertiesMode === 'fixed' ? ['1', '2', '3', '4', '5', 'F'] : [];
    $entry = teachingEntryFor($this->teacher, $this->schoolyear, $this->area, [
        'properties_mode' => $propertiesMode, 'fixed_properties' => $fixedProperties, 'calculation_mode' => 'grades',
    ]);
    $otherEntry = teachingEntryFor($this->teacher, $this->schoolyear, $this->otherArea);
    $mapping = [
        ['property' => '1', 'evaluation' => 99],
        ['property' => 'F', 'evaluation' => 'ignored'],
    ];
    $this->actingAs($this->teacher, 'sanctum');

    $this->putJson("/api/admin/teaching/entry_definitions/{$entry->id}/calculation-settings", [
        'property_evaluations' => $mapping,
    ])->assertOk()->assertJsonPath('data.calculation_mode', 'individual');

    expect($entry->refresh()->resolvePropertyEvaluation('1'))->toBe(99)
        ->and($entry->resolvePropertyEvaluation('F'))->toBe('ignored')
        ->and($otherEntry->refresh()->calculation_mode)->toBe('individual');

    $this->putJson("/api/admin/teaching/entry_definitions/{$entry->id}", validEntryPayload($this->area, [
        'name' => 'Grades renamed', 'properties_mode' => $propertiesMode, 'fixed_properties' => $fixedProperties,
    ]))->assertOk()->assertJsonPath('data.calculation_mode', 'individual')->assertJsonPath('data.property_evaluations', $mapping);

    $this->putJson("/api/admin/teaching/entry_definitions/{$entry->id}/calculation-settings", ['calculation_mode' => 'individual'])
        ->assertOk()->assertJsonPath('data.property_evaluations', $mapping);
    expect($entry->refresh()->resolvePropertyEvaluation('1'))->toBe(99);

    $this->putJson("/api/admin/teaching/entry_definitions/{$entry->id}/calculation-settings", ['calculation_mode' => 'grades'])
        ->assertUnprocessable()->assertJsonValidationErrors('calculation_mode');
})->with(['fixed', 'free']);

test('calculation is derived for existing rows and updates when the property selection changes', function () {
    $entry = teachingEntryFor($this->teacher, $this->schoolyear, $this->area, [
        'properties_mode' => 'plus', 'fixed_properties' => [], 'calculation_mode' => 'grades',
    ]);
    $this->actingAs($this->teacher, 'sanctum');
    $this->getJson('/api/admin/teaching/entry_definitions')->assertOk()->assertJsonPath('data.0.calculation_mode', 'plus_minus');
    expect($entry->getRawOriginal('calculation_mode'))->toBe('grades')
        ->and($entry->resolvePropertyEvaluation('+++'))->toBe(3)
        ->and($entry->resolvePropertyEvaluation('--'))->toBeNull();
    $this->putJson("/api/admin/teaching/entry_definitions/{$entry->id}/calculation-settings", ['calculation_mode' => 'individual'])
        ->assertUnprocessable()->assertJsonValidationErrors('calculation_mode');

    $this->putJson("/api/admin/teaching/entry_definitions/{$entry->id}", validEntryPayload($this->area, [
        'properties_mode' => 'fixed', 'fixed_properties' => ['5', '3', '1', '2', '4'],
    ]))->assertOk()->assertJsonPath('data.calculation_mode', 'grades');
    expect($entry->refresh()->resolvePropertyEvaluation('2'))->toBe(2);

    $this->putJson("/api/admin/teaching/entry_definitions/{$entry->id}", validEntryPayload($this->area, [
        'properties_mode' => 'free', 'fixed_properties' => [],
    ]))->assertOk()->assertJsonPath('data.calculation_mode', 'individual');
    expect($entry->refresh()->resolvePropertyEvaluation('2'))->toBeNull();
});

test('standard grades resolve only exact grade strings automatically', function (string $property, ?int $expected) {
    $entry = new TeachingEntryDefinition([
        'category' => 'Benotung', 'has_properties' => true, 'properties_mode' => 'fixed', 'fixed_properties' => ['1', '2', '3', '4', '5'], 'calculation_mode' => 'individual',
    ]);

    expect($entry->resolvePropertyEvaluation($property))->toBe($expected);
})->with([
    ['1', 1], ['2', 2], ['3', 3], ['4', 4], ['5', 5],
    ['0', null], ['6', null], ['1.0', null], ['01', null], ['+', null], ['F', null],
]);

test('legacy plus minus and plus definitions expose null sign_scale and keep historical resolution', function () {
    $this->actingAs($this->teacher, 'sanctum');
    $payload = validEntryPayload($this->area, ['properties_mode' => 'plus_minus', 'fixed_properties' => []]);
    $id = $this->postJson('/api/admin/teaching/entry_definitions', $payload)
        ->assertCreated()
        ->assertJsonPath('data.sign_scale', null)
        ->assertJsonPath('data.fixed_properties', [])
        ->json('data.id');

    $entry = TeachingEntryDefinition::findOrFail($id);
    expect($entry->signScale())->toBeNull()
        ->and($entry->signValue('+'))->toBe(1)
        ->and($entry->signValue('-'))->toBe(-1)
        ->and($entry->signValue(' ++ '))->toBe(2)
        ->and($entry->signValue('---'))->toBe(-3)
        ->and($entry->signValue('−−'))->toBe(-2)
        ->and($entry->signValue('0'))->toBe(0)
        ->and($entry->signValue('~'))->toBe(0.5)
        ->and($entry->signValue('+-'))->toBeNull()
        ->and($entry->signValue('Gut'))->toBeNull()
        ->and($entry->signValue(null))->toBeNull()
        ->and($entry->signValue(''))->toBeNull()
        ->and($entry->resolvePropertyEvaluation('++'))->toBe(2)
        ->and($entry->resolvePropertyEvaluation('0'))->toBeNull()
        ->and($entry->resolvePropertyEvaluation('~'))->toBeNull();

    $plus = teachingEntryFor($this->teacher, $this->schoolyear, $this->area, ['short_name' => 'P', 'properties_mode' => 'plus', 'fixed_properties' => []]);
    expect($plus->signScale())->toBeNull()
        ->and($plus->resolvePropertyEvaluation('++'))->toBe(2)
        ->and($plus->resolvePropertyEvaluation('-'))->toBeNull()
        ->and($plus->resolvePropertyEvaluation('0'))->toBeNull();
    $this->getJson('/api/admin/teaching/entry_definitions')->assertOk();
});

test('store configures fixed plus_minus scale with sorted anchors and intermediate steps in property_evaluations', function () {
    $this->actingAs($this->teacher, 'sanctum');
    $scale = [
        ['property' => '  halb  ', 'evaluation' => 0.5],
        ['property' => 'viertel', 'evaluation' => '0.25'],
        ['property' => '0', 'evaluation' => 0],
        ['property' => '~', 'evaluation' => 0.5],
    ];
    $expectedScale = [
        ['property' => 'halb', 'evaluation' => 0.5],
        ['property' => 'viertel', 'evaluation' => 0.25],
        ['property' => '0', 'evaluation' => 0],
        ['property' => '~', 'evaluation' => 0.5],
    ];

    $response = $this->postJson('/api/admin/teaching/entry_definitions', validEntryPayload($this->area, [
        'properties_mode' => 'plus_minus',
        'fixed_properties' => [],
        'sign_scale' => $scale,
    ]))->assertCreated()
        ->assertJsonPath('data.properties_mode', 'plus_minus')
        ->assertJsonPath('data.calculation_mode', 'plus_minus')
        ->assertJsonPath('data.enabled_special_properties', ['NA', 'VL', 'F'])
        ->assertJsonPath('data.fixed_properties', ['+', '-', '0', 'halb', 'viertel', '~']);

    expect($response->json('data.sign_scale'))->toEqual($expectedScale);

    $entry = TeachingEntryDefinition::findOrFail($response->json('data.id'));
    expect($entry->signScale())->toEqual($expectedScale)
        ->and($entry->property_evaluations)->toEqual($expectedScale)
        ->and($entry->signValue('+'))->toBe(1)
        ->and($entry->signValue('-'))->toBe(-1)
        ->and($entry->signValue('−'))->toBe(-1)
        ->and($entry->signValue('halb'))->toBe(0.5)
        ->and($entry->signValue('viertel'))->toBe(0.25)
        ->and($entry->signValue('0'))->toBe(0)
        ->and($entry->signValue('~'))->toBe(0.5)
        ->and($entry->signValue('++'))->toBe(2)
        ->and($entry->signValue('--'))->toBe(-2)
        ->and($entry->signValue('−−'))->toBe(-2)
        ->and($entry->signValue('unbekannt'))->toBeNull();

    foreach (['+', '-', 'halb', 'viertel', '0', '~', '++', '--', '−−', 'unbekannt'] as $code) {
        expect($entry->resolvePropertyEvaluation($code))->toBe($entry->signValue($code));
    }
});

test('empty sign_scale configures anchors-only fixed selection distinct from legacy mode', function () {
    $this->actingAs($this->teacher, 'sanctum');
    $id = $this->postJson('/api/admin/teaching/entry_definitions', validEntryPayload($this->area, [
        'properties_mode' => 'plus_minus',
        'fixed_properties' => [],
        'sign_scale' => [],
    ]))->assertCreated()
        ->assertJsonPath('data.sign_scale', [])
        ->assertJsonPath('data.fixed_properties', ['+', '-'])
        ->json('data.id');

    $entry = TeachingEntryDefinition::findOrFail($id);
    expect($entry->signScale())->toBe([])
        ->and($entry->signValue('++'))->toBe(2)
        ->and($entry->resolvePropertyEvaluation('++'))->toBe(2)
        ->and($entry->resolvePropertyEvaluation('0'))->toBe(0)
        ->and($entry->resolvePropertyEvaluation('custom'))->toBeNull();
});

test('PUT without sign_scale preserves configured scale and PUT with sign_scale changes only list mappings', function () {
    $entry = teachingEntryFor($this->teacher, $this->schoolyear, $this->area, [
        'short_name' => 'A',
        'properties_mode' => 'plus_minus',
        'fixed_properties' => [],
    ]);
    $this->actingAs($this->teacher, 'sanctum');
    $url = "/api/admin/teaching/entry_definitions/{$entry->id}";

    $this->putJson("/api/admin/teaching/entry_definitions/{$entry->id}/calculation-settings", [
        'property_evaluations' => [
            ['property' => 'NA', 'evaluation' => 'ignored'],
            ['property' => 'VL', 'evaluation' => 2],
            ['property' => '--', 'evaluation' => -2],
        ],
    ])->assertOk();

    $scale = [['property' => 'X', 'evaluation' => 0.3]];
    $this->putJson($url, validEntryPayload($this->area, [
        'short_name' => 'A', 'properties_mode' => 'plus_minus', 'sign_scale' => $scale,
    ]))->assertOk()
        ->assertJsonPath('data.fixed_properties', ['+', '-', 'X']);

    $fresh = $entry->fresh();
    expect($fresh->signScale())->toBe($scale)
        ->and($fresh->resolvePropertyEvaluation('NA'))->toBe('ignored')
        ->and($fresh->resolvePropertyEvaluation('VL'))->toBe(2)
        ->and($fresh->resolvePropertyEvaluation('--'))->toBe(-2)
        ->and(collect($fresh->property_evaluations)->pluck('property')->all())->toContain('NA', 'VL', '--', 'X');

    $withoutScale = validEntryPayload($this->area, [
        'short_name' => 'A', 'properties_mode' => 'plus_minus', 'name' => 'Neuer Name',
    ]);
    unset($withoutScale['sign_scale']);
    $this->putJson($url, $withoutScale)->assertOk()
        ->assertJsonPath('data.name', 'Neuer Name')
        ->assertJsonPath('data.fixed_properties', ['+', '-', 'X']);
    expect($entry->fresh()->signScale())->toBe($scale);

    $nextScale = [['property' => 'Y', 'evaluation' => 0.4]];
    $this->putJson($url, validEntryPayload($this->area, [
        'short_name' => 'A', 'properties_mode' => 'plus_minus', 'sign_scale' => $nextScale,
    ]))->assertOk()
        ->assertJsonPath('data.fixed_properties', ['+', '-', 'Y']);

    $fresh = $entry->fresh();
    expect($fresh->signScale())->toBe($nextScale)
        ->and(collect($fresh->property_evaluations)->pluck('property')->all())->not->toContain('X')
        ->and(collect($fresh->property_evaluations)->pluck('property')->all())->toContain('NA', 'VL', 'Y')
        ->and($fresh->signValue('Y'))->toBe(0.4);
});

test('sign_scale is rejected outside Benotung plus_minus on store and update', function (string $category, string $mode, mixed $signScale) {
    $this->actingAs($this->teacher, 'sanctum');
    $payload = validEntryPayload($this->area, [
        'category' => $category,
        'properties_mode' => $mode,
        'maximum_points' => $mode === 'points' ? 10 : null,
        'sign_scale' => $signScale,
    ]);
    $this->postJson('/api/admin/teaching/entry_definitions', $payload)
        ->assertUnprocessable()->assertJsonValidationErrors('sign_scale');

    $entry = teachingEntryFor($this->teacher, $this->schoolyear, $this->area, ['short_name' => 'S']);
    $this->putJson("/api/admin/teaching/entry_definitions/{$entry->id}", $payload)
        ->assertUnprocessable()->assertJsonValidationErrors('sign_scale');
    expect($entry->fresh()->properties_mode)->toBe('fixed');
})->with([
    'plus empty' => ['Benotung', 'plus', []],
    'plus items' => ['Benotung', 'plus', [['property' => 'x', 'evaluation' => 0.5]]],
    'fixed' => ['Benotung', 'fixed', []],
    'free' => ['Benotung', 'free', []],
    'points' => ['Benotung', 'points', []],
    'Verhalten' => ['Verhalten', 'plus_minus', []],
    'Weitere' => ['Weitere', 'plus_minus', [['property' => 'x', 'evaluation' => 0.5]]],
]);

test('sign_scale rejects reserved duplicate malformed or imprecise values with 422', function (mixed $signScale, string $errorKey) {
    $this->actingAs($this->teacher, 'sanctum');
    $entry = teachingEntryFor($this->teacher, $this->schoolyear, $this->area, [
        'short_name' => 'A', 'properties_mode' => 'plus_minus', 'fixed_properties' => [],
    ]);

    $this->postJson('/api/admin/teaching/entry_definitions', validEntryPayload($this->area, [
        'properties_mode' => 'plus_minus', 'fixed_properties' => [], 'sign_scale' => $signScale,
    ]))->assertUnprocessable()->assertJsonValidationErrors($errorKey);

    $before = $entry->fresh()->getAttributes();
    $this->putJson("/api/admin/teaching/entry_definitions/{$entry->id}", validEntryPayload($this->area, [
        'short_name' => 'A', 'properties_mode' => 'plus_minus', 'sign_scale' => $signScale,
    ]))->assertUnprocessable()->assertJsonValidationErrors($errorKey);
    expect($entry->fresh()->getAttributes())->toBe($before);
})->with([
    'reserved NA' => [[['property' => 'NA', 'evaluation' => 0.2]], 'sign_scale.0.property'],
    'reserved VL' => [[['property' => 'VL', 'evaluation' => 0.2]], 'sign_scale.0.property'],
    'reserved F' => [[['property' => 'F', 'evaluation' => 0.2]], 'sign_scale.0.property'],
    'reserved lowercase na' => [[['property' => 'na', 'evaluation' => 0.2]], 'sign_scale.0.property'],
    'reserved plus' => [[['property' => '+', 'evaluation' => 0.2]], 'sign_scale.0.property'],
    'reserved minus' => [[['property' => '-', 'evaluation' => -0.2]], 'sign_scale.0.property'],
    'reserved unicode minus' => [[['property' => '−', 'evaluation' => -0.2]], 'sign_scale.0.property'],
    'reserved padded unicode minus' => [[['property' => ' − ', 'evaluation' => -0.2]], 'sign_scale.0.property'],
    'duplicate trimmed later index' => [[['property' => ' X ', 'evaluation' => 0.2], ['property' => 'X', 'evaluation' => 0.3]], 'sign_scale.1.property'],
    'duplicate case insensitive' => [[['property' => 'a', 'evaluation' => 0.2], ['property' => 'A', 'evaluation' => 0.3]], 'sign_scale.1.property'],
    'duplicate double plus' => [[['property' => '++', 'evaluation' => 2], ['property' => '++', 'evaluation' => 1.5]], 'sign_scale.1.property'],
    'duplicate unicode double minus' => [[['property' => '−−', 'evaluation' => -2], ['property' => '−−', 'evaluation' => -1]], 'sign_scale.1.property'],
    'blank code' => [[['property' => '   ', 'evaluation' => 0.2]], 'sign_scale.0.property'],
    'too long code' => [[['property' => str_repeat('ä', 51), 'evaluation' => 0.2]], 'sign_scale.0.property'],
    'missing property' => [[['evaluation' => 0.2]], 'sign_scale.0.property'],
    'value above 2' => [[['property' => 'x', 'evaluation' => 2.5]], 'sign_scale.0.evaluation'],
    'value below -2' => [[['property' => 'x', 'evaluation' => -2.5]], 'sign_scale.0.evaluation'],
    'value just above 2 string' => [[['property' => 'x', 'evaluation' => '2,000001']], 'sign_scale.0.evaluation'],
    'value just below -2 string' => [[['property' => 'x', 'evaluation' => '-2,000001']], 'sign_scale.0.evaluation'],
    'seven decimals' => [[['property' => 'x', 'evaluation' => 1.1234567]], 'sign_scale.0.evaluation'],
    'seven decimals string' => [[['property' => 'x', 'evaluation' => '-1.1234567']], 'sign_scale.0.evaluation'],
    'infinite' => [[['property' => 'x', 'evaluation' => '1e999']], 'sign_scale.0.evaluation'],
    'boolean' => [[['property' => 'x', 'evaluation' => true]], 'sign_scale.0.evaluation'],
    'text number' => [[['property' => 'x', 'evaluation' => 'abc']], 'sign_scale.0.evaluation'],
    'null value' => [[['property' => 'x', 'evaluation' => null]], 'sign_scale.0.evaluation'],
    'array value' => [[['property' => 'x', 'evaluation' => [0.2]]], 'sign_scale.0.evaluation'],
    'missing value' => [[['property' => 'x']], 'sign_scale.0.evaluation'],
    'unexpected item key' => [[['property' => 'x', 'evaluation' => 0.2, 'weight' => 1]], 'sign_scale.0'],
    'null scale' => [null, 'sign_scale'],
    'non-array scale' => ['abc', 'sign_scale'],
    'assoc scale' => [['first' => ['property' => 'x', 'evaluation' => 0.2]], 'sign_scale'],
    'more than twenty items' => [array_map(fn (int $i): array => ['property' => 'K'.$i, 'evaluation' => 0.1], range(1, 21)), 'sign_scale'],
]);

test('sign_scale accepts inclusive -2 to 2 six-decimal values tiny decimals and twenty trimmed codes', function () {
    $this->actingAs($this->teacher, 'sanctum');
    $scale = [
        ['property' => ' max ', 'evaluation' => '2'],
        ['property' => 'min', 'evaluation' => '-2'],
        ['property' => 'upper6', 'evaluation' => '1,999999'],
        ['property' => 'lower6', 'evaluation' => -1.999999],
        ['property' => 'tiny', 'evaluation' => 0.000001],
        ...array_map(fn (int $i): array => ['property' => str_pad((string) $i, 2, '0', STR_PAD_LEFT).'k', 'evaluation' => 0.1], range(1, 15)),
    ];
    expect(count($scale))->toBe(20);

    $response = $this->postJson('/api/admin/teaching/entry_definitions', validEntryPayload($this->area, [
        'properties_mode' => 'plus_minus', 'fixed_properties' => [], 'sign_scale' => $scale,
    ]))->assertCreated();

    $entry = TeachingEntryDefinition::findOrFail($response->json('data.id'));
    expect(count($entry->fixed_properties))->toBe(22)
        ->and($entry->fixed_properties)->toContain('+', '-')
        ->and($entry->signValue('max'))->toBe(2)
        ->and($entry->signValue('min'))->toBe(-2)
        ->and($entry->signValue('upper6'))->toBe(1.999999)
        ->and($entry->signValue('lower6'))->toBe(-1.999999)
        ->and($entry->signValue('tiny'))->toBe(0.000001);

    $fiftyChars = str_repeat('a', 50);
    $entry->update(['property_evaluations' => []]);
    $this->putJson("/api/admin/teaching/entry_definitions/{$entry->id}", validEntryPayload($this->area, [
        'short_name' => 'A', 'properties_mode' => 'plus_minus',
        'sign_scale' => [['property' => $fiftyChars, 'evaluation' => 0.5]],
    ]))->assertOk()->assertJsonPath('data.sign_scale.0.property', $fiftyChars);
});

test('store and update persist arbitrary sign scale codes exactly without canonicalization or migration', function () {
    $this->actingAs($this->teacher, 'sanctum');
    $url = '/api/admin/teaching/entry_definitions';
    $scale = [
        ['property' => ' ++ ', 'evaluation' => 2],
        ['property' => '--', 'evaluation' => -1.5],
        ['property' => '−−', 'evaluation' => '-1,25'],
        ['property' => '2+', 'evaluation' => 1.25],
        ['property' => '0', 'evaluation' => -0.5],
        ['property' => '~', 'evaluation' => 1],
        ['property' => '+++', 'evaluation' => 1.5],
        ['property' => 'gut +', 'evaluation' => -2],
    ];
    $expectedScale = [
        ['property' => '++', 'evaluation' => 2],
        ['property' => '--', 'evaluation' => -1.5],
        ['property' => '−−', 'evaluation' => -1.25],
        ['property' => '2+', 'evaluation' => 1.25],
        ['property' => '0', 'evaluation' => -0.5],
        ['property' => '~', 'evaluation' => 1],
        ['property' => '+++', 'evaluation' => 1.5],
        ['property' => 'gut +', 'evaluation' => -2],
    ];
    $expectedFixed = ['+', '-', ...array_column($expectedScale, 'property')];
    sort($expectedFixed, SORT_STRING);

    $id = $this->postJson($url, validEntryPayload($this->area, [
        'properties_mode' => 'plus_minus', 'fixed_properties' => [], 'sign_scale' => $scale,
    ]))->assertCreated()
        ->assertJsonPath('data.fixed_properties', $expectedFixed)
        ->json('data.id');

    $entry = TeachingEntryDefinition::query()->findOrFail($id);
    expect($entry->fixed_properties)->toBe($expectedFixed)
        ->and($entry->property_evaluations)->toEqual($expectedScale)
        ->and($entry->signScale())->toEqual($expectedScale)
        ->and($entry->signValue('+'))->toBe(1)
        ->and($entry->signValue('-'))->toBe(-1)
        ->and($entry->signValue('−'))->toBe(-1)
        ->and($entry->signValue('++'))->toBe(2)
        ->and($entry->signValue('--'))->toBe(-1.5)
        ->and($entry->signValue('−−'))->toBe(-1.25)
        ->and($entry->signValue('2+'))->toBe(1.25)
        ->and($entry->signValue('0'))->toBe(-0.5)
        ->and($entry->signValue('~'))->toBe(1)
        ->and($entry->signValue('+++'))->toBe(1.5)
        ->and($entry->signValue('gut +'))->toBe(-2)
        ->and($entry->signValue('---'))->toBe(-3)
        ->and($entry->signValue('++++'))->toBe(4);

    foreach (['+', '-', '−', '++', '--', '−−', '0', '~', '---'] as $code) {
        expect($entry->resolvePropertyEvaluation($code))->toBe($entry->signValue($code));
    }

    $nextScale = [
        ['property' => '++', 'evaluation' => -2],
        ['property' => '2+', 'evaluation' => 2],
        ['property' => '0', 'evaluation' => '0,75'],
    ];
    $expectedNextScale = [
        ['property' => '++', 'evaluation' => -2],
        ['property' => '2+', 'evaluation' => 2],
        ['property' => '0', 'evaluation' => 0.75],
    ];
    $expectedNextFixed = ['+', '-', '0', '2+', '++'];
    sort($expectedNextFixed, SORT_STRING);

    $this->putJson("$url/$id", validEntryPayload($this->area, [
        'short_name' => 'A', 'properties_mode' => 'plus_minus', 'sign_scale' => $nextScale,
    ]))->assertOk()
        ->assertJsonPath('data.fixed_properties', $expectedNextFixed);

    $fresh = TeachingEntryDefinition::query()->findOrFail($id);
    expect($fresh->signScale())->toEqual($expectedNextScale)
        ->and($fresh->property_evaluations)->toEqual($expectedNextScale)
        ->and($fresh->signValue('+'))->toBe(1)
        ->and($fresh->signValue('-'))->toBe(-1)
        ->and($fresh->signValue('++'))->toBe(-2)
        ->and($fresh->signValue('2+'))->toBe(2)
        ->and($fresh->signValue('0'))->toBe(0.75)
        ->and($fresh->signValue('--'))->toBe(-2)
        ->and($fresh->signValue('−−'))->toBe(-2)
        ->and($fresh->signValue('~'))->toBe(0.5);
});

test('first-time scale configuration protects recorded historical student grades by exact code and value', function () {
    $entry = teachingEntryFor($this->teacher, $this->schoolyear, $this->area, [
        'short_name' => 'PM', 'properties_mode' => 'plus_minus', 'fixed_properties' => [],
    ]);
    $course = definitionCourseFor($this->teacher, $this->schoolyear, $this->area);
    $student = User::factory()->create(['school_id' => $this->school->id, 'schoolyear_id' => $this->schoolyear->id]);
    $historicalGrades = ['++', '--', '0', '~', '---'];
    $rowIds = [];
    foreach ($historicalGrades as $grade) {
        $rowIds[] = definitionStudentEntryFor($course, $student, 'PM', $grade)->id;
    }

    $this->actingAs($this->teacher, 'sanctum');
    $url = "/api/admin/teaching/entry_definitions/{$entry->id}";
    $blockedScales = [
        [['property' => '++', 'evaluation' => 1.5]],
        [['property' => '--', 'evaluation' => -1]],
        [['property' => '0', 'evaluation' => 0.25]],
        [['property' => '~', 'evaluation' => 0]],
        [['property' => '---', 'evaluation' => -2]],
    ];

    foreach ($blockedScales as $attempt) {
        $this->putJson($url, validEntryPayload($this->area, [
            'short_name' => 'PM', 'properties_mode' => 'plus_minus', 'sign_scale' => $attempt,
        ]))->assertUnprocessable()
            ->assertJsonValidationErrors('sign_scale')
            ->assertJsonPath('errors.sign_scale.0', 'Bereits verwendete Kürzel der festen Auswahlliste können nur dann entfernt oder neu belegt werden, wenn der bisherige oder historische Wert erhalten bleibt.');
        expect($entry->fresh()->signScale())->toBeNull();
    }

    $allowedScale = [
        ['property' => '++', 'evaluation' => 2],
        ['property' => '--', 'evaluation' => -2],
        ['property' => '0', 'evaluation' => 0],
        ['property' => '~', 'evaluation' => 0.5],
        ['property' => '−−', 'evaluation' => -0.5],
        ['property' => '2+', 'evaluation' => 1.75],
        ['property' => '+++', 'evaluation' => 2],
    ];
    $this->putJson($url, validEntryPayload($this->area, [
        'short_name' => 'PM', 'properties_mode' => 'plus_minus', 'sign_scale' => $allowedScale,
    ]))->assertOk();

    $fresh = $entry->fresh();
    expect($fresh->signScale())->toEqual($allowedScale)
        ->and($fresh->signValue('++'))->toBe(2)
        ->and($fresh->signValue('--'))->toBe(-2)
        ->and($fresh->signValue('−−'))->toBe(-0.5)
        ->and($fresh->signValue('2+'))->toBe(1.75)
        ->and($fresh->signValue('+++'))->toBe(2)
        ->and($fresh->signValue('---'))->toBe(-3)
        ->and($fresh->resolvePropertyEvaluation('---'))->toBe(-3)
        ->and(TeachingCourseStudentEntry::query()->whereKey($rowIds)->orderBy('id')->pluck('grade')->all())->toBe($historicalGrades);
});

test('later scale additions reweighting and removal respect historical fallback and configured protection', function () {
    $this->actingAs($this->teacher, 'sanctum');
    $url = '/api/admin/teaching/entry_definitions';
    $id = $this->postJson($url, validEntryPayload($this->area, [
        'short_name' => 'PM', 'properties_mode' => 'plus_minus', 'fixed_properties' => [],
        'sign_scale' => [['property' => 'A', 'evaluation' => 0.25]],
    ]))->assertCreated()->json('data.id');
    $entry = TeachingEntryDefinition::query()->findOrFail($id);
    $updateUrl = "$url/$id";

    $course = definitionCourseFor($this->teacher, $this->schoolyear, $this->area);
    $student = User::factory()->create(['school_id' => $this->school->id, 'schoolyear_id' => $this->schoolyear->id]);
    $baseGrades = ['++', '0', '~'];
    $rowIds = [];
    foreach ($baseGrades as $grade) {
        $rowIds[] = definitionStudentEntryFor($course, $student, 'PM', $grade)->id;
    }

    foreach ([
        [['property' => 'A', 'evaluation' => 0.25], ['property' => '++', 'evaluation' => 1.5]],
        [['property' => 'A', 'evaluation' => 0.25], ['property' => '0', 'evaluation' => 0.5]],
        [['property' => 'A', 'evaluation' => 0.25], ['property' => '~', 'evaluation' => -1]],
    ] as $attempt) {
        $this->putJson($updateUrl, validEntryPayload($this->area, [
            'short_name' => 'PM', 'properties_mode' => 'plus_minus', 'sign_scale' => $attempt,
        ]))->assertUnprocessable()->assertJsonValidationErrors('sign_scale');
    }

    $withOptional = [
        ['property' => 'A', 'evaluation' => 0.25],
        ['property' => '++', 'evaluation' => 2],
        ['property' => '0', 'evaluation' => 0],
        ['property' => '~', 'evaluation' => 0.5],
        ['property' => '--', 'evaluation' => -1],
    ];
    $this->putJson($updateUrl, validEntryPayload($this->area, [
        'short_name' => 'PM', 'properties_mode' => 'plus_minus', 'sign_scale' => $withOptional,
    ]))->assertOk()->assertJsonPath('data.sign_scale', $withOptional);
    expect($entry->fresh()->signValue('--'))->toBe(-1);

    $rowIds[] = definitionStudentEntryFor($course, $student, 'PM', '--')->id;
    $rowIds[] = definitionStudentEntryFor($course, $student, 'PM', 'A')->id;
    $allRecordedGrades = [...$baseGrades, '--', 'A'];

    foreach ([
        'reweight configured -- to fallback -2' => [['property' => 'A', 'evaluation' => 0.25], ['property' => '++', 'evaluation' => 2], ['property' => '0', 'evaluation' => 0], ['property' => '~', 'evaluation' => 0.5], ['property' => '--', 'evaluation' => -2]],
        'remove configured -- despite different fallback' => [['property' => 'A', 'evaluation' => 0.25], ['property' => '++', 'evaluation' => 2], ['property' => '0', 'evaluation' => 0], ['property' => '~', 'evaluation' => 0.5]],
        'remove used custom code A without fallback' => [['property' => '++', 'evaluation' => 2], ['property' => '0', 'evaluation' => 0], ['property' => '~', 'evaluation' => 0.5], ['property' => '--', 'evaluation' => -1]],
    ] as $attempt) {
        $this->putJson($updateUrl, validEntryPayload($this->area, [
            'short_name' => 'PM', 'properties_mode' => 'plus_minus', 'sign_scale' => $attempt,
        ]))->assertUnprocessable()->assertJsonValidationErrors('sign_scale');
    }
    expect($entry->fresh()->signScale())->toEqual($withOptional);

    $remainingScale = [
        ['property' => 'A', 'evaluation' => 0.25],
        ['property' => '--', 'evaluation' => -1],
    ];
    $this->putJson($updateUrl, validEntryPayload($this->area, [
        'short_name' => 'PM', 'properties_mode' => 'plus_minus', 'sign_scale' => $remainingScale,
    ]))->assertOk()->assertJsonPath('data.sign_scale', $remainingScale);

    $fresh = $entry->fresh();
    expect($fresh->signScale())->toEqual($remainingScale)
        ->and($fresh->fixed_properties)->toBe(['+', '-', '--', 'A'])
        ->and(collect($fresh->property_evaluations)->pluck('property')->all())->toBe(['A', '--'])
        ->and($fresh->signValue('++'))->toBe(2)
        ->and($fresh->signValue('0'))->toBe(0)
        ->and($fresh->signValue('~'))->toBe(0.5)
        ->and($fresh->resolvePropertyEvaluation('++'))->toBe(2)
        ->and($fresh->resolvePropertyEvaluation('0'))->toBe(0)
        ->and($fresh->resolvePropertyEvaluation('~'))->toBe(0.5)
        ->and($fresh->signValue('--'))->toBe(-1)
        ->and($fresh->signValue('A'))->toBe(0.25)
        ->and(TeachingCourseStudentEntry::query()->whereKey($rowIds)->orderBy('id')->pluck('grade')->all())->toBe($allRecordedGrades);
});

test('historical work grades protect first and later scale assignments by exact code and value', function () {
    $entry = teachingEntryFor($this->teacher, $this->schoolyear, $this->area, [
        'short_name' => 'PW', 'properties_mode' => 'plus_minus', 'fixed_properties' => [],
    ]);
    $course = definitionCourseFor($this->teacher, $this->schoolyear, $this->area);
    $groups = [
        ['student_ids' => [], 'grade' => '--'],
        ['student_ids' => [123], 'grades' => [['student_id' => 123, 'grade' => '0'], ['student_id' => 124, 'grade' => '~']]],
    ];
    TeachingCourseWork::factory()->create([
        'teaching_course_id' => $course->id, 'type' => 'PW', 'groups' => $groups,
    ]);

    $this->actingAs($this->teacher, 'sanctum');
    $url = "/api/admin/teaching/entry_definitions/{$entry->id}";
    foreach ([
        [['property' => '--', 'evaluation' => -1]],
        [['property' => '0', 'evaluation' => 0.25]],
    ] as $attempt) {
        $this->putJson($url, validEntryPayload($this->area, [
            'short_name' => 'PW', 'properties_mode' => 'plus_minus', 'sign_scale' => $attempt,
        ]))->assertUnprocessable()->assertJsonValidationErrors('sign_scale');
    }
    expect($entry->fresh()->signScale())->toBeNull();

    $initial = [['property' => '--', 'evaluation' => -2], ['property' => '0', 'evaluation' => 0]];
    $this->putJson($url, validEntryPayload($this->area, [
        'short_name' => 'PW', 'properties_mode' => 'plus_minus', 'sign_scale' => $initial,
    ]))->assertOk();

    $this->putJson($url, validEntryPayload($this->area, [
        'short_name' => 'PW', 'properties_mode' => 'plus_minus',
        'sign_scale' => [...$initial, ['property' => '~', 'evaluation' => 0]],
    ]))->assertUnprocessable()->assertJsonValidationErrors('sign_scale');

    $allowed = [...$initial, ['property' => '~', 'evaluation' => 0.5]];
    $this->putJson($url, validEntryPayload($this->area, [
        'short_name' => 'PW', 'properties_mode' => 'plus_minus', 'sign_scale' => $allowed,
    ]))->assertOk()->assertJsonPath('data.sign_scale', $allowed);

    expect($entry->fresh()->signScale())->toEqual($allowed)
        ->and(TeachingCourseWork::query()->where('type', 'PW')->sole()->groups)->toEqual($groups);
});

test('calculation settings cannot change or delete configured scale mappings but allow other settings', function () {
    $entry = teachingEntryFor($this->teacher, $this->schoolyear, $this->area, [
        'short_name' => 'A', 'properties_mode' => 'plus_minus', 'fixed_properties' => [],
    ]);
    $this->actingAs($this->teacher, 'sanctum');
    $url = "/api/admin/teaching/entry_definitions/{$entry->id}";
    $scale = [['property' => 'halb', 'evaluation' => 0.5]];

    $this->putJson($url, validEntryPayload($this->area, [
        'short_name' => 'A', 'properties_mode' => 'plus_minus', 'sign_scale' => $scale,
    ]))->assertOk();

    $storedMappings = $entry->fresh()->property_evaluations;
    foreach ([$scale, [], null] as $attempt) {
        $this->putJson("$url/calculation-settings", ['property_evaluations' => $attempt])
            ->assertUnprocessable()->assertJsonValidationErrors('property_evaluations');
        expect($entry->fresh()->property_evaluations)->toBe($storedMappings);
    }

    $part = TeachingEntryGradingPart::factory()->create([
        'school_id' => $this->school->id, 'schoolyear_id' => $this->schoolyear->id,
        'user_id' => $this->teacher->id, 'teaching_entry_area_id' => $this->area->id,
    ]);
    $entry->update(['teaching_entry_grading_part_id' => $part->id]);

    $this->putJson("$url/calculation-settings", [
        'calculation_mode' => 'plus_minus', 'grading_part_weight' => 2, 'grading_part_assessment_mode' => 'other',
    ])->assertOk()->assertJsonPath('data.grading_part_weight', 2)->assertJsonPath('data.sign_scale', $scale);

    $this->putJson("$url/calculation-settings", ['grading_part_other_assessment_mode' => 'balance_rounding'])
        ->assertOk()->assertJsonPath('data.grading_part_other_assessment_mode', 'balance_rounding')
        ->assertJsonPath('data.sign_scale', $scale);

    expect($entry->fresh()->property_evaluations)->toBe($storedMappings)
        ->and($entry->fresh()->signValue('halb'))->toBe(0.5);
});

test('historical grades keep their exact meaning after configuring scale and are never rewritten', function () {
    $entry = teachingEntryFor($this->teacher, $this->schoolyear, $this->area, [
        'short_name' => 'PM', 'properties_mode' => 'plus_minus', 'fixed_properties' => [],
    ]);
    $course = definitionCourseFor($this->teacher, $this->schoolyear, $this->area);
    $student = User::factory()->create(['school_id' => $this->school->id, 'schoolyear_id' => $this->schoolyear->id]);
    $historicalGrades = ['++', '---', '−', '0', '~'];
    $rows = [];
    foreach ($historicalGrades as $grade) {
        $rows[] = definitionStudentEntryFor($course, $student, 'PM', $grade)->id;
    }

    $this->actingAs($this->teacher, 'sanctum');
    $this->putJson("/api/admin/teaching/entry_definitions/{$entry->id}", validEntryPayload($this->area, [
        'short_name' => 'PM', 'properties_mode' => 'plus_minus',
        'sign_scale' => [['property' => 'A', 'evaluation' => 0.5]],
    ]))->assertOk();

    $fresh = $entry->fresh();
    expect($fresh->signValue('++'))->toBe(2)
        ->and($fresh->signValue('---'))->toBe(-3)
        ->and($fresh->signValue('−'))->toBe(-1)
        ->and($fresh->signValue('0'))->toBe(0)
        ->and($fresh->signValue('~'))->toBe(0.5)
        ->and($fresh->signValue('A'))->toBe(0.5)
        ->and($fresh->resolvePropertyEvaluation('++'))->toBe(2)
        ->and($fresh->resolvePropertyEvaluation('0'))->toBe(0)
        ->and($fresh->resolvePropertyEvaluation('~'))->toBe(0.5)
        ->and(TeachingCourseStudentEntry::query()->whereKey($rows)->orderBy('id')->pluck('grade')->all())->toBe($historicalGrades);
});

test('removing or reweighting used scale codes is refused without rewriting recorded entries', function () {
    $this->actingAs($this->teacher, 'sanctum');
    $id = $this->postJson('/api/admin/teaching/entry_definitions', validEntryPayload($this->area, [
        'short_name' => 'PM', 'properties_mode' => 'plus_minus', 'fixed_properties' => [],
        'sign_scale' => [['property' => 'X', 'evaluation' => 0.25], ['property' => 'Y', 'evaluation' => -0.5], ['property' => '0', 'evaluation' => 0]],
    ]))->assertCreated()->json('data.id');
    $entry = TeachingEntryDefinition::findOrFail($id);

    $course = definitionCourseFor($this->teacher, $this->schoolyear, $this->area);
    $student = User::factory()->create(['school_id' => $this->school->id, 'schoolyear_id' => $this->schoolyear->id]);
    $usedX = definitionStudentEntryFor($course, $student, 'PM', 'X');
    $usedZero = definitionStudentEntryFor($course, $student, 'PM', '0');
    $url = "/api/admin/teaching/entry_definitions/{$id}";

    foreach ([
        [['property' => 'Y', 'evaluation' => -0.5], ['property' => '0', 'evaluation' => 0]],
        [['property' => 'X', 'evaluation' => 0.5], ['property' => 'Y', 'evaluation' => -0.5], ['property' => '0', 'evaluation' => 0]],
    ] as $attempt) {
        $this->putJson($url, validEntryPayload($this->area, [
            'short_name' => 'PM', 'properties_mode' => 'plus_minus', 'sign_scale' => $attempt,
        ]))->assertUnprocessable()->assertJsonValidationErrors('sign_scale');
        expect($entry->fresh()->signValue('X'))->toBe(0.25)
            ->and($usedX->fresh()->grade)->toBe('X');
    }

    $allowedScale = [['property' => 'X', 'evaluation' => 0.25], ['property' => 'Z', 'evaluation' => 0.1]];
    $this->putJson($url, validEntryPayload($this->area, [
        'short_name' => 'PM', 'properties_mode' => 'plus_minus', 'sign_scale' => $allowedScale,
    ]))->assertOk()->assertJsonPath('data.sign_scale', $allowedScale);

    expect($entry->fresh()->signValue('Z'))->toBe(0.1)
        ->and($entry->fresh()->signValue('Y'))->toBeNull()
        ->and($usedX->fresh()->grade)->toBe('X')
        ->and($usedZero->fresh()->grade)->toBe('0');
});

test('renaming a used grading type preserves its identity for works and entries in its course area only', function () {
    $definition = teachingEntryFor($this->teacher, $this->schoolyear, $this->area, ['short_name' => 'OLD']);
    $other = teachingEntryFor($this->teacher, $this->schoolyear, $this->otherArea, ['short_name' => 'OLD']);
    $course = definitionCourseFor($this->teacher, $this->schoolyear, $this->area);
    $otherCourse = definitionCourseFor($this->teacher, $this->schoolyear, $this->otherArea);
    $student = User::factory()->create(['school_id' => $this->school->id, 'schoolyear_id' => $this->schoolyear->id]);
    $work = TeachingCourseWork::factory()->create(['teaching_course_id' => $course->id, 'type' => 'OLD']);
    $otherWork = TeachingCourseWork::factory()->create(['teaching_course_id' => $otherCourse->id, 'type' => 'OLD']);
    $entry = definitionStudentEntryFor($course, $student, 'OLD', '2');
    $legacy = definitionStudentEntryFor($course, $student, 'OLD', '3');

    expect($work->teachingEntryDefinition->id)->toBe($definition->id)
        ->and($entry->teachingEntryDefinition->id)->toBe($definition->id);
    DB::table('teaching_course_student_entries')->where('id', $legacy->id)->update(['teaching_entry_definition_id' => null]);

    $this->actingAs($this->teacher, 'sanctum')
        ->putJson("/api/admin/teaching/entry_definitions/{$definition->id}", validEntryPayload($this->area, ['short_name' => 'NEW']))
        ->assertOk()->assertJsonPath('data.id', $definition->id)->assertJsonPath('data.is_in_use', true);

    foreach ([$work, $entry, $legacy] as $assessment) {
        expect($assessment->fresh()->type)->toBe('NEW')
            ->and($assessment->fresh()->teaching_entry_definition_id)->toBe($definition->id);
    }

    expect($otherWork->fresh()->type)->toBe('OLD')
        ->and($otherWork->fresh()->teaching_entry_definition_id)->toBe($other->id)
        ->and($entry->fresh()->grade)->toBe('2')
        ->and($legacy->fresh()->grade)->toBe('3');
});

test('a configured scale may be renamed without changing recorded grade values but not moved or repurposed', function (string $scenario) {
    $this->actingAs($this->teacher, 'sanctum');
    $id = $this->postJson('/api/admin/teaching/entry_definitions', validEntryPayload($this->area, [
        'short_name' => 'PM', 'properties_mode' => 'plus_minus', 'fixed_properties' => [],
        'sign_scale' => [['property' => 'X', 'evaluation' => 0.25]],
    ]))->assertCreated()->json('data.id');

    $course = definitionCourseFor($this->teacher, $this->schoolyear, $this->area);
    $student = User::factory()->create(['school_id' => $this->school->id, 'schoolyear_id' => $this->schoolyear->id]);
    $studentEntry = definitionStudentEntryFor($course, $student, 'PM', $scenario === 'anchor-only grade' ? '+' : 'X');
    $entry = TeachingEntryDefinition::findOrFail($id);
    $before = $entry->getAttributes();

    $overrides = match ($scenario) {
        'short name', 'anchor-only grade' => ['short_name' => 'PN'],
        'area' => ['teaching_entry_area_id' => $this->otherArea->id],
        'properties_mode' => ['properties_mode' => 'plus'],
        'category' => ['category' => 'Weitere'],
    };

    $response = $this->putJson("/api/admin/teaching/entry_definitions/{$id}", validEntryPayload($this->area, [
        'short_name' => 'PM', 'properties_mode' => 'plus_minus',
        ...$overrides,
    ]));

    if (isset($overrides['short_name'])) {
        $response->assertOk()->assertJsonPath('data.short_name', 'PN');
        expect($studentEntry->fresh()->type)->toBe('PN')
            ->and($studentEntry->fresh()->teaching_entry_definition_id)->toBe($entry->id);
    } else {
        $response->assertUnprocessable()->assertJsonValidationErrors('sign_scale');
        expect($entry->fresh()->getAttributes())->toBe($before);
    }

    expect($studentEntry->fresh()->grade)->toBe($scenario === 'anchor-only grade' ? '+' : 'X');
})->with(['short name', 'area', 'properties_mode', 'category', 'anchor-only grade']);

test('scale code protection only considers matching area school schoolyear teacher type and non-null grades', function (string $scenario) {
    $this->actingAs($this->teacher, 'sanctum');
    $id = $this->postJson('/api/admin/teaching/entry_definitions', validEntryPayload($this->area, [
        'short_name' => 'PM', 'properties_mode' => 'plus_minus', 'fixed_properties' => [],
        'sign_scale' => [['property' => 'X', 'evaluation' => 0.25]],
    ]))->assertCreated()->json('data.id');

    $student = User::factory()->create(['school_id' => $this->school->id, 'schoolyear_id' => $this->schoolyear->id]);
    $otherSchool = School::factory()->create();
    $otherYear = Schoolyear::factory()->create(['school_id' => $this->school->id]);
    $courseAttributes = match ($scenario) {
        'other area' => ['teaching_entry_area_id' => $this->otherArea->id],
        'other schoolyear' => ['schoolyear_id' => $otherYear->id],
        'other teacher' => ['user_id' => $this->otherTeacher->id],
        'other school' => ['school_id' => $otherSchool->id, 'schoolyear_id' => Schoolyear::factory()->create(['school_id' => $otherSchool->id])->id],
        default => [],
    };
    $course = definitionCourseFor($this->teacher, $this->schoolyear, $this->area, $courseAttributes);
    $grade = $scenario === 'null grade' ? null : 'X';
    $type = $scenario === 'other type' ? 'OTHER' : 'PM';
    $outsideEntry = definitionStudentEntryFor($course, $student, $type, $grade);

    $this->putJson("/api/admin/teaching/entry_definitions/{$id}", validEntryPayload($this->area, [
        'short_name' => 'PM', 'properties_mode' => 'plus_minus', 'sign_scale' => [],
    ]))->assertOk()->assertJsonPath('data.sign_scale', []);

    expect($outsideEntry->fresh()->grade)->toBe($grade);
})->with(['other area', 'other schoolyear', 'other teacher', 'other school', 'other type', 'null grade']);

test('plus mode remains unchanged in sign resolution and never exposes a sign scale', function () {
    $entry = teachingEntryFor($this->teacher, $this->schoolyear, $this->area, [
        'properties_mode' => 'plus', 'fixed_properties' => [],
    ]);
    expect($entry->signScale())->toBeNull()
        ->and($entry->resolvePropertyEvaluation('+'))->toBe(1)
        ->and($entry->resolvePropertyEvaluation('+++'))->toBe(3)
        ->and($entry->resolvePropertyEvaluation('0'))->toBeNull()
        ->and($entry->resolvePropertyEvaluation('~'))->toBeNull()
        ->and($entry->resolvePropertyEvaluation('-'))->toBeNull();
});

test('scale codes used only in unsynced work groups or per student grade entries block removal and reweighting', function () {
    $this->actingAs($this->teacher, 'sanctum');
    $id = $this->postJson('/api/admin/teaching/entry_definitions', validEntryPayload($this->area, [
        'short_name' => 'PM', 'properties_mode' => 'plus_minus', 'fixed_properties' => [],
        'sign_scale' => [
            ['property' => 'X', 'evaluation' => 0.25],
            ['property' => 'Y', 'evaluation' => -0.5],
            ['property' => 'Z', 'evaluation' => 0.1],
        ],
    ]))->assertCreated()->json('data.id');

    $course = definitionCourseFor($this->teacher, $this->schoolyear, $this->area);
    $groups = [
        ['student_ids' => [], 'grade' => 'X'],
        ['student_ids' => [], 'grades' => [['student_id' => 999999, 'grade' => 'Y'], ['grade' => 'ZZ']]],
        ['student_ids' => [999998], 'grade' => 'ZZ'],
    ];
    $work = TeachingCourseWork::factory()->create([
        'teaching_course_id' => $course->id, 'type' => 'PM', 'groups' => $groups,
    ]);
    expect(TeachingCourseStudentEntry::query()->count())->toBe(0);

    $url = "/api/admin/teaching/entry_definitions/{$id}";
    foreach ([
        'remove group grade' => [['property' => 'Y', 'evaluation' => -0.5], ['property' => 'Z', 'evaluation' => 0.1]],
        'reweight per-student grade' => [['property' => 'X', 'evaluation' => 0.25], ['property' => 'Y', 'evaluation' => -0.25], ['property' => 'Z', 'evaluation' => 0.1]],
    ] as $attempt) {
        $this->putJson($url, validEntryPayload($this->area, [
            'short_name' => 'PM', 'properties_mode' => 'plus_minus', 'sign_scale' => $attempt,
        ]))->assertUnprocessable()->assertJsonValidationErrors('sign_scale');
    }

    $allowed = [
        ['property' => 'X', 'evaluation' => 0.25],
        ['property' => 'Y', 'evaluation' => -0.5],
    ];
    $this->putJson($url, validEntryPayload($this->area, [
        'short_name' => 'PM', 'properties_mode' => 'plus_minus', 'sign_scale' => $allowed,
    ]))->assertOk()->assertJsonPath('data.sign_scale', $allowed);

    expect($work->fresh()->groups)->toEqual($groups);
});

test('work group grades outside scope or without exact code match do not block scale code changes', function (string $scenario) {
    $this->actingAs($this->teacher, 'sanctum');
    $id = $this->postJson('/api/admin/teaching/entry_definitions', validEntryPayload($this->area, [
        'short_name' => 'PM', 'properties_mode' => 'plus_minus', 'fixed_properties' => [],
        'sign_scale' => [['property' => 'X', 'evaluation' => 0.25]],
    ]))->assertCreated()->json('data.id');

    $otherSchool = School::factory()->create();
    $courseOverrides = match ($scenario) {
        'other area' => ['teaching_entry_area_id' => $this->otherArea->id],
        'other schoolyear' => ['schoolyear_id' => Schoolyear::factory()->create(['school_id' => $this->school->id])->id],
        'other teacher' => ['user_id' => $this->otherTeacher->id],
        'other school' => ['school_id' => $otherSchool->id, 'schoolyear_id' => Schoolyear::factory()->create(['school_id' => $otherSchool->id])->id],
        default => [],
    };
    $course = definitionCourseFor($this->teacher, $this->schoolyear, $this->area, $courseOverrides);
    $groups = match ($scenario) {
        'other type' => [['student_ids' => [], 'grade' => 'X']],
        'non-exact codes' => [['student_ids' => [], 'grade' => 'XX'], ['student_ids' => [], 'grades' => [['student_id' => 1, 'grade' => 'x'], ['grade' => null]]]],
        default => [['student_ids' => [], 'grade' => 'X']],
    };
    $work = TeachingCourseWork::factory()->create([
        'teaching_course_id' => $course->id,
        'type' => $scenario === 'other type' ? 'OTHER' : 'PM',
        'groups' => $groups,
    ]);

    $this->putJson("/api/admin/teaching/entry_definitions/{$id}", validEntryPayload($this->area, [
        'short_name' => 'PM', 'properties_mode' => 'plus_minus', 'sign_scale' => [],
    ]))->assertOk()->assertJsonPath('data.sign_scale', []);

    expect($work->fresh()->groups)->toEqual($groups);
})->with(['other area', 'other schoolyear', 'other teacher', 'other school', 'other type', 'non-exact codes']);

test('identity changes without student rows check raw work grades only for non-empty values in scope', function (string $groupsScenario, string $identityField, bool $blocked) {
    $this->actingAs($this->teacher, 'sanctum');
    $id = $this->postJson('/api/admin/teaching/entry_definitions', validEntryPayload($this->area, [
        'short_name' => 'PM', 'properties_mode' => 'plus_minus', 'fixed_properties' => [],
        'sign_scale' => [['property' => 'X', 'evaluation' => 0.25]],
    ]))->assertCreated()->json('data.id');

    $courseOverrides = $groupsScenario === 'out of scope area' ? ['teaching_entry_area_id' => $this->otherArea->id] : [];
    $course = definitionCourseFor($this->teacher, $this->schoolyear, $this->area, $courseOverrides);
    $groups = match ($groupsScenario) {
        'group grade' => [['student_ids' => [], 'grade' => '++']],
        'per-student grade only' => [['student_ids' => [], 'grades' => [['student_id' => 999999, 'grade' => '+'], ['grade' => null]]]],
        'empty or null grades only' => [['student_ids' => [], 'grade' => '', 'grades' => [['student_id' => 999999, 'grade' => null]]]],
        default => [['student_ids' => [], 'grade' => 'X']],
    };
    $work = TeachingCourseWork::factory()->create([
        'teaching_course_id' => $course->id,
        'type' => $groupsScenario === 'other type' ? 'OTHER' : 'PM',
        'groups' => $groups,
    ]);
    expect(TeachingCourseStudentEntry::query()->count())->toBe(0);

    $entry = TeachingEntryDefinition::findOrFail($id);
    $before = $entry->getAttributes();
    $overrides = [
        'short_name' => ['short_name' => 'PN'],
        'area' => ['teaching_entry_area_id' => $this->otherArea->id],
        'properties_mode' => ['properties_mode' => 'plus'],
        'category' => ['category' => 'Weitere'],
    ][$identityField];

    $request = $this->putJson("/api/admin/teaching/entry_definitions/{$id}", validEntryPayload($this->area, [
        'short_name' => 'PM', 'properties_mode' => 'plus_minus', ...$overrides,
    ]));

    if ($blocked) {
        $request->assertUnprocessable()->assertJsonValidationErrors('sign_scale');
        expect($entry->fresh()->getAttributes())->toBe($before);
    } else {
        $request->assertOk();
    }
    expect($work->fresh()->groups)->toEqual($groups);
})->with([
    'group grade short name' => ['group grade', 'short_name', false],
    'group grade area' => ['group grade', 'area', true],
    'group grade mode' => ['group grade', 'properties_mode', true],
    'group grade category' => ['group grade', 'category', true],
    'per-student grade only short name' => ['per-student grade only', 'short_name', false],
    'per-student grade only mode' => ['per-student grade only', 'properties_mode', true],
    'empty or null grades allowed' => ['empty or null grades only', 'short_name', false],
    'out of scope work grade allowed' => ['out of scope area', 'short_name', false],
    'other work type grade allowed' => ['other type', 'short_name', false],
]);

test('graded points entry is refused to switch into a fixed plus minus scale and keeps values', function () {
    $entry = teachingEntryFor($this->teacher, $this->schoolyear, $this->area, [
        'short_name' => 'PK', 'properties_mode' => 'points', 'maximum_points' => 10, 'fixed_properties' => [],
    ]);
    $course = definitionCourseFor($this->teacher, $this->schoolyear, $this->area);
    $student = User::factory()->create(['school_id' => $this->school->id, 'schoolyear_id' => $this->schoolyear->id]);
    $studentEntry = definitionStudentEntryFor($course, $student, 'PK', '2.5');

    $this->actingAs($this->teacher, 'sanctum');
    $this->putJson("/api/admin/teaching/entry_definitions/{$entry->id}", validEntryPayload($this->area, [
        'short_name' => 'PK', 'properties_mode' => 'plus_minus', 'fixed_properties' => [], 'maximum_points' => null,
        'sign_scale' => [['property' => 'gut', 'evaluation' => 0.5]],
    ]))->assertUnprocessable()->assertJsonValidationErrors('sign_scale');

    $fresh = $entry->fresh();
    expect($fresh->properties_mode)->toBe('points')
        ->and((float) $fresh->maximum_points)->toBe(10.0)
        ->and($fresh->signScale())->toBeNull()
        ->and($fresh->resolvePropertyEvaluation('2.5'))->toBe(2.5)
        ->and($studentEntry->fresh()->grade)->toBe('2.5');
});

test('identity guard activates when either current or next scale is configured', function (string $scenario, bool $allowed) {
    $attributes = match (true) {
        str_starts_with($scenario, 'points') => ['short_name' => 'T', 'properties_mode' => 'points', 'maximum_points' => 10, 'fixed_properties' => []],
        default => ['short_name' => 'T', 'properties_mode' => 'plus_minus', 'fixed_properties' => []],
    };
    $entry = teachingEntryFor($this->teacher, $this->schoolyear, $this->area, $attributes);
    $course = definitionCourseFor($this->teacher, $this->schoolyear, $this->area);

    if ($scenario !== 'points unused into scale') {
        $student = User::factory()->create(['school_id' => $this->school->id, 'schoolyear_id' => $this->schoolyear->id]);
        if ($scenario === 'points with work-only grade into scale') {
            TeachingCourseWork::factory()->create([
                'teaching_course_id' => $course->id, 'type' => 'T',
                'groups' => [['student_ids' => [], 'grade' => '2.5']],
            ]);
        } else {
            definitionStudentEntryFor($course, $student, 'T', str_starts_with($scenario, 'points') ? '2.5' : '++');
        }
    }

    $payload = match ($scenario) {
        'points unused into scale', 'points with work-only grade into scale' => validEntryPayload($this->area, [
            'short_name' => 'T', 'properties_mode' => 'plus_minus', 'maximum_points' => null, 'fixed_properties' => [],
            'sign_scale' => [['property' => 'gut', 'evaluation' => 0.5]],
        ]),
        'points without scale to legacy plus_minus' => validEntryPayload($this->area, [
            'short_name' => 'T', 'properties_mode' => 'plus_minus', 'maximum_points' => null, 'fixed_properties' => [],
        ]),
        'legacy plus_minus activates scale same identity' => validEntryPayload($this->area, [
            'short_name' => 'T', 'properties_mode' => 'plus_minus', 'fixed_properties' => [],
            'sign_scale' => [['property' => 'gut', 'evaluation' => 0.5]],
        ]),
        default => validEntryPayload($this->area, [
            'short_name' => 'TN', 'properties_mode' => 'plus_minus', 'fixed_properties' => [],
            'sign_scale' => [['property' => 'gut', 'evaluation' => 0.5]],
        ]),
    };

    $this->actingAs($this->teacher, 'sanctum');
    $response = $this->putJson("/api/admin/teaching/entry_definitions/{$entry->id}", $payload);

    if ($allowed) {
        $response->assertOk();
    } else {
        $response->assertUnprocessable()->assertJsonValidationErrors('sign_scale');
    }

    $fresh = $entry->fresh();
    if (! $allowed) {
        expect($fresh->properties_mode)->toBe($attributes['properties_mode'])
            ->and($fresh->short_name)->toBe('T')
            ->and($fresh->signScale())->toBeNull();
    } elseif ($scenario === 'legacy plus_minus activates scale same identity') {
        expect($fresh->signScale())->not->toBeNull()
            ->and($fresh->signValue('++'))->toBe(2)
            ->and($fresh->signValue('gut'))->toBe(0.5);
    } elseif ($scenario === 'points without scale to legacy plus_minus') {
        expect($fresh->properties_mode)->toBe('plus_minus')->and($fresh->signScale())->toBeNull();
    } else {
        expect($fresh->signScale())->not->toBeNull();
    }
})->with([
    'points unused into scale' => ['points unused into scale', true],
    'points with work-only grade into scale' => ['points with work-only grade into scale', false],
    'points without scale to legacy plus_minus' => ['points without scale to legacy plus_minus', true],
    'legacy plus_minus activates scale same identity' => ['legacy plus_minus activates scale same identity', true],
    'legacy plus_minus activates scale with short name change' => ['legacy plus_minus activates scale with short name change', false],
]);

test('rejects type changes on assigned entries that would mix their group with 422 without changing stored entry', function (string $mode, array $fixed, ?float $maximum) {
    $gId = '18b12f8d-a9a2-4c09-bca4-000000000801';
    $p1 = TeachingEntryGradingPart::factory()->create(['school_id' => $this->school->id, 'schoolyear_id' => $this->schoolyear->id, 'user_id' => $this->teacher->id, 'teaching_entry_area_id' => $this->area->id, 'allowed_entry_types' => 'all']);
    $p2 = TeachingEntryGradingPart::factory()->create(['school_id' => $this->school->id, 'schoolyear_id' => $this->schoolyear->id, 'user_id' => $this->teacher->id, 'teaching_entry_area_id' => $this->area->id, 'allowed_entry_types' => 'all']);
    $e1 = teachingEntryFor($this->teacher, $this->schoolyear, $this->area, [
        'teaching_entry_grading_part_id' => $p1->id, 'short_name' => 'P1', 'has_properties' => true,
        'properties_mode' => 'points', 'maximum_points' => 20, 'fixed_properties' => [],
    ]);
    $e2 = teachingEntryFor($this->teacher, $this->schoolyear, $this->area, [
        'teaching_entry_grading_part_id' => $p2->id, 'short_name' => 'P2', 'has_properties' => true,
        'properties_mode' => 'points', 'maximum_points' => 20, 'fixed_properties' => [],
    ]);

    $this->actingAs($this->teacher, 'sanctum')
        ->putJson("/api/admin/teaching/entry_areas/{$this->area->id}", [
            'name' => $this->area->name,
            'grading_part_groups' => [['id' => $gId, 'name' => 'Punkte', 'part_ids' => [$p1->id, $p2->id]]],
        ])->assertOk();

    $beforeEntry = $e2->fresh()->getRawOriginal();
    $this->putJson("/api/admin/teaching/entry_definitions/{$e2->id}", validEntryPayload($this->area, [
        'short_name' => 'NEU2',
        'properties_mode' => $mode,
        'fixed_properties' => $fixed,
        'maximum_points' => $maximum,
    ]))->assertUnprocessable()->assertJsonValidationErrors('properties_mode');

    expect($e2->fresh()->getRawOriginal())->toBe($beforeEntry)
        ->and($e1->fresh()->teaching_entry_grading_part_id)->toBe($p1->id)
        ->and($p2->fresh()->grading_group_id)->toBe($gId);
})->with([
    'points to standard grades' => ['fixed', ['1', '2', '3', '4', '5'], null],
    'points to plus minus signs' => ['plus_minus', [], null],
    'points to custom fixed grades' => ['fixed', ['gut', 'mittel'], null],
]);

test('allows type changes on grouped entries when group stays or becomes homogeneous and on ungrouped entries', function () {
    $gId = '18b12f8d-a9a2-4c09-bca4-000000000811';
    $p1 = TeachingEntryGradingPart::factory()->create([
        'school_id' => $this->school->id, 'schoolyear_id' => $this->schoolyear->id,
        'user_id' => $this->teacher->id, 'teaching_entry_area_id' => $this->area->id, 'allowed_entry_types' => 'all',
    ]);
    $p2 = TeachingEntryGradingPart::factory()->create([
        'school_id' => $this->school->id, 'schoolyear_id' => $this->schoolyear->id,
        'user_id' => $this->teacher->id, 'teaching_entry_area_id' => $this->area->id, 'allowed_entry_types' => 'all',
    ]);
    $p3 = TeachingEntryGradingPart::factory()->create([
        'school_id' => $this->school->id, 'schoolyear_id' => $this->schoolyear->id,
        'user_id' => $this->teacher->id, 'teaching_entry_area_id' => $this->area->id, 'allowed_entry_types' => 'all',
    ]);
    $e1 = teachingEntryFor($this->teacher, $this->schoolyear, $this->area, [
        'teaching_entry_grading_part_id' => $p1->id, 'short_name' => 'G1', 'fixed_properties' => ['1', '2', '3', '4', '5'],
    ]);
    $e2 = teachingEntryFor($this->teacher, $this->schoolyear, $this->area, [
        'teaching_entry_grading_part_id' => $p2->id, 'short_name' => 'G2', 'fixed_properties' => ['1', '2', '3', '4', '5'],
    ]);
    $e3 = teachingEntryFor($this->teacher, $this->schoolyear, $this->area, [
        'teaching_entry_grading_part_id' => $p3->id, 'short_name' => 'U1', 'properties_mode' => 'points',
        'maximum_points' => 20, 'fixed_properties' => [],
    ]);

    $this->actingAs($this->teacher, 'sanctum')
        ->putJson("/api/admin/teaching/entry_areas/{$this->area->id}", [
            'name' => $this->area->name,
            'grading_part_groups' => [['id' => $gId, 'name' => 'Noten', 'part_ids' => [$p1->id, $p2->id]]],
        ])->assertOk();

    $this->putJson("/api/admin/teaching/entry_definitions/{$e2->id}", validEntryPayload($this->area, [
        'short_name' => 'G2', 'properties_mode' => 'fixed', 'fixed_properties' => ['gut', 'mittel'],
    ]))->assertOk()->assertJsonPath('data.fixed_properties', ['gut', 'mittel']);

    $this->putJson("/api/admin/teaching/entry_definitions/{$e3->id}", validEntryPayload($this->area, [
        'short_name' => 'U1', 'properties_mode' => 'plus', 'fixed_properties' => [],
    ]))->assertOk()->assertJsonPath('data.properties_mode', 'plus');

    $mId = '18b12f8d-a9a2-4c09-bca4-000000000812';
    $m1 = TeachingEntryGradingPart::factory()->create([
        'school_id' => $this->school->id, 'schoolyear_id' => $this->schoolyear->id,
        'user_id' => $this->teacher->id, 'teaching_entry_area_id' => $this->area->id,
        'allowed_entry_types' => 'all', 'grading_group_id' => $mId,
    ]);
    $m2 = TeachingEntryGradingPart::factory()->create([
        'school_id' => $this->school->id, 'schoolyear_id' => $this->schoolyear->id,
        'user_id' => $this->teacher->id, 'teaching_entry_area_id' => $this->area->id,
        'allowed_entry_types' => 'all', 'grading_group_id' => $mId,
    ]);
    $mixedPoints = teachingEntryFor($this->teacher, $this->schoolyear, $this->area, [
        'teaching_entry_grading_part_id' => $m1->id, 'short_name' => 'MP', 'properties_mode' => 'points',
        'maximum_points' => 20, 'fixed_properties' => [],
    ]);
    $mixedGrades = teachingEntryFor($this->teacher, $this->schoolyear, $this->area, [
        'teaching_entry_grading_part_id' => $m2->id, 'short_name' => 'MG', 'fixed_properties' => ['1', '2', '3', '4', '5'],
    ]);
    $this->area->update(['grading_part_groups' => [
        ['id' => $gId, 'name' => 'Noten', 'part_ids' => [$p1->id, $p2->id]],
        ['id' => $mId, 'name' => 'Gemischt', 'part_ids' => [$m1->id, $m2->id]],
    ]]);

    $mixedBefore = $mixedGrades->fresh()->getRawOriginal();
    $this->putJson("/api/admin/teaching/entry_definitions/{$mixedGrades->id}", validEntryPayload($this->area, [
        'short_name' => 'MG', 'properties_mode' => 'plus', 'fixed_properties' => [],
    ]))->assertUnprocessable()->assertJsonValidationErrors('properties_mode');
    expect($mixedGrades->fresh()->getRawOriginal())->toBe($mixedBefore);

    $this->putJson("/api/admin/teaching/entry_definitions/{$mixedPoints->id}", validEntryPayload($this->area, [
        'short_name' => 'MP', 'properties_mode' => 'fixed', 'fixed_properties' => ['1', '2', '3', '4', '5'],
    ]))->assertOk()->assertJsonPath('data.properties_mode', 'fixed');
    expect($mixedPoints->fresh()->properties_mode)->toBe('fixed');
});

test('ignores non grading entries in group types and allows category or area removal from groups', function () {
    $gId = '18b12f8d-a9a2-4c09-bca4-000000000821';
    $p1 = TeachingEntryGradingPart::factory()->create([
        'school_id' => $this->school->id, 'schoolyear_id' => $this->schoolyear->id,
        'user_id' => $this->teacher->id, 'teaching_entry_area_id' => $this->area->id, 'allowed_entry_types' => 'all',
    ]);
    $p2 = TeachingEntryGradingPart::factory()->create([
        'school_id' => $this->school->id, 'schoolyear_id' => $this->schoolyear->id,
        'user_id' => $this->teacher->id, 'teaching_entry_area_id' => $this->area->id, 'allowed_entry_types' => 'all',
    ]);
    $e1 = teachingEntryFor($this->teacher, $this->schoolyear, $this->area, [
        'teaching_entry_grading_part_id' => $p1->id, 'short_name' => 'PT1', 'properties_mode' => 'points',
        'maximum_points' => 20, 'fixed_properties' => [],
    ]);
    $nonGrading = teachingEntryFor($this->teacher, $this->schoolyear, $this->area, [
        'teaching_entry_grading_part_id' => $p1->id, 'short_name' => 'VG', 'category' => 'Weitere',
        'properties_mode' => 'fixed', 'fixed_properties' => ['+', '-'],
    ]);

    $this->actingAs($this->teacher, 'sanctum')
        ->putJson("/api/admin/teaching/entry_areas/{$this->area->id}", [
            'name' => $this->area->name,
            'grading_part_groups' => [['id' => $gId, 'name' => 'Punkte', 'part_ids' => [$p1->id, $p2->id]]],
        ])->assertOk();

    $freePoints = teachingEntryFor($this->teacher, $this->schoolyear, $this->area, [
        'short_name' => 'PT2', 'properties_mode' => 'points', 'maximum_points' => 20, 'fixed_properties' => [],
    ]);
    $freeGrades = teachingEntryFor($this->teacher, $this->schoolyear, $this->area, [
        'short_name' => 'FRG', 'fixed_properties' => ['1', '2', '3', '4', '5'],
    ]);
    $this->postJson("/api/admin/teaching/entry_grading_parts/{$p2->id}/entries", [
        'teaching_entry_definition_id' => $freePoints->id,
    ])->assertOk();
    $this->postJson("/api/admin/teaching/entry_grading_parts/{$p1->id}/entries", [
        'teaching_entry_definition_id' => $freeGrades->id,
    ])->assertUnprocessable()->assertJsonValidationErrors('teaching_entry_definition_id');

    $this->putJson("/api/admin/teaching/entry_definitions/{$nonGrading->id}", validEntryPayload($this->area, [
        'short_name' => 'VG', 'category' => 'Weitere', 'name' => 'Vermerk geändert',
    ]))->assertOk();
    expect($nonGrading->fresh()->name)->toBe('Vermerk geändert')
        ->and($nonGrading->fresh()->category)->toBe('Weitere')
        ->and($nonGrading->fresh()->teaching_entry_grading_part_id)->toBeNull();

    $this->putJson("/api/admin/teaching/entry_definitions/{$e1->id}", validEntryPayload($this->area, [
        'short_name' => 'PT1', 'category' => 'Weitere', 'properties_mode' => 'fixed', 'fixed_properties' => ['info'],
    ]))->assertOk()->assertJsonPath('data.teaching_entry_grading_part_id', null);
    expect($e1->fresh()->teaching_entry_grading_part_id)->toBeNull();
});
