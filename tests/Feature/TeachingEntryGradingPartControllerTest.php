<?php

use App\Http\Requests\Admin\Teaching\UpdateTeachingEntryGradingPartRequest;
use App\Models\Licence;
use App\Models\School;
use App\Models\SchoolTool;
use App\Models\Schoolyear;
use App\Models\TeachingEntryArea;
use App\Models\TeachingEntryDefinition;
use App\Models\TeachingEntryGradingPart;
use App\Models\User;
use App\Support\TeachingSignAdjustment;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Database\Schema\Grammars\SQLiteGrammar;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Fluent;
use Spatie\Permission\Models\Role;

test('saves adjustment decimals and drafts without invented defaults or unrelated changes', function () {
    $attributes = ['school_id' => $this->school->id, 'schoolyear_id' => $this->schoolyear->id, 'user_id' => $this->teacher->id, 'teaching_entry_area_id' => $this->area->id];
    $part = TeachingEntryGradingPart::factory()->create([...$attributes, 'points_assessment_mode' => 'sign_adjust']);
    TeachingEntryGradingPart::factory()->create($attributes);
    TeachingEntryDefinition::factory()->create([...$attributes, 'teaching_entry_grading_part_id' => $part->id, 'has_properties' => true, 'properties_mode' => 'plus_minus']);
    $url = "/api/admin/teaching/entry_grading_parts/{$part->id}";
    $this->actingAs($this->teacher, 'sanctum');
    $configuration = ['improvement_factor' => '0,25', 'max_improvement' => '1', 'deterioration_factor' => '0.5', 'max_deterioration' => '2'];
    $this->putJson($url, ['name' => $part->name, 'sign_adjustment' => $configuration])->assertOk()->assertJsonPath('data.sign_adjustment.improvement_factor', '0.25');
    expect($part->fresh()->sign_adjustment['max_deterioration'])->toBe('2');
    $this->putJson($url, ['name' => $part->name])->assertOk()->assertJsonPath('data.sign_adjustment.improvement_factor', '0.25');
    $this->putJson($url, ['name' => $part->name, 'sign_adjustment' => [...$configuration, 'max_improvement' => '-1']])->assertUnprocessable()->assertJsonValidationErrors('sign_adjustment.max_improvement');
    $this->putJson($url, ['name' => $part->name, 'sign_adjustment' => array_fill_keys(TeachingSignAdjustment::FIELDS, null)])->assertOk();
    expect($part->fresh()->sign_adjustment)->toEqual(array_fill_keys(TeachingSignAdjustment::FIELDS, null));
    $this->actingAs($this->otherTeacher, 'sanctum')->putJson($url, ['name' => $part->name, 'sign_adjustment' => $configuration])->assertForbidden();
});

test('point adjustment can only target a direct summed points part', function () {
    $attributes = ['school_id' => $this->school->id, 'schoolyear_id' => $this->schoolyear->id, 'user_id' => $this->teacher->id, 'teaching_entry_area_id' => $this->area->id];
    $part = TeachingEntryGradingPart::factory()->create($attributes);
    $target = TeachingEntryGradingPart::factory()->create([...$attributes, 'points_assessment_mode' => 'sum_percent']);
    TeachingEntryDefinition::factory()->create([...$attributes, 'teaching_entry_grading_part_id' => $part->id, 'has_properties' => true, 'properties_mode' => 'plus_minus']);
    $url = "/api/admin/teaching/entry_grading_parts/{$part->id}";
    $payload = ['name' => $part->name, 'points_assessment_mode' => 'sign_points', 'sign_adjustment' => ['improvement_factor' => '5', 'deterioration_factor' => '2,5']];
    $this->actingAs($this->teacher, 'sanctum')->putJson($url, $payload)->assertOk()->assertJsonPath('data.sign_adjustment.deterioration_factor', '2.5');
    $this->putJson("/api/admin/teaching/entry_grading_parts/{$target->id}", ['name' => $target->name, 'points_assessment_mode' => 'individual'])
        ->assertUnprocessable()->assertJsonValidationErrors('points_assessment_mode');
    $this->putJson($url, [...$payload, 'sign_adjustment' => ['improvement_factor' => '-1', 'deterioration_factor' => '5']])
        ->assertUnprocessable()->assertJsonValidationErrors('sign_adjustment.improvement_factor');
    $this->putJson($url, [...$payload, 'sign_adjustment' => ['mode' => 'percentage', 'value' => '2,5']])
        ->assertOk()->assertJsonPath('data.sign_adjustment.value', '2.5');
    $this->putJson($url, [...$payload, 'sign_adjustment' => ['mode' => 'unknown', 'value' => '2']])
        ->assertUnprocessable()->assertJsonValidationErrors('sign_adjustment.mode');
    $this->putJson($url, [...$payload, 'sign_adjustment' => ['mode' => 'fixed', 'value' => '-1']])
        ->assertUnprocessable()->assertJsonValidationErrors('sign_adjustment.value');
});

trait RefreshTeachingEntryGradingPartDatabase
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

uses(RefreshTeachingEntryGradingPartDatabase::class);

test('part cog persists occurrence configuration on the existing entry type', function (array $configuration) {
    $part = TeachingEntryGradingPart::factory()->create(['school_id' => $this->school->id, 'schoolyear_id' => $this->schoolyear->id, 'user_id' => $this->teacher->id, 'teaching_entry_area_id' => $this->area->id]);
    $entry = TeachingEntryDefinition::factory()->create(['school_id' => $this->school->id, 'schoolyear_id' => $this->schoolyear->id, 'user_id' => $this->teacher->id, 'teaching_entry_area_id' => $this->area->id, 'teaching_entry_grading_part_id' => $part->id, 'has_properties' => true, 'properties_mode' => 'fixed', 'fixed_properties' => ['1', '2', '3', '4', '5']]);
    $entry->update(['category' => 'Benotung']);
    $original = $entry->refresh()->getRawOriginal();
    $this->actingAs($this->teacher, 'sanctum')->putJson("/api/admin/teaching/entry_grading_parts/{$part->id}", ['name' => $part->name, 'points_assessment_mode' => 'grade_mean', 'entry_standard_grade_occurrences' => [['entry_definition_id' => $entry->id, 'configuration' => $configuration]]])
        ->assertOk()->assertJsonPath('entry_definitions.0.standard_grade_occurrences.mode', $configuration['mode']);
    expect($entry->fresh()->standard_grade_occurrences)->toBe($configuration);
    foreach (['name', 'short_name', 'fixed_properties', 'property_evaluations', 'teaching_entry_grading_part_id'] as $field) {
        expect($entry->fresh()->getRawOriginal($field))->toBe($original[$field]);
    }
    $this->getJson('/api/admin/teaching/entry_definitions')->assertJsonPath('data.0.standard_grade_occurrences.mode', $configuration['mode']);
    $this->putJson("/api/admin/teaching/entry_grading_parts/{$part->id}", ['name' => $part->name])->assertOk();
    expect($entry->fresh()->standard_grade_occurrences)->toBe($configuration);
})->with([[['mode' => 'single', 'count' => null]], [['mode' => 'fixed', 'count' => 2]], [['mode' => 'fixed', 'count' => 3]], [['mode' => 'unlimited', 'count' => null]]]);

test('part cog rejects invalid occurrence counts atomically', function (array $configuration) {
    $part = TeachingEntryGradingPart::factory()->create(['school_id' => $this->school->id, 'schoolyear_id' => $this->schoolyear->id, 'user_id' => $this->teacher->id, 'teaching_entry_area_id' => $this->area->id]);
    $entry = TeachingEntryDefinition::factory()->create(['school_id' => $this->school->id, 'schoolyear_id' => $this->schoolyear->id, 'user_id' => $this->teacher->id, 'teaching_entry_area_id' => $this->area->id, 'teaching_entry_grading_part_id' => $part->id, 'has_properties' => true, 'properties_mode' => 'fixed', 'fixed_properties' => ['1', '2', '3', '4', '5']]);
    $entry->update(['category' => 'Benotung']);
    $this->actingAs($this->teacher, 'sanctum')->putJson("/api/admin/teaching/entry_grading_parts/{$part->id}", ['name' => 'Geändert', 'entry_standard_grade_occurrences' => [['entry_definition_id' => $entry->id, 'configuration' => $configuration]]])->assertUnprocessable();
    expect($part->fresh()->name)->toBe($part->name)->and($entry->fresh()->standard_grade_occurrences)->toBeNull();
})->with([[['mode' => 'fixed', 'count' => 1]], [['mode' => 'fixed', 'count' => 2.5]], [['mode' => 'fixed']], [['mode' => 'single', 'count' => 2]]]);

test('part cog rejects occurrence IDs outside its ownership and assignment boundaries', function (string $boundary) {
    $part = TeachingEntryGradingPart::factory()->create(['school_id' => $this->school->id, 'schoolyear_id' => $this->schoolyear->id, 'user_id' => $this->teacher->id, 'teaching_entry_area_id' => $this->area->id]);
    $attributes = ['school_id' => $this->school->id, 'schoolyear_id' => $this->schoolyear->id, 'user_id' => $this->teacher->id, 'teaching_entry_area_id' => $this->area->id, 'teaching_entry_grading_part_id' => $part->id, 'has_properties' => true, 'properties_mode' => 'fixed', 'fixed_properties' => ['1', '2', '3', '4', '5']];
    $attributes['category'] = 'Benotung';
    TeachingEntryDefinition::factory()->create($attributes);
    $attributes[$boundary] = match ($boundary) {
        'user_id' => $this->otherTeacher->id, 'school_id' => School::factory()->create()->id,
        'schoolyear_id' => Schoolyear::factory()->create(['school_id' => $this->school->id])->id,
        'teaching_entry_area_id' => TeachingEntryArea::factory()->create(['school_id' => $this->school->id, 'schoolyear_id' => $this->schoolyear->id, 'user_id' => $this->teacher->id])->id,
        default => null,
    };
    $foreign = TeachingEntryDefinition::factory()->create($attributes);
    $this->actingAs($this->teacher, 'sanctum')->putJson("/api/admin/teaching/entry_grading_parts/{$part->id}", ['name' => $part->name, 'entry_standard_grade_occurrences' => [['entry_definition_id' => $foreign->id, 'configuration' => ['mode' => 'single', 'count' => null]]]])->assertUnprocessable();
    expect($foreign->fresh()->standard_grade_occurrences)->toBeNull();
})->with(['user_id', 'school_id', 'schoolyear_id', 'teaching_entry_area_id', 'teaching_entry_grading_part_id']);

test('persists equal or percentage weighting inside the existing occurrence configuration', function (array $mean, int $count) {
    $part = TeachingEntryGradingPart::factory()->create(['school_id' => $this->school->id, 'schoolyear_id' => $this->schoolyear->id, 'user_id' => $this->teacher->id, 'teaching_entry_area_id' => $this->area->id]);
    $entry = TeachingEntryDefinition::factory()->create(['category' => 'Benotung', 'school_id' => $this->school->id, 'schoolyear_id' => $this->schoolyear->id, 'user_id' => $this->teacher->id, 'teaching_entry_area_id' => $this->area->id, 'teaching_entry_grading_part_id' => $part->id, 'has_properties' => true, 'properties_mode' => 'fixed', 'fixed_properties' => ['1', '2', '3', '4', '5']]);
    $configuration = ['mode' => 'fixed', 'count' => $count, 'mean' => $mean];
    $this->actingAs($this->teacher, 'sanctum')->putJson("/api/admin/teaching/entry_grading_parts/{$part->id}", ['name' => $part->name, 'points_assessment_mode' => 'grade_mean', 'entry_standard_grade_occurrences' => [['entry_definition_id' => $entry->id, 'configuration' => $configuration]]])->assertOk()->assertJsonPath('entry_definitions.0.standard_grade_occurrences.mean.mode', $mean['mode']);
    expect($entry->fresh()->standard_grade_occurrences)->toEqual($configuration);
    $this->getJson('/api/admin/teaching/entry_definitions')->assertJsonPath('data.0.standard_grade_occurrences.mean.mode', $mean['mode']);
    $this->putJson("/api/admin/teaching/entry_grading_parts/{$part->id}", ['name' => $part->name, 'points_assessment_mode' => 'grade_each'])->assertOk();
    expect($entry->fresh()->standard_grade_occurrences)->toEqual($configuration);
})->with([[['mode' => 'equal'], 2], [['mode' => 'equal', 'weights' => [70, 30]], 2], [['mode' => 'weighted', 'weights' => [70, 30]], 2], [['mode' => 'weighted', 'weights' => [0, 100]], 2], [['mode' => 'weighted', 'weights' => [33.333, 33.333, 33.334]], 3]]);

test('validates percentage sum slot count and finite bounds on the server', function (array $configuration) {
    $part = TeachingEntryGradingPart::factory()->create(['school_id' => $this->school->id, 'schoolyear_id' => $this->schoolyear->id, 'user_id' => $this->teacher->id, 'teaching_entry_area_id' => $this->area->id]);
    $entry = TeachingEntryDefinition::factory()->create(['category' => 'Benotung', 'school_id' => $this->school->id, 'schoolyear_id' => $this->schoolyear->id, 'user_id' => $this->teacher->id, 'teaching_entry_area_id' => $this->area->id, 'teaching_entry_grading_part_id' => $part->id, 'has_properties' => true, 'properties_mode' => 'fixed', 'fixed_properties' => ['1', '2', '3', '4', '5']]);
    $this->actingAs($this->teacher, 'sanctum')->putJson("/api/admin/teaching/entry_grading_parts/{$part->id}", ['name' => 'Geändert', 'points_assessment_mode' => 'grade_mean', 'entry_standard_grade_occurrences' => [['entry_definition_id' => $entry->id, 'configuration' => $configuration]]])->assertUnprocessable();
    expect($entry->fresh()->standard_grade_occurrences)->toBeNull()->and($part->fresh()->name)->toBe($part->name);
})->with([
    [['mode' => 'fixed', 'count' => 2, 'mean' => ['mode' => 'weighted', 'weights' => [70, 29]]]],
    [['mode' => 'fixed', 'count' => 2, 'mean' => ['mode' => 'weighted', 'weights' => [70, 31]]]],
    [['mode' => 'fixed', 'count' => 2, 'mean' => ['mode' => 'weighted', 'weights' => [100]]]],
    [['mode' => 'fixed', 'count' => 2, 'mean' => ['mode' => 'weighted', 'weights' => [-1, 101]]]],
    [['mode' => 'fixed', 'count' => 2, 'mean' => ['mode' => 'weighted', 'weights' => ['Infinity', 0]]]],
    [['mode' => 'fixed', 'count' => 2, 'mean' => ['mode' => 'weighted', 'weights' => [null, 100]]]],
    [['mode' => 'fixed', 'count' => 2, 'mean' => ['mode' => 'weighted', 'weights' => [0.0001, 99.9999]]]],
    [['mode' => 'single', 'count' => null, 'mean' => ['mode' => 'equal']]],
    [['mode' => 'unlimited', 'count' => null, 'mean' => ['mode' => 'equal']]],
]);

test('stores individual points weighting selection and preserves inactive choices', function () {
    $this->actingAs($this->teacher, 'sanctum');
    $id = $this->postJson('/api/admin/teaching/entry_grading_parts', [
        'teaching_entry_area_id' => $this->area->id, 'name' => 'Punkte', 'allowed_entry_types' => 'points',
    ])->assertCreated()->assertJsonPath('data.individual_points_weighting_mode', 'weighted')->json('data.id');
    $url = "/api/admin/teaching/entry_grading_parts/{$id}";
    $this->putJson($url, ['name' => 'Punkte', 'individual_points_weighting_mode' => 'points'])->assertOk()->assertJsonPath('data.individual_points_weighting_mode', 'points');
    $this->putJson($url, ['name' => 'Punkte', 'points_assessment_mode' => 'overall'])->assertOk()->assertJsonPath('data.individual_points_weighting_mode', 'points');
    $this->putJson($url, ['name' => 'Punkte', 'allowed_entry_types' => 'all'])->assertOk()->assertJsonPath('data.individual_points_weighting_mode', 'points');
    $this->putJson($url, ['name' => 'Punkte', 'allowed_entry_types' => 'points', 'points_assessment_mode' => 'individual'])->assertOk()->assertJsonPath('data.individual_points_weighting_mode', 'points');
});

test('validates individual points weighting selection on create and update', function (string $types, string $assessment, mixed $weighting, bool $valid) {
    $this->actingAs($this->teacher, 'sanctum');
    $payload = ['teaching_entry_area_id' => $this->area->id, 'name' => 'Punkte', 'allowed_entry_types' => $types,
        'points_assessment_mode' => $assessment, 'individual_points_weighting_mode' => $weighting];
    $response = $this->postJson('/api/admin/teaching/entry_grading_parts', $payload);
    if ($valid) {
        $response->assertCreated()->assertJsonPath('data.individual_points_weighting_mode', $weighting);
    } else {
        $response->assertUnprocessable()->assertJsonValidationErrors('individual_points_weighting_mode');
    }
    $part = TeachingEntryGradingPart::factory()->create([
        'school_id' => $this->school->id, 'schoolyear_id' => $this->schoolyear->id,
        'user_id' => $this->teacher->id, 'teaching_entry_area_id' => $this->area->id,
    ]);
    $response = $this->putJson("/api/admin/teaching/entry_grading_parts/{$part->id}", [...$payload, 'name' => 'Weitere Punkte']);
    if ($valid) {
        $response->assertOk()->assertJsonPath('data.individual_points_weighting_mode', $weighting);
    } else {
        $response->assertUnprocessable()->assertJsonValidationErrors('individual_points_weighting_mode');
    }
})->with([
    ['points', 'individual', 'points', true], ['points', 'individual', 'weighted', true],
    ['points', 'overall', 'points', false], ['all', 'individual', 'weighted', false],
    ['points', 'individual', 'invalid', false], ['points', 'individual', null, false],
]);

test('configures overall point boundaries against assigned maximum and preserves inactive values', function () {
    $part = TeachingEntryGradingPart::factory()->create([
        'school_id' => $this->school->id, 'schoolyear_id' => $this->schoolyear->id,
        'user_id' => $this->teacher->id, 'teaching_entry_area_id' => $this->area->id, 'allowed_entry_types' => 'points',
    ]);
    foreach ([10.5, 9.5] as $maximum) {
        TeachingEntryDefinition::factory()->create([
            'school_id' => $this->school->id, 'schoolyear_id' => $this->schoolyear->id,
            'user_id' => $this->teacher->id, 'teaching_entry_area_id' => $this->area->id,
            'teaching_entry_grading_part_id' => $part->id, 'properties_mode' => 'points', 'maximum_points' => $maximum,
        ]);
    }
    $this->actingAs($this->teacher, 'sanctum');
    $url = "/api/admin/teaching/entry_grading_parts/{$part->id}";
    $this->putJson($url, ['name' => $part->name, 'points_assessment_mode' => 'overall'])
        ->assertUnprocessable()->assertJsonValidationErrors('overall_points_grade_thresholds');
    $boundaries = [1 => 17.5, 2 => 15, 3 => 12.5, 4 => 10];
    $this->putJson($url, ['name' => $part->name, 'points_assessment_mode' => 'overall', 'overall_points_grade_thresholds' => $boundaries])
        ->assertOk()->assertJsonPath('data.overall_maximum_points', 20)->assertJsonPath('data.overall_points_grade_thresholds.1', 17.5);
    $this->putJson($url, ['name' => $part->name, 'points_assessment_mode' => 'individual'])->assertOk()->assertJsonPath('data.overall_points_grade_thresholds.1', 17.5);
    $this->putJson($url, ['name' => $part->name, 'points_assessment_mode' => 'overall'])->assertOk();
    $this->putJson($url, ['name' => $part->name, 'allowed_entry_types' => 'all'])->assertOk()->assertJsonPath('data.overall_points_grade_thresholds', null);
});

test('invalidates overall boundaries after assigned maximum shrinks or an entry is removed', function (string $change) {
    $part = TeachingEntryGradingPart::factory()->create([
        'school_id' => $this->school->id, 'schoolyear_id' => $this->schoolyear->id,
        'user_id' => $this->teacher->id, 'teaching_entry_area_id' => $this->area->id, 'allowed_entry_types' => 'points',
    ]);
    $entry = TeachingEntryDefinition::factory()->create([
        'school_id' => $this->school->id, 'schoolyear_id' => $this->schoolyear->id,
        'user_id' => $this->teacher->id, 'teaching_entry_area_id' => $this->area->id,
        'teaching_entry_grading_part_id' => $part->id, 'properties_mode' => 'points', 'maximum_points' => 20,
    ]);
    $part->update(['overall_points_grade_thresholds' => [1 => 17.5, 2 => 15, 3 => 12.5, 4 => 10]]);
    if ($change === 'delete') {
        $entry->delete();
    } elseif ($change === 'detach') {
        $this->actingAs($this->teacher, 'sanctum')->deleteJson("/api/admin/teaching/entry_grading_parts/{$part->id}/entries/{$entry->id}")->assertNoContent();
    } else {
        $entry->update(['maximum_points' => 15]);
    }
    expect($part->fresh()->overall_points_grade_thresholds)->toBeNull();
})->with(['delete', 'detach', 'reduce']);

test('rejects invalid overall point boundaries', function (mixed $boundaries) {
    $part = TeachingEntryGradingPart::factory()->create([
        'school_id' => $this->school->id, 'schoolyear_id' => $this->schoolyear->id,
        'user_id' => $this->teacher->id, 'teaching_entry_area_id' => $this->area->id, 'allowed_entry_types' => 'points',
    ]);
    TeachingEntryDefinition::factory()->create([
        'school_id' => $this->school->id, 'schoolyear_id' => $this->schoolyear->id,
        'user_id' => $this->teacher->id, 'teaching_entry_area_id' => $this->area->id,
        'teaching_entry_grading_part_id' => $part->id, 'properties_mode' => 'points', 'maximum_points' => 20,
    ]);
    $this->actingAs($this->teacher, 'sanctum')->putJson("/api/admin/teaching/entry_grading_parts/{$part->id}", [
        'name' => $part->name, 'points_assessment_mode' => 'overall', 'overall_points_grade_thresholds' => $boundaries,
    ])->assertUnprocessable();
})->with([[null], [[1 => 18, 2 => 15, 3 => 12]], [[1 => 21, 2 => 15, 3 => 12, 4 => 10]], [[1 => 18, 2 => 18, 3 => 12, 4 => 10]], [[1 => 18, 2 => 15, 3 => 12, 4 => -1]], [[1 => '1e999', 2 => 15, 3 => 12, 4 => 10]]]);

test('persists points assessment selection preserving omitted settings and resetting unrestricted parts', function () {
    $this->actingAs($this->teacher, 'sanctum');
    $id = $this->postJson('/api/admin/teaching/entry_grading_parts', [
        'teaching_entry_area_id' => $this->area->id, 'name' => 'Punkte', 'allowed_entry_types' => 'points',
    ])->assertCreated()->assertJsonPath('data.points_assessment_mode', 'individual')->json('data.id');
    $url = "/api/admin/teaching/entry_grading_parts/{$id}";
    $this->putJson($url, ['name' => 'Punkte', 'points_assessment_mode' => 'overall'])->assertOk()->assertJsonPath('data.points_assessment_mode', 'overall');
    $this->putJson($url, ['name' => 'Punkte', 'weight' => 2])->assertOk()->assertJsonPath('data.points_assessment_mode', 'overall');
    expect(TeachingEntryGradingPart::findOrFail($id)->points_assessment_mode)->toBe('overall');
    $this->putJson($url, ['name' => 'Punkte', 'allowed_entry_types' => 'all'])->assertOk()->assertJsonPath('data.points_assessment_mode', 'individual');
    expect(TeachingEntryGradingPart::findOrFail($id)->points_assessment_mode)->toBe('individual');
});

test('validates points assessment selection on create and update', function (string $types, mixed $mode, bool $valid) {
    $this->actingAs($this->teacher, 'sanctum');
    $payload = ['teaching_entry_area_id' => $this->area->id, 'name' => 'Punkte', 'allowed_entry_types' => $types, 'points_assessment_mode' => $mode];
    $response = $this->postJson('/api/admin/teaching/entry_grading_parts', $payload);
    if ($valid) {
        $response->assertCreated()->assertJsonPath('data.points_assessment_mode', $mode);
    } else {
        $response->assertUnprocessable()->assertJsonValidationErrors('points_assessment_mode');
    }
    $part = TeachingEntryGradingPart::factory()->create([
        'school_id' => $this->school->id, 'schoolyear_id' => $this->schoolyear->id,
        'user_id' => $this->teacher->id, 'teaching_entry_area_id' => $this->area->id,
    ]);
    $response = $this->putJson("/api/admin/teaching/entry_grading_parts/{$part->id}", [...$payload, 'name' => 'Weitere Punkte']);
    if ($valid) {
        $response->assertOk()->assertJsonPath('data.points_assessment_mode', $mode);
    } else {
        $response->assertUnprocessable()->assertJsonValidationErrors('points_assessment_mode');
    }
})->with([['points', 'overall', true], ['points', 'individual', true], ['all', 'individual', true], ['all', 'overall', false], ['points', 'invalid', false], ['points', null, false], ['all', 'plus_minus', true], ['points', 'plus_minus', true], ['non_points', 'plus_minus', true]]);

test('blocks the point sum for exclusively assigned plus minus types without changing assignments', function (string $mode, array $properties) {
    $part = TeachingEntryGradingPart::factory()->create(['school_id' => $this->school->id, 'schoolyear_id' => $this->schoolyear->id,
        'user_id' => $this->teacher->id, 'teaching_entry_area_id' => $this->area->id]);
    $entry = TeachingEntryDefinition::factory()->create(['school_id' => $this->school->id, 'schoolyear_id' => $this->schoolyear->id,
        'user_id' => $this->teacher->id, 'teaching_entry_area_id' => $this->area->id, 'teaching_entry_grading_part_id' => $part->id,
        'properties_mode' => $mode, 'fixed_properties' => $properties, 'category' => 'Benotung']);
    $this->actingAs($this->teacher, 'sanctum')->putJson("/api/admin/teaching/entry_grading_parts/{$part->id}", ['name' => $part->name, 'points_assessment_mode' => 'sum_percent'])
        ->assertUnprocessable()->assertJsonValidationErrors('points_assessment_mode');
    $this->putJson("/api/admin/teaching/entry_grading_parts/{$part->id}", ['name' => $part->name, 'points_assessment_mode' => 'plus_minus'])
        ->assertOk()->assertJsonPath('data.points_assessment_mode', 'plus_minus');
    $this->putJson("/api/admin/teaching/entry_grading_parts/{$part->id}", ['name' => $part->name, 'allowed_entry_types' => 'non_points'])
        ->assertOk()->assertJsonPath('data.points_assessment_mode', 'plus_minus');
    expect($entry->fresh()->teaching_entry_grading_part_id)->toBe($part->id);
    $point = TeachingEntryDefinition::factory()->create(['school_id' => $this->school->id, 'schoolyear_id' => $this->schoolyear->id,
        'user_id' => $this->teacher->id, 'teaching_entry_area_id' => $this->area->id, 'properties_mode' => 'points', 'category' => 'Benotung']);
    $this->postJson("/api/admin/teaching/entry_grading_parts/{$part->id}/entries", ['teaching_entry_definition_id' => $point->id])
        ->assertUnprocessable()->assertJsonValidationErrors('teaching_entry_definition_id');
})->with([['plus_minus', []], ['plus', []], ['free', ['+', '++', '---', '−−']], ['fixed', ['++++', '-']], ['free', ['+', '0']], ['free', ['+', '-', '0', '~']], ['fixed', ['~', '0']]]);

test('enforces single and paired entry type groups on assignments', function (string $groups, string $mode, array $properties, bool $allowed) {
    $part = TeachingEntryGradingPart::factory()->create(['school_id' => $this->school->id, 'schoolyear_id' => $this->schoolyear->id,
        'user_id' => $this->teacher->id, 'teaching_entry_area_id' => $this->area->id]);
    $this->actingAs($this->teacher, 'sanctum')->putJson("/api/admin/teaching/entry_grading_parts/{$part->id}", ['name' => $part->name, 'allowed_entry_types' => $groups])
        ->assertOk()->assertJsonPath('data.allowed_entry_types', $groups);
    $entry = TeachingEntryDefinition::factory()->create(['school_id' => $this->school->id, 'schoolyear_id' => $this->schoolyear->id,
        'user_id' => $this->teacher->id, 'teaching_entry_area_id' => $this->area->id,
        'properties_mode' => $mode, 'fixed_properties' => $properties, 'category' => 'Benotung']);
    $response = $this->postJson("/api/admin/teaching/entry_grading_parts/{$part->id}/entries", ['teaching_entry_definition_id' => $entry->id]);
    if ($allowed) {
        $response->assertOk();
    } else {
        $response->assertUnprocessable()->assertJsonValidationErrors('teaching_entry_definition_id');
        expect($entry->fresh()->teaching_entry_grading_part_id)->toBeNull();
    }
})->with([
    ['signs', 'free', ['+', '++', '−−'], true], ['signs', 'fixed', ['+', '0'], true], ['signs', 'free', ['0'], false],
    ['signs', 'points', [], false], ['grades', 'fixed', ['1', '2', '3', '4', '5'], true],
    ['grades', 'free', ['+', '-'], false], ['signs_pts', 'points', [], true],
    ['signs_pts', 'fixed', ['1', '2', '3', '4', '5'], false], ['signs_note', 'free', ['+', '-'], true],
    ['signs_note', 'points', [], false], ['pts_notes', 'free', ['+', 'F'], true], ['pts_notes', 'plus_minus', [], false],
]);

test('rejects plus minus calculation only for actual pure point assignments', function (array $modes, bool $purePoints) {
    $part = TeachingEntryGradingPart::factory()->create(['school_id' => $this->school->id, 'schoolyear_id' => $this->schoolyear->id,
        'user_id' => $this->teacher->id, 'teaching_entry_area_id' => $this->area->id]);
    foreach ($modes as $mode) {
        TeachingEntryDefinition::factory()->create(['school_id' => $this->school->id, 'schoolyear_id' => $this->schoolyear->id,
            'user_id' => $this->teacher->id, 'teaching_entry_area_id' => $this->area->id,
            'teaching_entry_grading_part_id' => $part->id, 'properties_mode' => $mode, 'category' => 'Benotung']);
    }
    $this->actingAs($this->teacher, 'sanctum');
    $url = "/api/admin/teaching/entry_grading_parts/{$part->id}";
    $response = $this->putJson($url, ['name' => $part->name, 'points_assessment_mode' => 'plus_minus']);
    if ($purePoints) {
        $response->assertUnprocessable()->assertJsonValidationErrors('points_assessment_mode');
        expect($part->fresh()->points_assessment_mode)->toBe('individual');
    } else {
        $response->assertOk()->assertJsonPath('data.points_assessment_mode', 'plus_minus');
    }
    $this->putJson($url, ['name' => $part->name, 'points_assessment_mode' => 'sum_percent'])
        ->assertOk()->assertJsonPath('data.points_assessment_mode', 'sum_percent');
    expect($part->entryDefinitions()->count())->toBe(count($modes));
})->with([[['points'], true], [['points', 'points'], true], [['points', 'plus_minus'], false], [[], false], [['fixed'], false]]);

test('persists either pending standard grade method without applying point or sign methods', function (string $method) {
    $part = TeachingEntryGradingPart::factory()->create(['school_id' => $this->school->id, 'schoolyear_id' => $this->schoolyear->id,
        'user_id' => $this->teacher->id, 'teaching_entry_area_id' => $this->area->id]);
    $entry = TeachingEntryDefinition::factory()->create(['school_id' => $this->school->id, 'schoolyear_id' => $this->schoolyear->id,
        'user_id' => $this->teacher->id, 'teaching_entry_area_id' => $this->area->id, 'teaching_entry_grading_part_id' => $part->id,
        'category' => 'Benotung', 'has_properties' => true, 'properties_mode' => 'fixed', 'fixed_properties' => ['5', '3', '1', '2', '4']]);
    $url = "/api/admin/teaching/entry_grading_parts/{$part->id}";
    $this->actingAs($this->teacher, 'sanctum')->putJson($url, ['name' => $part->name, 'points_assessment_mode' => $method])
        ->assertOk()->assertJsonPath('data.points_assessment_mode', $method);
    $this->putJson($url, ['name' => 'Prüfungen', 'allowed_entry_types' => 'grades'])
        ->assertOk()->assertJsonPath('data.points_assessment_mode', $method);
    foreach (['sum_percent', 'plus_minus'] as $unavailable) {
        $this->putJson($url, ['name' => 'Prüfungen', 'points_assessment_mode' => $unavailable])
            ->assertUnprocessable()->assertJsonValidationErrors('points_assessment_mode');
    }
    expect($part->fresh()->points_assessment_mode)->toBe($method)
        ->and($entry->fresh()->teaching_entry_grading_part_id)->toBe($part->id);
})->with(['grade_each', 'grade_mean']);

test('rejects standard grade methods for empty or non standard type assignments', function (?string $mode, array $properties) {
    $part = TeachingEntryGradingPart::factory()->create(['school_id' => $this->school->id, 'schoolyear_id' => $this->schoolyear->id,
        'user_id' => $this->teacher->id, 'teaching_entry_area_id' => $this->area->id]);
    if ($mode !== null) {
        TeachingEntryDefinition::factory()->create(['school_id' => $this->school->id, 'schoolyear_id' => $this->schoolyear->id,
            'user_id' => $this->teacher->id, 'teaching_entry_area_id' => $this->area->id, 'teaching_entry_grading_part_id' => $part->id,
            'category' => 'Benotung', 'has_properties' => true, 'properties_mode' => $mode, 'fixed_properties' => $properties]);
    }
    foreach (['grade_each', 'grade_mean'] as $method) {
        $this->actingAs($this->teacher, 'sanctum')->putJson("/api/admin/teaching/entry_grading_parts/{$part->id}", ['name' => $part->name, 'points_assessment_mode' => $method])
            ->assertUnprocessable()->assertJsonValidationErrors('points_assessment_mode');
    }
})->with([[null, []], ['points', []], ['plus_minus', []], ['free', ['1', '2', '3', '4', '5']], ['fixed', ['1', '2', '3', '4', '5', 'NB']]]);

test('persists alternative sign purposes without changing the assigned types', function (string $method) {
    TeachingEntryGradingPart::factory()->create(['school_id' => $this->school->id, 'schoolyear_id' => $this->schoolyear->id,
        'user_id' => $this->teacher->id, 'teaching_entry_area_id' => $this->area->id]);
    $part = TeachingEntryGradingPart::factory()->create(['school_id' => $this->school->id, 'schoolyear_id' => $this->schoolyear->id,
        'user_id' => $this->teacher->id, 'teaching_entry_area_id' => $this->area->id, 'points_assessment_mode' => 'plus_minus']);
    $entry = TeachingEntryDefinition::factory()->create(['school_id' => $this->school->id, 'schoolyear_id' => $this->schoolyear->id,
        'user_id' => $this->teacher->id, 'teaching_entry_area_id' => $this->area->id, 'teaching_entry_grading_part_id' => $part->id,
        'category' => 'Benotung', 'has_properties' => true, 'properties_mode' => 'free', 'fixed_properties' => ['+', '0']]);
    $url = "/api/admin/teaching/entry_grading_parts/{$part->id}";
    $this->actingAs($this->teacher, 'sanctum')->putJson($url, ['name' => $part->name, 'points_assessment_mode' => $method])
        ->assertOk()->assertJsonPath('data.points_assessment_mode', $method);
    $this->putJson($url, ['name' => 'Mitarbeit', 'allowed_entry_types' => 'non_points'])
        ->assertOk()->assertJsonPath('data.points_assessment_mode', $method);
    expect($entry->fresh()->teaching_entry_grading_part_id)->toBe($part->id)
        ->and($part->fresh()->points_assessment_mode)->toBe($method);
})->with(['sign_grade', 'sign_adjust']);

test('persists sign thresholds per part without altering point configuration or other parts', function () {
    $part = TeachingEntryGradingPart::factory()->create(['school_id' => $this->school->id, 'schoolyear_id' => $this->schoolyear->id,
        'user_id' => $this->teacher->id, 'teaching_entry_area_id' => $this->area->id]);
    $other = TeachingEntryGradingPart::factory()->create(['school_id' => $this->school->id, 'schoolyear_id' => $this->schoolyear->id,
        'user_id' => $this->teacher->id, 'teaching_entry_area_id' => $this->area->id]);
    TeachingEntryDefinition::factory()->create(['school_id' => $this->school->id, 'schoolyear_id' => $this->schoolyear->id,
        'user_id' => $this->teacher->id, 'teaching_entry_area_id' => $this->area->id, 'teaching_entry_grading_part_id' => $part->id,
        'category' => 'Benotung', 'has_properties' => true, 'properties_mode' => 'plus_minus']);
    $this->actingAs($this->teacher, 'sanctum')->putJson("/api/admin/teaching/entry_grading_parts/{$part->id}",
        ['name' => $part->name, 'points_assessment_mode' => 'sign_grade', 'sign_grade_thresholds' => [4 => -2, 3 => 0, 2 => 2, 1 => 4]])
        ->assertOk()->assertJsonPath('data.sign_grade_thresholds.4', -2);
    expect($part->fresh()->sign_grade_thresholds)->toBe([1 => 4, 2 => 2, 3 => 0, 4 => -2])
        ->and($other->fresh()->sign_grade_thresholds)->toBeNull()->and($part->fresh()->overall_points_grade_thresholds)->toBeNull();
});

test('rejects invalid sign threshold ordering and values', function (array $thresholds) {
    $validator = Validator::make(['sign_grade_thresholds' => $thresholds],
        UpdateTeachingEntryGradingPartRequest::signThresholdRules(true));
    expect($validator->fails())->toBeTrue();
})->with([[[4 => 0, 3 => 0, 2 => 2, 1 => 3]], [[4 => 1, 3 => 0, 2 => 2, 1 => 3]],
    [[4 => 0, 3 => 1, 2 => 2, 1 => 2]], [[4 => 0.5, 3 => 1, 2 => 2, 1 => 3]],
    [[4 => 'NaN', 3 => 1, 2 => 2, 1 => 3]], [[4 => -INF, 3 => 1, 2 => 2, 1 => 3]],
    [[4 => 0, 3 => 1, 2 => 2]], [[4 => 0, 3 => 1, 2 => 2, 1 => 3, 5 => -1]]]);

test('rejects sign purposes outside actual pure sign assignments', function (array $modes) {
    $part = TeachingEntryGradingPart::factory()->create(['school_id' => $this->school->id, 'schoolyear_id' => $this->schoolyear->id,
        'user_id' => $this->teacher->id, 'teaching_entry_area_id' => $this->area->id]);
    foreach ($modes as $mode) {
        TeachingEntryDefinition::factory()->create(['school_id' => $this->school->id, 'schoolyear_id' => $this->schoolyear->id,
            'user_id' => $this->teacher->id, 'teaching_entry_area_id' => $this->area->id, 'teaching_entry_grading_part_id' => $part->id,
            'category' => 'Benotung', 'has_properties' => true, 'properties_mode' => $mode,
            'fixed_properties' => $mode === 'fixed' ? ['1', '2', '3', '4', '5'] : []]);
    }
    foreach (['sign_grade', 'sign_adjust'] as $method) {
        $this->actingAs($this->teacher, 'sanctum')->putJson("/api/admin/teaching/entry_grading_parts/{$part->id}", ['name' => $part->name, 'points_assessment_mode' => $method])
            ->assertUnprocessable()->assertJsonValidationErrors('points_assessment_mode');
    }
})->with([[[]], [['points']], [['fixed']], [['plus_minus', 'points']]]);

test('does not remove assigned point types when restricting a part to non point types', function () {
    $part = TeachingEntryGradingPart::factory()->create(['school_id' => $this->school->id, 'schoolyear_id' => $this->schoolyear->id,
        'user_id' => $this->teacher->id, 'teaching_entry_area_id' => $this->area->id, 'points_assessment_mode' => 'plus_minus']);
    $entry = TeachingEntryDefinition::factory()->create(['school_id' => $this->school->id, 'schoolyear_id' => $this->schoolyear->id,
        'user_id' => $this->teacher->id, 'teaching_entry_area_id' => $this->area->id, 'teaching_entry_grading_part_id' => $part->id,
        'properties_mode' => 'points', 'category' => 'Benotung']);
    $this->actingAs($this->teacher, 'sanctum')->putJson("/api/admin/teaching/entry_grading_parts/{$part->id}", ['name' => $part->name, 'allowed_entry_types' => 'non_points'])
        ->assertUnprocessable()->assertJsonValidationErrors('allowed_entry_types');
    expect($part->fresh()->allowed_entry_types)->toBe('all')->and($entry->fresh()->teaching_entry_grading_part_id)->toBe($part->id);
});

test('saves point summation only for the edited part without replacing stored thresholds or other settings', function () {
    $part = TeachingEntryGradingPart::factory()->create([
        'school_id' => $this->school->id, 'schoolyear_id' => $this->schoolyear->id, 'user_id' => $this->teacher->id,
        'teaching_entry_area_id' => $this->area->id, 'allowed_entry_types' => 'points', 'points_assessment_mode' => 'overall',
        'weight' => 3, 'is_required' => true, 'overall_points_grade_thresholds' => [1 => 4, 2 => 3, 3 => 2, 4 => 1],
    ]);
    $other = TeachingEntryGradingPart::factory()->create([
        'school_id' => $this->school->id, 'schoolyear_id' => $this->schoolyear->id, 'user_id' => $this->teacher->id,
        'teaching_entry_area_id' => $this->area->id, 'allowed_entry_types' => 'points', 'points_assessment_mode' => 'individual',
    ]);
    $this->actingAs($this->teacher, 'sanctum')->putJson("/api/admin/teaching/entry_grading_parts/{$part->id}", [
        'name' => $part->name, 'points_assessment_mode' => 'sum_percent',
    ])->assertOk()->assertJsonPath('data.points_assessment_mode', 'sum_percent');

    expect($part->fresh()->weight)->toBe('3.000')->and($part->fresh()->is_required)->toBeTrue()
        ->and($part->fresh()->overall_points_grade_thresholds)->toBe([1 => 4, 2 => 3, 3 => 2, 4 => 1])
        ->and($other->fresh()->points_assessment_mode)->toBe('individual');

    $this->putJson("/api/admin/teaching/entry_grading_parts/{$part->id}", [
        'name' => $part->name, 'allowed_entry_types' => 'all',
    ])->assertOk()->assertJsonPath('data.points_assessment_mode', 'sum_percent');
    expect($part->fresh()->points_assessment_mode)->toBe('sum_percent');
});

test('persists allowed entry types and enforces assignment restrictions', function (string $mode, bool $allowed) {
    $this->actingAs($this->teacher, 'sanctum');
    $id = $this->postJson('/api/admin/teaching/entry_grading_parts', [
        'teaching_entry_area_id' => $this->area->id, 'name' => 'Punkte', 'allowed_entry_types' => 'points',
    ])->assertCreated()->assertJsonPath('data.allowed_entry_types', 'points')->json('data.id');
    $entry = TeachingEntryDefinition::factory()->create([
        'school_id' => $this->school->id, 'schoolyear_id' => $this->schoolyear->id,
        'user_id' => $this->teacher->id, 'teaching_entry_area_id' => $this->area->id,
        'category' => 'Benotung', 'has_properties' => true, 'properties_mode' => $mode,
    ]);
    $response = $this->postJson("/api/admin/teaching/entry_grading_parts/{$id}/entries", ['teaching_entry_definition_id' => $entry->id]);
    if ($allowed) {
        $response->assertSuccessful();
        expect($entry->fresh()->teaching_entry_grading_part_id)->toBe($id);
    } else {
        $response->assertUnprocessable()->assertJsonValidationErrors('teaching_entry_definition_id');
        expect($entry->fresh()->teaching_entry_grading_part_id)->toBeNull();
    }
    $this->putJson("/api/admin/teaching/entry_grading_parts/{$id}", ['name' => 'Punkte neu'])
        ->assertOk()->assertJsonPath('data.allowed_entry_types', 'points');
})->with([['points', true], ['fixed', false], ['free', false], ['plus', false], ['plus_minus', false]]);

test('rejects restricting an occupied incompatible grading part without detaching entries', function () {
    $part = TeachingEntryGradingPart::factory()->create([
        'school_id' => $this->school->id, 'schoolyear_id' => $this->schoolyear->id,
        'user_id' => $this->teacher->id, 'teaching_entry_area_id' => $this->area->id,
    ]);
    $entry = TeachingEntryDefinition::factory()->create([
        'school_id' => $this->school->id, 'schoolyear_id' => $this->schoolyear->id,
        'user_id' => $this->teacher->id, 'teaching_entry_area_id' => $this->area->id,
        'teaching_entry_grading_part_id' => $part->id, 'properties_mode' => 'free',
    ]);
    $this->actingAs($this->teacher, 'sanctum')->putJson("/api/admin/teaching/entry_grading_parts/{$part->id}", ['name' => $part->name, 'allowed_entry_types' => 'points'])
        ->assertUnprocessable()->assertJsonValidationErrors('allowed_entry_types');
    expect($part->fresh()->allowed_entry_types)->toBe('all')->and($entry->fresh()->teaching_entry_grading_part_id)->toBe($part->id);
    $entry->update(['properties_mode' => 'points']);
    $this->putJson("/api/admin/teaching/entry_grading_parts/{$part->id}", ['name' => $part->name, 'allowed_entry_types' => 'points'])->assertOk();
});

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
    $this->teacher = User::factory()->create([
        'school_id' => $this->school->id,
        'schoolyear_id' => $this->schoolyear->id,
    ]);
    $this->teacher->assignRole('teacher');
    $this->otherTeacher = User::factory()->create([
        'school_id' => $this->school->id,
        'schoolyear_id' => $this->schoolyear->id,
    ]);
    $this->otherTeacher->assignRole('teacher');
    $this->area = TeachingEntryArea::factory()->create([
        'school_id' => $this->school->id,
        'schoolyear_id' => $this->schoolyear->id,
        'user_id' => $this->teacher->id,
        'name' => 'Unterstufe',
    ]);
});

test('grading parts require authentication and a teaching role', function () {
    $this->getJson('/api/admin/teaching/entry_grading_parts')->assertUnauthorized();

    $user = User::factory()->create([
        'school_id' => $this->school->id,
        'schoolyear_id' => $this->schoolyear->id,
    ]);
    $user->assignRole('user');

    $this->actingAs($user, 'sanctum')
        ->postJson('/api/admin/teaching/entry_grading_parts', [
            'teaching_entry_area_id' => $this->area->id,
            'name' => 'Mündlich',
        ])
        ->assertForbidden();
});

test('index returns only grading parts owned in the selected schoolyear', function () {
    TeachingEntryGradingPart::factory()->create([
        'school_id' => $this->school->id,
        'schoolyear_id' => $this->schoolyear->id,
        'user_id' => $this->teacher->id,
        'teaching_entry_area_id' => $this->area->id,
        'name' => 'Mündlich',
    ]);
    TeachingEntryGradingPart::factory()->create([
        'school_id' => $this->school->id,
        'schoolyear_id' => $this->schoolyear->id,
        'user_id' => $this->otherTeacher->id,
        'name' => 'Fremd',
    ]);

    $this->actingAs($this->teacher, 'sanctum')
        ->getJson('/api/admin/teaching/entry_grading_parts')
        ->assertOk()
        ->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.name', 'Mündlich')
        ->assertJsonPath('data.0.teaching_entry_area_id', $this->area->id);
});

test('store trims names and scopes uniqueness to the selected area', function () {
    $otherArea = TeachingEntryArea::factory()->create([
        'school_id' => $this->school->id,
        'schoolyear_id' => $this->schoolyear->id,
        'user_id' => $this->teacher->id,
        'name' => 'Oberstufe',
    ]);
    $this->actingAs($this->teacher, 'sanctum');

    $this->postJson('/api/admin/teaching/entry_grading_parts', [
        'teaching_entry_area_id' => $this->area->id,
        'name' => '  Mündlich  ',
    ])->assertCreated()->assertJsonPath('data.name', 'Mündlich')->assertJsonPath('data.weight', 1)->assertJsonPath('data.is_required', false);

    $this->postJson('/api/admin/teaching/entry_grading_parts', [
        'teaching_entry_area_id' => $this->area->id,
        'name' => 'Mündlich',
    ])->assertUnprocessable()->assertJsonValidationErrors('name');

    $this->postJson('/api/admin/teaching/entry_grading_parts', [
        'teaching_entry_area_id' => $otherArea->id,
        'name' => 'Mündlich',
    ])->assertCreated();
});

test('store rejects an area owned by another teacher', function () {
    $foreignArea = TeachingEntryArea::factory()->create([
        'school_id' => $this->school->id,
        'schoolyear_id' => $this->schoolyear->id,
        'user_id' => $this->otherTeacher->id,
    ]);

    $this->actingAs($this->teacher, 'sanctum')
        ->postJson('/api/admin/teaching/entry_grading_parts', [
            'teaching_entry_area_id' => $foreignArea->id,
            'name' => 'Mündlich',
        ])
        ->assertUnprocessable()
        ->assertJsonValidationErrors('teaching_entry_area_id');
});

test('update trims the name and keeps uniqueness scoped to the selected area', function () {
    $gradingPart = TeachingEntryGradingPart::factory()->create([
        'school_id' => $this->school->id,
        'schoolyear_id' => $this->schoolyear->id,
        'user_id' => $this->teacher->id,
        'teaching_entry_area_id' => $this->area->id,
        'name' => 'Mündlich',
    ]);
    TeachingEntryGradingPart::factory()->create([
        'school_id' => $this->school->id,
        'schoolyear_id' => $this->schoolyear->id,
        'user_id' => $this->teacher->id,
        'teaching_entry_area_id' => $this->area->id,
        'name' => 'Schriftlich',
    ]);

    $this->actingAs($this->teacher, 'sanctum')
        ->putJson("/api/admin/teaching/entry_grading_parts/{$gradingPart->id}", [
            'name' => '  Mitarbeit  ',
        ])
        ->assertOk()
        ->assertJsonPath('data.name', 'Mitarbeit');

    expect($gradingPart->refresh()->name)->toBe('Mitarbeit');

    $this->putJson("/api/admin/teaching/entry_grading_parts/{$gradingPart->id}", [
        'name' => 'Schriftlich',
    ])->assertUnprocessable()->assertJsonValidationErrors('name');
});

test('update rejects a grading part owned by another teacher', function () {
    $gradingPart = TeachingEntryGradingPart::factory()->create([
        'school_id' => $this->school->id,
        'schoolyear_id' => $this->schoolyear->id,
        'user_id' => $this->otherTeacher->id,
        'name' => 'Mündlich',
    ]);

    $this->actingAs($this->teacher, 'sanctum')
        ->putJson("/api/admin/teaching/entry_grading_parts/{$gradingPart->id}", [
            'name' => 'Geändert',
        ])
        ->assertForbidden();

    expect($gradingPart->refresh()->name)->toBe('Mündlich');
});

test('destroy removes only the grading part and keeps grading entries', function () {
    $gradingPart = TeachingEntryGradingPart::factory()->create([
        'school_id' => $this->school->id,
        'schoolyear_id' => $this->schoolyear->id,
        'user_id' => $this->teacher->id,
        'teaching_entry_area_id' => $this->area->id,
    ]);
    $entry = TeachingEntryDefinition::factory()->create([
        'school_id' => $this->school->id,
        'schoolyear_id' => $this->schoolyear->id,
        'user_id' => $this->teacher->id,
        'teaching_entry_area_id' => $this->area->id,
        'teaching_entry_grading_part_id' => $gradingPart->id,
        'category' => 'Benotung',
    ]);

    $this->actingAs($this->teacher, 'sanctum')
        ->deleteJson("/api/admin/teaching/entry_grading_parts/{$gradingPart->id}")
        ->assertNoContent();

    $this->assertModelMissing($gradingPart);
    $this->assertModelExists($entry);
    expect($entry->refresh()->teaching_entry_grading_part_id)->toBeNull();
});

test('destroy rejects a grading part owned by another teacher', function () {
    $gradingPart = TeachingEntryGradingPart::factory()->create([
        'school_id' => $this->school->id,
        'schoolyear_id' => $this->schoolyear->id,
        'user_id' => $this->otherTeacher->id,
    ]);

    $this->actingAs($this->teacher, 'sanctum')
        ->deleteJson("/api/admin/teaching/entry_grading_parts/{$gradingPart->id}")
        ->assertForbidden();

    $this->assertModelExists($gradingPart);
});

test('a grading entry can be assigned to a grading part in the same area', function () {
    $gradingPart = TeachingEntryGradingPart::factory()->create([
        'school_id' => $this->school->id,
        'schoolyear_id' => $this->schoolyear->id,
        'user_id' => $this->teacher->id,
        'teaching_entry_area_id' => $this->area->id,
        'name' => 'Mündlich',
    ]);
    $entry = TeachingEntryDefinition::factory()->create([
        'school_id' => $this->school->id,
        'schoolyear_id' => $this->schoolyear->id,
        'user_id' => $this->teacher->id,
        'teaching_entry_area_id' => $this->area->id,
        'category' => 'Benotung',
    ]);

    $this->actingAs($this->teacher, 'sanctum')
        ->postJson("/api/admin/teaching/entry_grading_parts/{$gradingPart->id}/entries", [
            'teaching_entry_definition_id' => $entry->id,
        ])
        ->assertOk()
        ->assertJsonPath('data.id', $entry->id)
        ->assertJsonPath('data.teaching_entry_grading_part_id', $gradingPart->id);

    expect($entry->refresh()->teaching_entry_grading_part_id)->toBe($gradingPart->id);
});

test('an assigned grading entry can be unassigned without being deleted', function () {
    $gradingPart = TeachingEntryGradingPart::factory()->create([
        'school_id' => $this->school->id,
        'schoolyear_id' => $this->schoolyear->id,
        'user_id' => $this->teacher->id,
        'teaching_entry_area_id' => $this->area->id,
    ]);
    $entry = TeachingEntryDefinition::factory()->create([
        'school_id' => $this->school->id,
        'schoolyear_id' => $this->schoolyear->id,
        'user_id' => $this->teacher->id,
        'teaching_entry_area_id' => $this->area->id,
        'teaching_entry_grading_part_id' => $gradingPart->id,
        'category' => 'Benotung',
    ]);

    $this->actingAs($this->teacher, 'sanctum')
        ->deleteJson("/api/admin/teaching/entry_grading_parts/{$gradingPart->id}/entries/{$entry->id}")
        ->assertNoContent();

    $this->assertModelExists($entry);
    expect($entry->refresh()->teaching_entry_grading_part_id)->toBeNull();
});

test('assignment rejects entries outside the grading part scope', function (array $entryOverrides) {
    $gradingPart = TeachingEntryGradingPart::factory()->create([
        'school_id' => $this->school->id,
        'schoolyear_id' => $this->schoolyear->id,
        'user_id' => $this->teacher->id,
        'teaching_entry_area_id' => $this->area->id,
    ]);
    $entry = TeachingEntryDefinition::factory()->create([
        'school_id' => $this->school->id,
        'schoolyear_id' => $this->schoolyear->id,
        'user_id' => $this->teacher->id,
        'teaching_entry_area_id' => $this->area->id,
        'category' => 'Benotung',
        ...$entryOverrides,
    ]);

    $this->actingAs($this->teacher, 'sanctum')
        ->postJson("/api/admin/teaching/entry_grading_parts/{$gradingPart->id}/entries", [
            'teaching_entry_definition_id' => $entry->id,
        ])
        ->assertUnprocessable()
        ->assertJsonValidationErrors('teaching_entry_definition_id');

    expect($entry->refresh()->teaching_entry_grading_part_id)->toBe($entryOverrides['teaching_entry_grading_part_id'] ?? null);
})->with([
    'another area' => fn () => ['teaching_entry_area_id' => TeachingEntryArea::factory()->create([
        'school_id' => $this->school->id,
        'schoolyear_id' => $this->schoolyear->id,
        'user_id' => $this->teacher->id,
    ])->id],
    'non-grading category' => [['category' => 'Verhalten']],
    'another teacher' => fn () => [
        'user_id' => $this->otherTeacher->id,
        'teaching_entry_area_id' => TeachingEntryArea::factory()->create([
            'school_id' => $this->school->id,
            'schoolyear_id' => $this->schoolyear->id,
            'user_id' => $this->otherTeacher->id,
        ])->id,
    ],
    'already assigned' => fn () => ['teaching_entry_grading_part_id' => TeachingEntryGradingPart::factory()->create([
        'school_id' => $this->school->id,
        'schoolyear_id' => $this->schoolyear->id,
        'user_id' => $this->teacher->id,
        'teaching_entry_area_id' => $this->area->id,
    ])->id],
]);

test('assignment and removal reject resources owned by another teacher', function () {
    $foreignPart = TeachingEntryGradingPart::factory()->create([
        'school_id' => $this->school->id,
        'schoolyear_id' => $this->schoolyear->id,
        'user_id' => $this->otherTeacher->id,
    ]);
    $ownedEntry = TeachingEntryDefinition::factory()->create([
        'school_id' => $this->school->id,
        'schoolyear_id' => $this->schoolyear->id,
        'user_id' => $this->teacher->id,
        'teaching_entry_area_id' => $this->area->id,
        'category' => 'Benotung',
    ]);

    $this->actingAs($this->teacher, 'sanctum')
        ->postJson("/api/admin/teaching/entry_grading_parts/{$foreignPart->id}/entries", [
            'teaching_entry_definition_id' => $ownedEntry->id,
        ])
        ->assertForbidden();

    $this->deleteJson("/api/admin/teaching/entry_grading_parts/{$foreignPart->id}/entries/{$ownedEntry->id}")
        ->assertForbidden();
});

test('grading part weights persist independently and survive renaming', function () {
    $this->actingAs($this->teacher, 'sanctum');
    $response = $this->postJson('/api/admin/teaching/entry_grading_parts', [
        'teaching_entry_area_id' => $this->area->id, 'name' => 'Mitarbeit', 'weight' => 6,
    ])->assertCreated()->assertJsonPath('data.weight', 6);
    $id = $response->json('data.id');

    $this->putJson("/api/admin/teaching/entry_grading_parts/{$id}", ['name' => 'Mitarbeit gesamt', 'weight' => 4.125])
        ->assertOk()->assertJsonPath('data.weight', 4.125);
    $this->putJson("/api/admin/teaching/entry_grading_parts/{$id}", ['name' => 'Renamed'])
        ->assertOk()->assertJsonPath('data.weight', 4.125);
    $this->getJson('/api/admin/teaching/entry_grading_parts')
        ->assertOk()->assertJsonPath('data.0.weight', 4.125);
    expect(TeachingEntryGradingPart::findOrFail($id)->weight)->toBe('4.125');

    $this->postJson('/api/admin/teaching/entry_grading_parts', [
        'teaching_entry_area_id' => $this->area->id, 'name' => 'Prüfung',
    ])->assertCreated()->assertJsonPath('data.weight', 1);
    expect($this->area->createInitialGradingPart()->weight)->toBe('1.000');
});

test('grading part weights reject invalid input on create and update', function (mixed $weight) {
    $part = TeachingEntryGradingPart::factory()->create([
        'school_id' => $this->school->id, 'schoolyear_id' => $this->schoolyear->id,
        'user_id' => $this->teacher->id, 'teaching_entry_area_id' => $this->area->id,
    ]);
    $this->actingAs($this->teacher, 'sanctum');

    $this->postJson('/api/admin/teaching/entry_grading_parts', [
        'teaching_entry_area_id' => $this->area->id, 'name' => 'New', 'weight' => $weight,
    ])->assertUnprocessable()->assertJsonValidationErrors('weight');
    $this->putJson("/api/admin/teaching/entry_grading_parts/{$part->id}", ['name' => $part->name, 'weight' => $weight])
        ->assertUnprocessable()->assertJsonValidationErrors('weight');
    expect($part->refresh()->weight)->toBe('1.000');
})->with([0, -1, null, 'invalid', '1e999', 0.0001, 10000000, 1.2345]);

test('grading part weight updates reject other owners schools and schoolyears', function () {
    $this->actingAs($this->teacher, 'sanctum');

    foreach ([
        ['user_id' => $this->otherTeacher->id],
        ['school_id' => School::factory()->create()->id],
        ['schoolyear_id' => Schoolyear::factory()->create(['school_id' => $this->school->id])->id],
    ] as $overrides) {
        $part = TeachingEntryGradingPart::factory()->create([
            'school_id' => $this->school->id, 'schoolyear_id' => $this->schoolyear->id,
            'user_id' => $this->teacher->id, 'teaching_entry_area_id' => $this->area->id,
            ...$overrides,
        ]);
        $this->putJson("/api/admin/teaching/entry_grading_parts/{$part->id}", ['name' => $part->name, 'weight' => 6])
            ->assertForbidden();
        expect($part->refresh()->weight)->toBe('1.000');
    }
});

test('grading part requirement persists through renaming and can return to optional', function () {
    $this->actingAs($this->teacher, 'sanctum');
    $response = $this->postJson('/api/admin/teaching/entry_grading_parts', [
        'teaching_entry_area_id' => $this->area->id, 'name' => 'Prüfung', 'is_required' => true,
    ])->assertCreated()->assertJsonPath('data.is_required', true);
    $id = $response->json('data.id');

    $this->putJson("/api/admin/teaching/entry_grading_parts/{$id}", ['name' => 'Renamed'])
        ->assertOk()->assertJsonPath('data.is_required', true);
    $this->getJson('/api/admin/teaching/entry_grading_parts')
        ->assertOk()->assertJsonPath('data.0.is_required', true);
    expect(TeachingEntryGradingPart::findOrFail($id)->is_required)->toBeTrue();

    $this->putJson("/api/admin/teaching/entry_grading_parts/{$id}", ['name' => 'Renamed', 'is_required' => false])
        ->assertOk()->assertJsonPath('data.is_required', false);
    expect(TeachingEntryGradingPart::findOrFail($id)->is_required)->toBeFalse()
        ->and($this->area->createInitialGradingPart()->is_required)->toBeFalse();
});

test('grading part requirement rejects invalid values on create and update', function (mixed $isRequired) {
    $part = TeachingEntryGradingPart::factory()->create([
        'school_id' => $this->school->id, 'schoolyear_id' => $this->schoolyear->id,
        'user_id' => $this->teacher->id, 'teaching_entry_area_id' => $this->area->id,
    ]);
    $this->actingAs($this->teacher, 'sanctum');

    $this->postJson('/api/admin/teaching/entry_grading_parts', [
        'teaching_entry_area_id' => $this->area->id, 'name' => 'New', 'is_required' => $isRequired,
    ])->assertUnprocessable()->assertJsonValidationErrors('is_required');
    $this->putJson("/api/admin/teaching/entry_grading_parts/{$part->id}", ['name' => $part->name, 'is_required' => $isRequired])
        ->assertUnprocessable()->assertJsonValidationErrors('is_required');
    expect($part->refresh()->is_required)->toBeFalse();
})->with([null, 'required', 2]);

test('fixed percentages persist and can be cleared without losing relative weight', function () {
    $this->actingAs($this->teacher, 'sanctum');
    $response = $this->postJson('/api/admin/teaching/entry_grading_parts', [
        'teaching_entry_area_id' => $this->area->id, 'name' => 'Prüfung', 'weight' => 6,
    ])->assertCreated()->assertJsonPath('data.fixed_percentage', null);
    $id = $response->json('data.id');
    $this->putJson("/api/admin/teaching/entry_grading_parts/{$id}", ['name' => 'Prüfung', 'fixed_percentage' => 30.125])
        ->assertOk()->assertJsonPath('data.fixed_percentage', 30.125)->assertJsonPath('data.weight', 6);
    $this->putJson("/api/admin/teaching/entry_grading_parts/{$id}", ['name' => 'Renamed'])
        ->assertOk()->assertJsonPath('data.fixed_percentage', 30.125);
    $this->getJson('/api/admin/teaching/entry_grading_parts')
        ->assertOk()->assertJsonPath('data.0.fixed_percentage', 30.125);
    $this->putJson("/api/admin/teaching/entry_grading_parts/{$id}", ['name' => 'Renamed', 'fixed_percentage' => null])
        ->assertOk()->assertJsonPath('data.fixed_percentage', null)->assertJsonPath('data.weight', 6);
    expect(TeachingEntryGradingPart::findOrFail($id)->fixed_percentage)->toBeNull();
});

test('fixed percentage totals are limited per area and exclude the part being edited', function () {
    $this->actingAs($this->teacher, 'sanctum');
    $first = $this->postJson('/api/admin/teaching/entry_grading_parts', [
        'teaching_entry_area_id' => $this->area->id, 'name' => 'First', 'fixed_percentage' => 33.333,
    ])->assertCreated()->json('data.id');
    $second = $this->postJson('/api/admin/teaching/entry_grading_parts', [
        'teaching_entry_area_id' => $this->area->id, 'name' => 'Second', 'fixed_percentage' => 66.667,
    ])->assertCreated()->json('data.id');
    $this->putJson("/api/admin/teaching/entry_grading_parts/{$first}", ['name' => 'First renamed', 'fixed_percentage' => 33.333])
        ->assertOk();
    $this->putJson("/api/admin/teaching/entry_grading_parts/{$first}", ['name' => 'First renamed', 'fixed_percentage' => 33.334])
        ->assertUnprocessable()->assertJsonValidationErrors('fixed_percentage');
    $this->postJson('/api/admin/teaching/entry_grading_parts', [
        'teaching_entry_area_id' => $this->area->id, 'name' => 'Third', 'fixed_percentage' => 0.001,
    ])->assertUnprocessable()->assertJsonValidationErrors('fixed_percentage');

    $otherArea = TeachingEntryArea::factory()->create([
        'school_id' => $this->school->id, 'schoolyear_id' => $this->schoolyear->id, 'user_id' => $this->teacher->id,
    ]);
    $this->postJson('/api/admin/teaching/entry_grading_parts', [
        'teaching_entry_area_id' => $otherArea->id, 'name' => 'Separate', 'fixed_percentage' => 100,
    ])->assertCreated();
    $this->putJson("/api/admin/teaching/entry_grading_parts/{$second}", ['name' => 'Second', 'fixed_percentage' => null])
        ->assertOk();
    $this->putJson("/api/admin/teaching/entry_grading_parts/{$first}", ['name' => 'First', 'fixed_percentage' => 100])
        ->assertOk();
});

test('fixed percentages reject invalid values on create and update', function (mixed $percentage) {
    $part = TeachingEntryGradingPart::factory()->create([
        'school_id' => $this->school->id, 'schoolyear_id' => $this->schoolyear->id,
        'user_id' => $this->teacher->id, 'teaching_entry_area_id' => $this->area->id,
    ]);
    $this->actingAs($this->teacher, 'sanctum');
    $this->postJson('/api/admin/teaching/entry_grading_parts', [
        'teaching_entry_area_id' => $this->area->id, 'name' => 'New', 'fixed_percentage' => $percentage,
    ])->assertUnprocessable()->assertJsonValidationErrors('fixed_percentage');
    $this->putJson("/api/admin/teaching/entry_grading_parts/{$part->id}", ['name' => $part->name, 'fixed_percentage' => $percentage])
        ->assertUnprocessable()->assertJsonValidationErrors('fixed_percentage');
    expect($part->refresh()->fixed_percentage)->toBeNull();
})->with([0, -1, 100.001, 0.0001, 1.2345, 'invalid', '1e999']);

test('direct activation creates a direct part atomically and opts the area in', function () {
    $entry = TeachingEntryDefinition::factory()->create([
        'school_id' => $this->school->id, 'schoolyear_id' => $this->schoolyear->id,
        'user_id' => $this->teacher->id, 'teaching_entry_area_id' => $this->area->id,
        'teaching_entry_grading_part_id' => null, 'category' => 'Benotung',
        'name' => 'Mitarbeit', 'short_name' => 'MA', 'has_properties' => true,
        'properties_mode' => 'fixed', 'fixed_properties' => ['1', '2', '3', '4', '5'],
    ]);

    $response = $this->actingAs($this->teacher, 'sanctum')
        ->postJson('/api/admin/teaching/entry_grading_parts', [
            'teaching_entry_area_id' => $this->area->id,
            'direct_entry_definition_id' => $entry->id,
        ])
        ->assertCreated()
        ->assertJsonPath('data.name', 'Mitarbeit')
        ->assertJsonPath('data.is_direct_grading', true)
        ->assertJsonPath('data.teaching_entry_area_id', $this->area->id)
        ->assertJsonPath('data.grading_group_id', null)
        ->assertJsonPath('data.allowed_entry_types', 'grades')
        ->assertJsonPath('data.points_assessment_mode', 'individual')
        ->assertJsonPath('data.weight', 1)
        ->assertJsonPath('data.is_required', false)
        ->assertJsonPath('data.fixed_percentage', null)
        ->assertJsonPath('entry_area.id', $this->area->id)
        ->assertJsonPath('entry_area.exclude_unassigned_from_grade', true)
        ->assertJsonPath('entry_definitions.0.id', $entry->id);

    $partId = $response->json('data.id');
    $response->assertJsonPath('entry_definitions.0.teaching_entry_grading_part_id', $partId);
    expect($response->json('entry_definitions'))->toHaveCount(1);

    expect($entry->fresh()->teaching_entry_grading_part_id)->toBe($partId)
        ->and($this->area->fresh()->exclude_unassigned_from_grade)->toBeTrue();

    $part = TeachingEntryGradingPart::query()->findOrFail($partId);
    expect($part->is_direct_grading)->toBeTrue()
        ->and($part->points_assessment_mode)->toBe('individual')
        ->and($part->individual_points_weighting_mode)->toBe('weighted')
        ->and($part->overall_points_grade_thresholds)->toBeNull()
        ->and($part->sign_grade_thresholds)->toBeNull()
        ->and($part->sign_adjustment)->toBeNull();

    $this->getJson('/api/admin/teaching/entry_grading_parts')
        ->assertOk()->assertJsonPath('data.0.is_direct_grading', true);
    $this->getJson('/api/admin/teaching/entry_areas')
        ->assertOk()->assertJsonPath('data.0.exclude_unassigned_from_grade', true);
});

test('direct activation derives allowed type group and keeps evaluation defaults despite overrides', function (string $mode, ?array $fixed, ?float $maximum, string $expectedGroup) {
    $entry = TeachingEntryDefinition::factory()->create([
        'school_id' => $this->school->id, 'schoolyear_id' => $this->schoolyear->id,
        'user_id' => $this->teacher->id, 'teaching_entry_area_id' => $this->area->id,
        'teaching_entry_grading_part_id' => null, 'category' => 'Benotung',
        'name' => 'Leistungsart '.$expectedGroup, 'has_properties' => true,
        'properties_mode' => $mode, 'fixed_properties' => $fixed ?? [],
        'maximum_points' => $maximum,
    ]);

    $this->actingAs($this->teacher, 'sanctum')
        ->postJson('/api/admin/teaching/entry_grading_parts', [
            'teaching_entry_area_id' => $this->area->id,
            'direct_entry_definition_id' => $entry->id,
            'name' => 'Manipulierter Name',
            'weight' => 42,
            'is_required' => true,
            'fixed_percentage' => 55,
            'allowed_entry_types' => 'non_points',
            'points_assessment_mode' => 'overall',
            'is_direct_grading' => false,
        ])
        ->assertCreated()
        ->assertJsonPath('data.name', 'Leistungsart '.$expectedGroup)
        ->assertJsonPath('data.is_direct_grading', true)
        ->assertJsonPath('data.allowed_entry_types', $expectedGroup)
        ->assertJsonPath('data.weight', 1)
        ->assertJsonPath('data.is_required', false)
        ->assertJsonPath('data.fixed_percentage', null)
        ->assertJsonPath('data.points_assessment_mode', 'individual')
        ->assertJsonPath('data.individual_points_weighting_mode', 'weighted');
})->with([
    'points' => ['points', null, 20.0, 'points'],
    'grades' => ['fixed', ['1', '2', '3', '4', '5'], null, 'grades'],
    'plus minus signs' => ['plus_minus', [], null, 'signs'],
    'fixed signs classification' => ['free', ['+', '-', '++'], null, 'signs'],
]);

test('direct activation rejects out-of-scope non-grading and already assigned entries without leftovers', function (string $boundary) {
    $existingPart = TeachingEntryGradingPart::factory()->create([
        'school_id' => $this->school->id, 'schoolyear_id' => $this->schoolyear->id,
        'user_id' => $this->teacher->id, 'teaching_entry_area_id' => $this->area->id, 'name' => 'Bestand',
    ]);
    $attributes = [
        'school_id' => $this->school->id, 'schoolyear_id' => $this->schoolyear->id,
        'user_id' => $this->teacher->id, 'teaching_entry_area_id' => $this->area->id,
        'teaching_entry_grading_part_id' => null, 'category' => 'Benotung',
        'name' => 'Kandidat', 'short_name' => 'KD',
    ];
    if ($boundary === 'category_weitere') {
        $attributes['category'] = 'Weitere';
    } else {
        $attributes[$boundary] = match ($boundary) {
            'user_id' => $this->otherTeacher->id,
            'school_id' => School::factory()->create()->id,
            'schoolyear_id' => Schoolyear::factory()->create(['school_id' => $this->school->id])->id,
            'teaching_entry_area_id' => TeachingEntryArea::factory()->create([
                'school_id' => $this->school->id, 'schoolyear_id' => $this->schoolyear->id, 'user_id' => $this->teacher->id,
            ])->id,
            'category' => 'Verhalten',
            'teaching_entry_grading_part_id' => $existingPart->id,
        };
    }
    $entry = TeachingEntryDefinition::factory()->create($attributes);
    $originalPartId = $entry->fresh()->teaching_entry_grading_part_id;
    $partCountBefore = TeachingEntryGradingPart::query()->count();

    $this->actingAs($this->teacher, 'sanctum')
        ->postJson('/api/admin/teaching/entry_grading_parts', [
            'teaching_entry_area_id' => $this->area->id,
            'direct_entry_definition_id' => $entry->id,
        ])
        ->assertUnprocessable()
        ->assertJsonValidationErrors('direct_entry_definition_id');

    expect($entry->fresh()->teaching_entry_grading_part_id)->toBe($originalPartId)
        ->and(TeachingEntryGradingPart::query()->count())->toBe($partCountBefore)
        ->and(TeachingEntryGradingPart::query()->where('is_direct_grading', true)->exists())->toBeFalse()
        ->and($this->area->fresh()->exclude_unassigned_from_grade)->toBeFalse();
})->with([
    'other user' => 'user_id',
    'other school' => 'school_id',
    'other schoolyear' => 'schoolyear_id',
    'other area' => 'teaching_entry_area_id',
    'non grading category' => 'category',
    'weitere category' => 'category_weitere',
    'already assigned' => 'teaching_entry_grading_part_id',
]);

test('direct activation rejects foreign areas and invalid definition ids without opting in', function () {
    $foreignArea = TeachingEntryArea::factory()->create([
        'school_id' => $this->school->id, 'schoolyear_id' => $this->schoolyear->id, 'user_id' => $this->otherTeacher->id,
    ]);
    $entry = TeachingEntryDefinition::factory()->create([
        'school_id' => $this->school->id, 'schoolyear_id' => $this->schoolyear->id,
        'user_id' => $this->teacher->id, 'teaching_entry_area_id' => $this->area->id,
        'teaching_entry_grading_part_id' => null, 'category' => 'Benotung',
    ]);

    $this->actingAs($this->teacher, 'sanctum')
        ->postJson('/api/admin/teaching/entry_grading_parts', [
            'teaching_entry_area_id' => $foreignArea->id,
            'direct_entry_definition_id' => $entry->id,
        ])
        ->assertUnprocessable()->assertJsonValidationErrors('teaching_entry_area_id');

    $this->postJson('/api/admin/teaching/entry_grading_parts', [
        'teaching_entry_area_id' => $this->area->id,
        'direct_entry_definition_id' => 'keine-zahl',
    ])->assertUnprocessable()->assertJsonValidationErrors('direct_entry_definition_id');

    $this->postJson('/api/admin/teaching/entry_grading_parts', [
        'teaching_entry_area_id' => $this->area->id,
        'direct_entry_definition_id' => 999999999,
    ])->assertUnprocessable()->assertJsonValidationErrors('direct_entry_definition_id');

    expect(TeachingEntryGradingPart::query()->where('is_direct_grading', true)->exists())->toBeFalse()
        ->and($entry->fresh()->teaching_entry_grading_part_id)->toBeNull()
        ->and($this->area->fresh()->exclude_unassigned_from_grade)->toBeFalse();
});

test('direct activation leaves no partial state when structure guard rejects the root change', function () {
    $attributes = [
        'school_id' => $this->school->id, 'schoolyear_id' => $this->schoolyear->id,
        'user_id' => $this->teacher->id, 'teaching_entry_area_id' => $this->area->id,
    ];
    TeachingEntryGradingPart::factory()->create([...$attributes, 'name' => 'Anpassung', 'points_assessment_mode' => 'sign_adjust']);
    foreach (['Eins', 'Zwei', 'Drei'] as $name) {
        TeachingEntryGradingPart::factory()->create([...$attributes, 'name' => $name, 'points_assessment_mode' => 'individual']);
    }
    $entry = TeachingEntryDefinition::factory()->create([
        ...$attributes, 'teaching_entry_grading_part_id' => null, 'category' => 'Benotung', 'short_name' => 'SG',
    ]);
    $partCountBefore = TeachingEntryGradingPart::query()->count();

    $this->actingAs($this->teacher, 'sanctum')
        ->postJson('/api/admin/teaching/entry_grading_parts', [
            'teaching_entry_area_id' => $this->area->id,
            'direct_entry_definition_id' => $entry->id,
        ])
        ->assertUnprocessable()->assertJsonValidationErrors('direct_entry_definition_id');

    expect(TeachingEntryGradingPart::query()->count())->toBe($partCountBefore)
        ->and(TeachingEntryGradingPart::query()->where('is_direct_grading', true)->exists())->toBeFalse()
        ->and($entry->fresh()->teaching_entry_grading_part_id)->toBeNull()
        ->and($this->area->fresh()->exclude_unassigned_from_grade)->toBeFalse();
});

test('direct activation derives bounded unique names without overwriting existing parts or groups', function () {
    $existing = TeachingEntryGradingPart::factory()->create([
        'school_id' => $this->school->id, 'schoolyear_id' => $this->schoolyear->id,
        'user_id' => $this->teacher->id, 'teaching_entry_area_id' => $this->area->id, 'name' => 'Kurztest',
    ]);
    $this->area->update([
        'grading_part_groups' => [
            ['id' => '00000000-0000-4000-8000-000000000099', 'name' => 'Kurztest (2)'],
        ],
    ]);
    $this->actingAs($this->teacher, 'sanctum');

    $firstEntry = TeachingEntryDefinition::factory()->create([
        'school_id' => $this->school->id, 'schoolyear_id' => $this->schoolyear->id,
        'user_id' => $this->teacher->id, 'teaching_entry_area_id' => $this->area->id,
        'teaching_entry_grading_part_id' => null, 'category' => 'Benotung', 'name' => 'Kurztest', 'short_name' => 'K1',
    ]);
    $this->postJson('/api/admin/teaching/entry_grading_parts', [
        'teaching_entry_area_id' => $this->area->id, 'direct_entry_definition_id' => $firstEntry->id,
    ])->assertCreated()->assertJsonPath('data.name', 'Kurztest (3)');

    $secondEntry = TeachingEntryDefinition::factory()->create([
        'school_id' => $this->school->id, 'schoolyear_id' => $this->schoolyear->id,
        'user_id' => $this->teacher->id, 'teaching_entry_area_id' => $this->area->id,
        'teaching_entry_grading_part_id' => null, 'category' => 'Benotung', 'name' => 'Kurztest', 'short_name' => 'K2',
    ]);
    $this->postJson('/api/admin/teaching/entry_grading_parts', [
        'teaching_entry_area_id' => $this->area->id, 'direct_entry_definition_id' => $secondEntry->id,
    ])->assertCreated()->assertJsonPath('data.name', 'Kurztest (4)');

    expect($existing->fresh()->name)->toBe('Kurztest')
        ->and($existing->fresh()->is_direct_grading)->toBeFalse()
        ->and($this->area->fresh()->grading_part_groups[0]['name'])->toBe('Kurztest (2)');

    $longName = str_repeat('ä', 140);
    $longBase = mb_substr($longName, 0, 100);
    $existingLong = TeachingEntryGradingPart::factory()->create([
        'school_id' => $this->school->id, 'schoolyear_id' => $this->schoolyear->id,
        'user_id' => $this->teacher->id, 'teaching_entry_area_id' => $this->area->id, 'name' => $longBase,
    ]);
    $longEntry = TeachingEntryDefinition::factory()->create([
        'school_id' => $this->school->id, 'schoolyear_id' => $this->schoolyear->id,
        'user_id' => $this->teacher->id, 'teaching_entry_area_id' => $this->area->id,
        'teaching_entry_grading_part_id' => null, 'category' => 'Benotung', 'name' => $longName, 'short_name' => 'LG',
    ]);
    $response = $this->postJson('/api/admin/teaching/entry_grading_parts', [
        'teaching_entry_area_id' => $this->area->id, 'direct_entry_definition_id' => $longEntry->id,
    ])->assertCreated();

    $derived = $response->json('data.name');
    expect(mb_strlen($derived))->toBe(100)
        ->and($derived)->toEndWith(' (2)')
        ->and($existingLong->fresh()->name)->toBe($longBase);

    $blankEntry = TeachingEntryDefinition::factory()->create([
        'school_id' => $this->school->id, 'schoolyear_id' => $this->schoolyear->id,
        'user_id' => $this->teacher->id, 'teaching_entry_area_id' => $this->area->id,
        'teaching_entry_grading_part_id' => null, 'category' => 'Benotung', 'name' => '   ', 'short_name' => 'FA',
    ]);
    $this->postJson('/api/admin/teaching/entry_grading_parts', [
        'teaching_entry_area_id' => $this->area->id, 'direct_entry_definition_id' => $blankEntry->id,
    ])->assertCreated()->assertJsonPath('data.name', 'FA');
});

test('direct activation keeps groups unchanged and appends weight 1 to complete root level weights', function () {
    $groupId = '00000000-0000-4000-8000-000000000001';
    $baseAttributes = [
        'school_id' => $this->school->id, 'schoolyear_id' => $this->schoolyear->id,
        'user_id' => $this->teacher->id, 'teaching_entry_area_id' => $this->area->id,
    ];
    $p1 = TeachingEntryGradingPart::factory()->create([...$baseAttributes, 'name' => 'Teil A', 'grading_group_id' => $groupId, 'weight' => 3, 'fixed_percentage' => 25]);
    $p2 = TeachingEntryGradingPart::factory()->create([...$baseAttributes, 'name' => 'Teil B', 'grading_group_id' => $groupId, 'weight' => 2]);
    $p3 = TeachingEntryGradingPart::factory()->create([...$baseAttributes, 'name' => 'Einzelteil', 'grading_group_id' => null, 'weight' => 4]);
    $groups = [
        [
            'id' => $groupId,
            'name' => 'Basisgruppe',
            'weights' => [
                ['teaching_entry_grading_part_id' => $p1->id, 'weight' => 2.0],
                ['teaching_entry_grading_part_id' => $p2->id, 'weight' => 3.0],
            ],
        ],
    ];
    $rootWeights = [
        ['grading_group_id' => $groupId, 'weight' => 60.0],
        ['teaching_entry_grading_part_id' => $p3->id, 'weight' => 40.0],
    ];
    $this->area->update(['grading_part_groups' => $groups, 'grading_level_weights' => $rootWeights]);
    $groupsJsonBefore = $this->area->fresh()->getRawOriginal('grading_part_groups');

    $this->actingAs($this->teacher, 'sanctum');
    $this->getJson('/api/admin/teaching/entry_areas')->assertOk()->assertJsonCount(2, 'data.0.grading_level_weights');

    $entries = TeachingEntryDefinition::factory()->count(2)->create([
        ...$baseAttributes, 'teaching_entry_grading_part_id' => null, 'category' => 'Benotung',
    ]);

    $first = $this->postJson('/api/admin/teaching/entry_grading_parts', [
        'teaching_entry_area_id' => $this->area->id, 'direct_entry_definition_id' => $entries[0]->id,
    ])->assertCreated()->assertJsonPath('data.grading_group_id', null)->assertJsonPath('entry_area.exclude_unassigned_from_grade', true);

    $firstPartId = $first->json('data.id');
    $apiWeights = $first->json('entry_area.grading_level_weights');
    expect($apiWeights)->toHaveCount(3)
        ->and($apiWeights[0]['group_id'])->toBe($groupId)
        ->and((float) $apiWeights[0]['weight'])->toBe(60.0)
        ->and($apiWeights[1]['part_id'])->toBe($p3->id)
        ->and((float) $apiWeights[1]['weight'])->toBe(40.0)
        ->and($apiWeights[2]['part_id'])->toBe($firstPartId)
        ->and((float) $apiWeights[2]['weight'])->toBe(1.0)
        ->and(array_key_exists('teaching_entry_grading_part_id', $apiWeights[2]))->toBeFalse();

    $storedArea = $this->area->fresh();
    $storedWeights = $storedArea->grading_level_weights;
    expect($storedWeights)->toHaveCount(3)
        ->and($storedWeights[0]['grading_group_id'])->toBe($groupId)
        ->and($storedWeights[2]['teaching_entry_grading_part_id'])->toBe($firstPartId)
        ->and($storedArea->getRawOriginal('grading_part_groups'))->toBe($groupsJsonBefore);

    $first->assertJsonPath('entry_area.grading_part_groups.0.name', 'Basisgruppe')
        ->assertJsonPath('entry_area.grading_part_groups.0.part_ids', [$p1->id, $p2->id]);

    $second = $this->postJson('/api/admin/teaching/entry_grading_parts', [
        'teaching_entry_area_id' => $this->area->id, 'direct_entry_definition_id' => $entries[1]->id,
    ])->assertCreated();
    $secondPartId = $second->json('data.id');
    $secondWeights = $second->json('entry_area.grading_level_weights');
    expect($secondWeights)->toHaveCount(4)
        ->and($secondWeights[2]['part_id'])->toBe($firstPartId)
        ->and((float) $secondWeights[2]['weight'])->toBe(1.0)
        ->and($secondWeights[3]['part_id'])->toBe($secondPartId)
        ->and((float) $secondWeights[3]['weight'])->toBe(1.0);

    expect($p1->fresh()->grading_group_id)->toBe($groupId)
        ->and($p1->fresh()->weight)->toBe('3.000')
        ->and($p1->fresh()->fixed_percentage)->toBe('25.000')
        ->and($p3->fresh()->weight)->toBe('4.000')
        ->and($p3->fresh()->fixed_percentage)->toBeNull();

    $incomplete = [['teaching_entry_grading_part_id' => $p3->id, 'weight' => 100]];
    $storedArea->update(['grading_level_weights' => $incomplete]);
    $incompleteJson = $storedArea->fresh()->getRawOriginal('grading_level_weights');
    $thirdEntry = TeachingEntryDefinition::factory()->create([
        ...$baseAttributes, 'teaching_entry_grading_part_id' => null, 'category' => 'Benotung',
    ]);
    $this->postJson('/api/admin/teaching/entry_grading_parts', [
        'teaching_entry_area_id' => $this->area->id, 'direct_entry_definition_id' => $thirdEntry->id,
    ])->assertCreated()->assertJsonPath('entry_area.grading_level_weights', null);

    expect($this->area->fresh()->getRawOriginal('grading_level_weights'))->toBe($incompleteJson);
});

test('destroy on a direct part removes only its root weight row and keeps entries and opt-in', function () {
    $baseAttributes = [
        'school_id' => $this->school->id, 'schoolyear_id' => $this->schoolyear->id,
        'user_id' => $this->teacher->id, 'teaching_entry_area_id' => $this->area->id,
    ];
    $p0 = TeachingEntryGradingPart::factory()->create([...$baseAttributes, 'name' => 'Stammteil', 'grading_group_id' => null, 'weight' => 5, 'fixed_percentage' => 15]);
    $this->area->update([
        'grading_level_weights' => [['teaching_entry_grading_part_id' => $p0->id, 'weight' => 100.0]],
    ]);
    $entries = TeachingEntryDefinition::factory()->count(3)->create([
        ...$baseAttributes, 'teaching_entry_grading_part_id' => null, 'category' => 'Benotung',
    ]);
    $this->actingAs($this->teacher, 'sanctum');

    $d1 = $this->postJson('/api/admin/teaching/entry_grading_parts', [
        'teaching_entry_area_id' => $this->area->id, 'direct_entry_definition_id' => $entries[0]->id,
    ])->assertCreated()->json('data.id');
    $d2 = $this->postJson('/api/admin/teaching/entry_grading_parts', [
        'teaching_entry_area_id' => $this->area->id, 'direct_entry_definition_id' => $entries[1]->id,
    ])->assertCreated()->json('data.id');

    $this->deleteJson("/api/admin/teaching/entry_grading_parts/{$d1}")->assertNoContent();

    $this->assertDatabaseMissing('teaching_entry_grading_parts', ['id' => $d1]);
    expect($entries[0]->fresh()->teaching_entry_grading_part_id)->toBeNull()
        ->and($this->area->fresh()->exclude_unassigned_from_grade)->toBeTrue();

    $remaining = $this->area->fresh()->grading_level_weights;
    expect($remaining)->toHaveCount(2)
        ->and($remaining[0]['teaching_entry_grading_part_id'])->toBe($p0->id)
        ->and($remaining[1]['teaching_entry_grading_part_id'])->toBe($d2);

    $this->getJson('/api/admin/teaching/entry_areas')->assertOk()
        ->assertJsonPath('data.0.grading_level_weights.0.part_id', $p0->id)
        ->assertJsonPath('data.0.grading_level_weights.1.part_id', $d2)
        ->assertJsonPath('data.0.exclude_unassigned_from_grade', true);

    $this->deleteJson("/api/admin/teaching/entry_grading_parts/{$d2}")->assertNoContent();
    $remaining = $this->area->fresh()->grading_level_weights;
    expect($remaining)->toHaveCount(1)->and($remaining[0]['teaching_entry_grading_part_id'])->toBe($p0->id);

    $d3 = $this->postJson('/api/admin/teaching/entry_grading_parts', [
        'teaching_entry_area_id' => $this->area->id, 'direct_entry_definition_id' => $entries[2]->id,
    ])->assertCreated()->json('data.id');
    $this->area->update(['grading_level_weights' => [['teaching_entry_grading_part_id' => $d3, 'weight' => 1]]]);
    $this->deleteJson("/api/admin/teaching/entry_grading_parts/{$d3}")->assertNoContent();
    expect($this->area->fresh()->grading_level_weights)->toBeNull()
        ->and($this->area->fresh()->exclude_unassigned_from_grade)->toBeTrue()
        ->and($p0->fresh()->weight)->toBe('5.000')
        ->and($p0->fresh()->fixed_percentage)->toBe('15.000');
});

test('legacy destroy still clears grading level weights for non direct parts', function () {
    $part = TeachingEntryGradingPart::factory()->create([
        'school_id' => $this->school->id, 'schoolyear_id' => $this->schoolyear->id,
        'user_id' => $this->teacher->id, 'teaching_entry_area_id' => $this->area->id,
        'is_direct_grading' => false,
    ]);
    $this->area->update(['grading_level_weights' => [['teaching_entry_grading_part_id' => $part->id, 'weight' => 1]]]);

    $this->actingAs($this->teacher, 'sanctum')
        ->deleteJson("/api/admin/teaching/entry_grading_parts/{$part->id}")
        ->assertNoContent();

    expect($this->area->fresh()->grading_level_weights)->toBeNull()
        ->and($this->area->fresh()->exclude_unassigned_from_grade)->toBeFalse();
});

test('old assignment api cannot add a second entry type to a direct part', function () {
    $attributes = [
        'school_id' => $this->school->id, 'schoolyear_id' => $this->schoolyear->id,
        'user_id' => $this->teacher->id, 'teaching_entry_area_id' => $this->area->id,
        'teaching_entry_grading_part_id' => null, 'category' => 'Benotung',
        'has_properties' => true, 'properties_mode' => 'fixed', 'fixed_properties' => ['1', '2', '3', '4', '5'],
    ];
    $first = TeachingEntryDefinition::factory()->create([...$attributes, 'short_name' => 'E1']);
    $second = TeachingEntryDefinition::factory()->create([...$attributes, 'short_name' => 'E2']);

    $partId = $this->actingAs($this->teacher, 'sanctum')
        ->postJson('/api/admin/teaching/entry_grading_parts', [
            'teaching_entry_area_id' => $this->area->id, 'direct_entry_definition_id' => $first->id,
        ])->assertCreated()->json('data.id');

    $this->postJson("/api/admin/teaching/entry_grading_parts/{$partId}/entries", [
        'teaching_entry_definition_id' => $second->id,
    ])->assertUnprocessable()->assertJsonValidationErrors('teaching_entry_definition_id');

    expect($first->fresh()->teaching_entry_grading_part_id)->toBe($partId)
        ->and($second->fresh()->teaching_entry_grading_part_id)->toBeNull()
        ->and(TeachingEntryGradingPart::query()->findOrFail($partId)->entryDefinitions()->count())->toBe(1);
});

test('old detach path cleans an empty direct part wrapper without deleting entry or resetting area', function () {
    $baseAttributes = [
        'school_id' => $this->school->id, 'schoolyear_id' => $this->schoolyear->id,
        'user_id' => $this->teacher->id, 'teaching_entry_area_id' => $this->area->id,
    ];
    $p0 = TeachingEntryGradingPart::factory()->create([...$baseAttributes, 'name' => 'Normalteil']);
    $this->area->update(['grading_level_weights' => [['teaching_entry_grading_part_id' => $p0->id, 'weight' => 50]]]);
    $entry = TeachingEntryDefinition::factory()->create([
        ...$baseAttributes, 'teaching_entry_grading_part_id' => null, 'category' => 'Benotung',
    ]);

    $this->actingAs($this->teacher, 'sanctum');
    $directPartId = $this->postJson('/api/admin/teaching/entry_grading_parts', [
        'teaching_entry_area_id' => $this->area->id, 'direct_entry_definition_id' => $entry->id,
    ])->assertCreated()->json('data.id');

    $this->deleteJson("/api/admin/teaching/entry_grading_parts/{$directPartId}/entries/{$entry->id}")
        ->assertNoContent();

    $this->assertModelExists($entry);
    $this->assertDatabaseMissing('teaching_entry_grading_parts', ['id' => $directPartId]);
    $area = $this->area->fresh();
    expect($entry->fresh()->teaching_entry_grading_part_id)->toBeNull()
        ->and($area->exclude_unassigned_from_grade)->toBeTrue()
        ->and($area->grading_level_weights)->toHaveCount(1)
        ->and($area->grading_level_weights[0]['teaching_entry_grading_part_id'])->toBe($p0->id);

    $normalEntry = TeachingEntryDefinition::factory()->create([
        ...$baseAttributes, 'teaching_entry_grading_part_id' => null, 'category' => 'Benotung',
    ]);
    $this->postJson("/api/admin/teaching/entry_grading_parts/{$p0->id}/entries", [
        'teaching_entry_definition_id' => $normalEntry->id,
    ])->assertOk();
    $this->deleteJson("/api/admin/teaching/entry_grading_parts/{$p0->id}/entries/{$normalEntry->id}")
        ->assertNoContent();
    $this->assertModelExists($p0);
    expect($normalEntry->fresh()->teaching_entry_grading_part_id)->toBeNull();
});

test('legacy post without direct id remains unchanged and does not opt in the area', function () {
    $this->actingAs($this->teacher, 'sanctum');

    $this->postJson('/api/admin/teaching/entry_grading_parts', [
        'teaching_entry_area_id' => $this->area->id, 'name' => '  Klassisch  ', 'weight' => 2,
    ])->assertCreated()
        ->assertJsonPath('data.name', 'Klassisch')
        ->assertJsonPath('data.weight', 2)
        ->assertJsonPath('data.is_direct_grading', false)
        ->assertJsonMissingPath('entry_area')
        ->assertJsonMissingPath('entry_definitions');

    $this->postJson('/api/admin/teaching/entry_grading_parts', [
        'teaching_entry_area_id' => $this->area->id, 'name' => 'Klassisch',
    ])->assertUnprocessable()->assertJsonValidationErrors('name');

    $this->postJson('/api/admin/teaching/entry_grading_parts', [
        'teaching_entry_area_id' => $this->area->id, 'name' => 'Null direkt', 'direct_entry_definition_id' => null,
    ])->assertCreated()->assertJsonPath('data.name', 'Null direkt')->assertJsonPath('data.is_direct_grading', false);

    expect($this->area->fresh()->exclude_unassigned_from_grade)->toBeFalse()
        ->and(TeachingEntryGradingPart::query()->where('is_direct_grading', true)->exists())->toBeFalse();
});

test('previous year import does not copy area opt-in or direct part flags', function () {
    $this->schoolyear->update(['concerns' => '2026/27']);
    $previousSchoolyear = Schoolyear::factory()->create([
        'school_id' => $this->school->id, 'concerns' => '2025/26',
    ]);
    $importTeacher = User::factory()->create([
        'school_id' => $this->school->id, 'schoolyear_id' => $this->schoolyear->id,
    ]);
    $importTeacher->assignRole('teacher');
    $sourceArea = TeachingEntryArea::factory()->create([
        'school_id' => $this->school->id, 'schoolyear_id' => $previousSchoolyear->id,
        'user_id' => $importTeacher->id, 'name' => 'Vorjahresbereich', 'exclude_unassigned_from_grade' => true,
    ]);
    TeachingEntryDefinition::factory()->create([
        'school_id' => $this->school->id, 'schoolyear_id' => $previousSchoolyear->id,
        'user_id' => $importTeacher->id, 'teaching_entry_area_id' => $sourceArea->id,
        'category' => 'Benotung', 'short_name' => 'VA',
    ]);

    $this->actingAs($importTeacher, 'sanctum')
        ->postJson('/api/admin/teaching/entry-area-imports')
        ->assertCreated()
        ->assertJsonPath('data.areas.0.exclude_unassigned_from_grade', false)
        ->assertJsonPath('data.grading_parts.0.is_direct_grading', false);

    $importedArea = TeachingEntryArea::query()
        ->where('user_id', $importTeacher->id)
        ->where('schoolyear_id', $this->schoolyear->id)
        ->where('name', 'Vorjahresbereich')
        ->firstOrFail();

    expect($importedArea->exclude_unassigned_from_grade)->toBeFalse()
        ->and($sourceArea->fresh()->exclude_unassigned_from_grade)->toBeTrue()
        ->and($importedArea->gradingParts()->where('is_direct_grading', true)->exists())->toBeFalse();
});

test('rejects adding a foreign type entry to a grouped part with 422 and leaves assignment unchanged', function (string $groupType, string $entryType) {
    $gId = '18b12f8d-a9a2-4c09-bca4-000000000701';
    $partA = TeachingEntryGradingPart::factory()->create([
        'school_id' => $this->school->id, 'schoolyear_id' => $this->schoolyear->id,
        'user_id' => $this->teacher->id, 'teaching_entry_area_id' => $this->area->id,
        'allowed_entry_types' => 'all', 'grading_group_id' => $gId,
    ]);
    $partB = TeachingEntryGradingPart::factory()->create([
        'school_id' => $this->school->id, 'schoolyear_id' => $this->schoolyear->id,
        'user_id' => $this->teacher->id, 'teaching_entry_area_id' => $this->area->id,
        'allowed_entry_types' => 'all', 'grading_group_id' => $gId,
    ]);
    gradingPartGroupTypeEntryFor($partA, $groupType);
    gradingPartGroupTypeEntryFor($partB, $groupType);
    $this->area->update(['grading_part_groups' => [['id' => $gId, 'name' => 'Gruppe', 'part_ids' => [$partA->id, $partB->id]]]]);

    $entry = gradingPartGroupTypeEntryFor($partA, $entryType, ['teaching_entry_grading_part_id' => null]);
    $entryBefore = $entry->fresh()->getRawOriginal();

    $this->actingAs($this->teacher, 'sanctum')
        ->postJson("/api/admin/teaching/entry_grading_parts/{$partA->id}/entries", [
            'teaching_entry_definition_id' => $entry->id,
        ])->assertUnprocessable()->assertJsonValidationErrors('teaching_entry_definition_id');

    expect($entry->fresh()->getRawOriginal())->toBe($entryBefore)
        ->and($partA->fresh()->entryDefinitions()->count())->toBe(1)
        ->and($partA->fresh()->grading_group_id)->toBe($gId);
})->with([
    'grades entry into points group' => ['points', 'grades'],
    'signs entry into points group' => ['points', 'signs'],
    'points entry into grades group' => ['grades', 'points'],
    'grades entry into signs group' => ['signs', 'grades'],
]);

test('rejects adding a first entry to a child group part when ancestor group would mix with 422 and allows matching entry', function () {
    $pA = TeachingEntryGradingPart::factory()->create([
        'school_id' => $this->school->id, 'schoolyear_id' => $this->schoolyear->id,
        'user_id' => $this->teacher->id, 'teaching_entry_area_id' => $this->area->id,
        'allowed_entry_types' => 'all',
    ]);
    $c1 = TeachingEntryGradingPart::factory()->create([
        'school_id' => $this->school->id, 'schoolyear_id' => $this->schoolyear->id,
        'user_id' => $this->teacher->id, 'teaching_entry_area_id' => $this->area->id,
        'allowed_entry_types' => 'all',
    ]);
    $c2 = TeachingEntryGradingPart::factory()->create([
        'school_id' => $this->school->id, 'schoolyear_id' => $this->schoolyear->id,
        'user_id' => $this->teacher->id, 'teaching_entry_area_id' => $this->area->id,
        'allowed_entry_types' => 'all',
    ]);
    gradingPartGroupTypeEntryFor($pA, 'points');

    $gParent = '18b12f8d-a9a2-4c09-bca4-000000000711';
    $gChild = '18b12f8d-a9a2-4c09-bca4-000000000712';
    $this->actingAs($this->teacher, 'sanctum')
        ->putJson("/api/admin/teaching/entry_areas/{$this->area->id}", [
            'name' => $this->area->name,
            'grading_part_groups' => [
                ['id' => $gChild, 'name' => 'Kind', 'parent_group_id' => $gParent, 'part_ids' => [$c1->id, $c2->id]],
                ['id' => $gParent, 'name' => 'Eltern', 'part_ids' => [$pA->id]],
            ],
        ])->assertOk();

    $gradesEntry = gradingPartGroupTypeEntryFor($pA, 'grades', ['teaching_entry_grading_part_id' => null]);
    $this->postJson("/api/admin/teaching/entry_grading_parts/{$c1->id}/entries", [
        'teaching_entry_definition_id' => $gradesEntry->id,
    ])->assertUnprocessable()->assertJsonValidationErrors('teaching_entry_definition_id');
    expect($gradesEntry->fresh()->teaching_entry_grading_part_id)->toBeNull()
        ->and($c1->fresh()->entryDefinitions()->count())->toBe(0);

    $pointsEntry = gradingPartGroupTypeEntryFor($pA, 'points', ['teaching_entry_grading_part_id' => null]);
    $this->postJson("/api/admin/teaching/entry_grading_parts/{$c1->id}/entries", [
        'teaching_entry_definition_id' => $pointsEntry->id,
    ])->assertOk()->assertJsonPath('data.teaching_entry_grading_part_id', $c1->id);
    expect($pointsEntry->fresh()->teaching_entry_grading_part_id)->toBe($c1->id);
});

test('allows matching entry additions to grouped parts and entry removal from legacy mixed groups', function () {
    $p1 = TeachingEntryGradingPart::factory()->create([
        'school_id' => $this->school->id, 'schoolyear_id' => $this->schoolyear->id,
        'user_id' => $this->teacher->id, 'teaching_entry_area_id' => $this->area->id,
        'allowed_entry_types' => 'all',
    ]);
    $p2 = TeachingEntryGradingPart::factory()->create([
        'school_id' => $this->school->id, 'schoolyear_id' => $this->schoolyear->id,
        'user_id' => $this->teacher->id, 'teaching_entry_area_id' => $this->area->id,
        'allowed_entry_types' => 'all',
    ]);
    gradingPartGroupTypeEntryFor($p1, 'points');

    $gId = '18b12f8d-a9a2-4c09-bca4-000000000721';
    $this->actingAs($this->teacher, 'sanctum')
        ->putJson("/api/admin/teaching/entry_areas/{$this->area->id}", [
            'name' => $this->area->name,
            'grading_part_groups' => [['id' => $gId, 'name' => 'Punkte', 'part_ids' => [$p1->id, $p2->id]]],
        ])->assertOk();

    $extraPoints = gradingPartGroupTypeEntryFor($p1, 'points', ['teaching_entry_grading_part_id' => null]);
    $this->postJson("/api/admin/teaching/entry_grading_parts/{$p2->id}/entries", [
        'teaching_entry_definition_id' => $extraPoints->id,
    ])->assertOk()->assertJsonPath('data.teaching_entry_grading_part_id', $p2->id);

    $mId = '18b12f8d-a9a2-4c09-bca4-000000000722';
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
    $mixedPoint = gradingPartGroupTypeEntryFor($m1, 'points');
    gradingPartGroupTypeEntryFor($m2, 'grades');
    $this->area->update(['grading_part_groups' => [
        ['id' => $gId, 'name' => 'Punkte', 'part_ids' => [$p1->id, $p2->id]],
        ['id' => $mId, 'name' => 'Alt gemischt', 'part_ids' => [$m1->id, $m2->id]],
    ]]);

    $this->deleteJson("/api/admin/teaching/entry_grading_parts/{$m1->id}/entries/{$mixedPoint->id}")->assertNoContent();
    expect($mixedPoint->fresh()->teaching_entry_grading_part_id)->toBeNull();

    $extraGrades = gradingPartGroupTypeEntryFor($m2, 'grades', ['teaching_entry_grading_part_id' => null]);
    $this->postJson("/api/admin/teaching/entry_grading_parts/{$m2->id}/entries", [
        'teaching_entry_definition_id' => $extraGrades->id,
    ])->assertOk()->assertJsonPath('data.teaching_entry_grading_part_id', $m2->id);
});

test('rejects switching an adjustment part to normal mode when its entries would mix a homogeneous group with 422', function () {
    $p1 = TeachingEntryGradingPart::factory()->create([
        'school_id' => $this->school->id, 'schoolyear_id' => $this->schoolyear->id,
        'user_id' => $this->teacher->id, 'teaching_entry_area_id' => $this->area->id,
        'points_assessment_mode' => 'individual',
    ]);
    $p2 = TeachingEntryGradingPart::factory()->create([
        'school_id' => $this->school->id, 'schoolyear_id' => $this->schoolyear->id,
        'user_id' => $this->teacher->id, 'teaching_entry_area_id' => $this->area->id,
        'points_assessment_mode' => 'sign_adjust',
    ]);
    gradingPartGroupTypeEntryFor($p1, 'grades');
    gradingPartGroupTypeEntryFor($p2, 'signs');

    $gId = '18b12f8d-a9a2-4c09-bca4-000000000731';
    $this->actingAs($this->teacher, 'sanctum')
        ->putJson("/api/admin/teaching/entry_areas/{$this->area->id}", [
            'name' => $this->area->name,
            'grading_part_groups' => [['id' => $gId, 'name' => 'Noten mit Anpassung', 'part_ids' => [$p1->id, $p2->id]]],
        ])->assertOk();

    $this->putJson("/api/admin/teaching/entry_grading_parts/{$p2->id}", [
        'name' => $p2->name,
        'points_assessment_mode' => 'individual',
    ])->assertUnprocessable()->assertJsonValidationErrors('points_assessment_mode');

    expect($p2->fresh()->points_assessment_mode)->toBe('sign_adjust')
        ->and($p1->fresh()->grading_group_id)->toBe($gId)
        ->and($p2->fresh()->grading_group_id)->toBe($gId);
});

test('rejects switching an adjustment part to normal mode when entries stay mixed in a legacy group with 422', function () {
    $gId = '18b12f8d-a9a2-4c09-bca4-000000000732';
    $attributes = [
        'school_id' => $this->school->id, 'schoolyear_id' => $this->schoolyear->id,
        'user_id' => $this->teacher->id, 'teaching_entry_area_id' => $this->area->id,
        'grading_group_id' => $gId,
    ];
    $p1 = TeachingEntryGradingPart::factory()->create([...$attributes, 'points_assessment_mode' => 'individual']);
    $p2 = TeachingEntryGradingPart::factory()->create([...$attributes, 'points_assessment_mode' => 'individual']);
    $p3 = TeachingEntryGradingPart::factory()->create([...$attributes, 'points_assessment_mode' => 'sign_adjust']);
    gradingPartGroupTypeEntryFor($p1, 'grades');
    gradingPartGroupTypeEntryFor($p2, 'points');
    gradingPartGroupTypeEntryFor($p3, 'signs');
    $this->area->update(['grading_part_groups' => [['id' => $gId, 'name' => 'Alt gemischt', 'part_ids' => [$p1->id, $p2->id, $p3->id]]]]);

    $this->actingAs($this->teacher, 'sanctum')
        ->putJson("/api/admin/teaching/entry_grading_parts/{$p3->id}", [
            'name' => $p3->name,
            'points_assessment_mode' => 'individual',
        ])->assertUnprocessable()->assertJsonValidationErrors('points_assessment_mode');

    expect($p3->fresh()->points_assessment_mode)->toBe('sign_adjust');
});

test('allows switching an adjustment part to normal mode when group stays homogeneous or part is ungrouped', function () {
    $s1 = TeachingEntryGradingPart::factory()->create([
        'school_id' => $this->school->id, 'schoolyear_id' => $this->schoolyear->id,
        'user_id' => $this->teacher->id, 'teaching_entry_area_id' => $this->area->id,
        'points_assessment_mode' => 'individual',
    ]);
    $s2 = TeachingEntryGradingPart::factory()->create([
        'school_id' => $this->school->id, 'schoolyear_id' => $this->schoolyear->id,
        'user_id' => $this->teacher->id, 'teaching_entry_area_id' => $this->area->id,
        'points_assessment_mode' => 'sign_adjust',
    ]);
    gradingPartGroupTypeEntryFor($s1, 'signs');
    gradingPartGroupTypeEntryFor($s2, 'signs');

    $u = TeachingEntryGradingPart::factory()->create([
        'school_id' => $this->school->id, 'schoolyear_id' => $this->schoolyear->id,
        'user_id' => $this->teacher->id, 'teaching_entry_area_id' => $this->area->id,
        'points_assessment_mode' => 'sign_adjust',
    ]);
    $v = TeachingEntryGradingPart::factory()->create([
        'school_id' => $this->school->id, 'schoolyear_id' => $this->schoolyear->id,
        'user_id' => $this->teacher->id, 'teaching_entry_area_id' => $this->area->id,
        'points_assessment_mode' => 'individual',
    ]);
    gradingPartGroupTypeEntryFor($u, 'signs');
    gradingPartGroupTypeEntryFor($v, 'grades');

    $gId = '18b12f8d-a9a2-4c09-bca4-000000000741';
    $this->actingAs($this->teacher, 'sanctum')
        ->putJson("/api/admin/teaching/entry_areas/{$this->area->id}", [
            'name' => $this->area->name,
            'grading_part_groups' => [['id' => $gId, 'name' => 'Zeichen mit Anpassung', 'part_ids' => [$s1->id, $s2->id]]],
        ])->assertOk();

    $this->putJson("/api/admin/teaching/entry_grading_parts/{$s2->id}", [
        'name' => $s2->name,
        'points_assessment_mode' => 'individual',
    ])->assertOk()->assertJsonPath('data.points_assessment_mode', 'individual');

    $this->putJson("/api/admin/teaching/entry_grading_parts/{$u->id}", [
        'name' => $u->name,
        'points_assessment_mode' => 'individual',
    ])->assertOk()->assertJsonPath('data.points_assessment_mode', 'individual');

    expect($s2->fresh()->points_assessment_mode)->toBe('individual')
        ->and($u->fresh()->points_assessment_mode)->toBe('individual')
        ->and($u->fresh()->grading_group_id)->toBeNull();
});

function gradingPartGroupTypeEntryFor(TeachingEntryGradingPart $part, string $type, array $overrides = []): TeachingEntryDefinition
{
    static $sequence = 0;
    $sequence++;
    $mode = match ($type) {
        'points' => 'points',
        'signs' => 'plus_minus',
        default => 'fixed',
    };

    return TeachingEntryDefinition::factory()->create([
        'school_id' => $part->school_id,
        'schoolyear_id' => $part->schoolyear_id,
        'user_id' => $part->user_id,
        'teaching_entry_area_id' => $part->teaching_entry_area_id,
        'teaching_entry_grading_part_id' => $part->id,
        'short_name' => 'G'.$sequence,
        'category' => 'Benotung',
        'has_properties' => true,
        'properties_mode' => $mode,
        'maximum_points' => $type === 'points' ? 20 : null,
        'fixed_properties' => $type === 'grades' ? ['1', '2', '3', '4', '5'] : [],
        ...$overrides,
    ]);
}
