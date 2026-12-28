<?php

use App\Models\Licence;
use App\Models\School;
use App\Models\SchoolTool;
use App\Models\Schoolyear;
use App\Models\TeachingCourse;
use App\Models\TeachingEntryArea;
use App\Models\TeachingEntryDefinition;
use App\Models\TeachingEntryGradingPart;
use App\Models\User;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Database\Schema\Grammars\SQLiteGrammar;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Fluent;
use Illuminate\Support\Str;
use Spatie\Permission\Models\Role;

trait RefreshTeachingEntryAreaDatabase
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

uses(RefreshTeachingEntryAreaDatabase::class);

test('purpose changes remove only adjustment context weights and reject reweighting while preserving inner weights', function (bool $nested) {
    $area = teachingEntryAreaFor($this->teacher, $this->schoolyear, 'Anpassung');
    $attributes = ['school_id' => $this->school->id, 'schoolyear_id' => $this->schoolyear->id, 'user_id' => $this->teacher->id, 'teaching_entry_area_id' => $area->id];
    $basis = '18b12f8d-a9a2-4c09-bca4-664e89c6c941';
    $outer = '18b12f8d-a9a2-4c09-bca4-664e89c6c942';
    $parts = TeachingEntryGradingPart::factory()->count(2)->create([...$attributes, 'grading_group_id' => $basis]);
    $adjustment = TeachingEntryGradingPart::factory()->create([...$attributes, 'grading_group_id' => $nested ? $outer : null]);
    TeachingEntryDefinition::factory()->create([...$attributes, 'teaching_entry_grading_part_id' => $adjustment->id, 'category' => 'Benotung', 'has_properties' => true, 'properties_mode' => 'plus_minus']);
    $inner = [['teaching_entry_grading_part_id' => $parts[0]->id, 'weight' => 45], ['teaching_entry_grading_part_id' => $parts[1]->id, 'weight' => 55]];
    $pair = [['grading_group_id' => $basis, 'weight' => 2], ['teaching_entry_grading_part_id' => $adjustment->id, 'weight' => 1]];
    $groups = [['id' => $basis, 'name' => 'Basisnote', 'parent_group_id' => $nested ? $outer : null, 'weights' => $inner]];
    if ($nested) {
        $groups[] = ['id' => $outer, 'name' => 'Gesamtnote', 'weights' => $pair];
    }
    $higher = [['grading_group_id' => $outer, 'weight' => 3]];
    $area->update(['grading_part_groups' => $groups, 'grading_level_weights' => $nested ? $higher : $pair]);
    $this->actingAs($this->teacher, 'sanctum')->putJson("/api/admin/teaching/entry_grading_parts/{$adjustment->id}", ['name' => $adjustment->name, 'points_assessment_mode' => 'sign_adjust'])->assertOk()->assertJsonPath('entry_area.id', $area->id)->assertJsonPath('entry_area.entry_count', 1);
    $area->refresh();
    expect($area->grading_part_groups[0]['weights'])->toEqual($inner);
    if ($nested) {
        expect($area->grading_part_groups[1])->not->toHaveKey('weights');
        expect($area->grading_level_weights)->toEqual($higher);
    } else {
        expect($area->grading_level_weights)->toBeNull();
    }
    $apiPair = [['group_id' => $basis, 'weight' => 2], ['part_id' => $adjustment->id, 'weight' => 1]];
    $field = $nested ? 'grading_group_weights' : 'grading_level_weights';
    $configuration = $nested ? ['group_id' => $outer, 'weights' => $apiPair] : $apiPair;
    $this->putJson("/api/admin/teaching/entry_areas/{$area->id}", ['name' => $area->name, $field => $configuration])->assertUnprocessable()->assertJsonValidationErrors($field);
    $this->putJson("/api/admin/teaching/entry_areas/{$area->id}", ['name' => $area->name, 'grading_group_weights' => ['group_id' => $basis, 'weights' => [['part_id' => $parts[0]->id, 'weight' => 40], ['part_id' => $parts[1]->id, 'weight' => 60]]]])->assertOk();
})->with([false, true]);

test('legacy adjustment weights are hidden on read and only the mutated context is cleaned', function () {
    $area = teachingEntryAreaFor($this->teacher, $this->schoolyear, 'Altbestand');
    $attributes = ['school_id' => $this->school->id, 'schoolyear_id' => $this->schoolyear->id, 'user_id' => $this->teacher->id, 'teaching_entry_area_id' => $area->id, 'points_assessment_mode' => 'sign_adjust'];
    $first = '18b12f8d-a9a2-4c09-bca4-664e89c6c941';
    $second = '18b12f8d-a9a2-4c09-bca4-664e89c6c942';
    $firstParts = TeachingEntryGradingPart::factory()->count(2)->create([...$attributes, 'grading_group_id' => $first]);
    $secondParts = TeachingEntryGradingPart::factory()->count(2)->create([...$attributes, 'grading_group_id' => $second]);
    $weights = fn ($parts): array => $parts->map(fn ($part): array => ['teaching_entry_grading_part_id' => $part->id, 'weight' => 1])->all();
    $groups = [['id' => $first, 'name' => 'Erste', 'weights' => $weights($firstParts)], ['id' => $second, 'name' => 'Zweite', 'weights' => $weights($secondParts)]];
    $higher = [['grading_group_id' => $first, 'weight' => 2], ['grading_group_id' => $second, 'weight' => 1]];
    $area->update(['grading_part_groups' => $groups, 'grading_level_weights' => $higher]);
    $this->actingAs($this->teacher, 'sanctum')->getJson('/api/admin/teaching/entry_areas')->assertOk()->assertJsonMissingPath('data.0.grading_part_groups.0.weights')->assertJsonMissingPath('data.0.grading_part_groups.1.weights');
    expect($area->fresh()->grading_part_groups)->toEqual($groups);
    $submitted = [['id' => $first, 'name' => 'Umbenannt', 'part_ids' => $firstParts->pluck('id')->all()], ['id' => $second, 'name' => 'Zweite', 'part_ids' => $secondParts->pluck('id')->all()]];
    $this->putJson("/api/admin/teaching/entry_areas/{$area->id}", ['name' => $area->name, 'grading_part_groups' => $submitted])->assertOk();
    expect($area->fresh()->grading_part_groups[0])->not->toHaveKey('weights');
    expect($area->fresh()->grading_part_groups[1]['weights'])->toEqual($groups[1]['weights']);
    expect($area->fresh()->grading_level_weights)->toEqual($higher);
});

test('adjustment purpose requires exactly one direct non adjustment target', function (string $kind, int $targets, bool $nested, bool $valid) {
    $area = teachingEntryAreaFor($this->teacher, $this->schoolyear, 'Anpassung');
    $attributes = ['school_id' => $this->school->id, 'schoolyear_id' => $this->schoolyear->id, 'user_id' => $this->teacher->id, 'teaching_entry_area_id' => $area->id];
    $parent = $nested ? '18b12f8d-a9a2-4c09-bca4-664e89c6c941' : null;
    $targetGroup = '18b12f8d-a9a2-4c09-bca4-664e89c6c942';
    $groups = $nested ? [['id' => $parent, 'name' => 'Eltern']] : [];
    $part = TeachingEntryGradingPart::factory()->create([...$attributes, 'grading_group_id' => $parent]);
    TeachingEntryDefinition::factory()->create([...$attributes, 'teaching_entry_grading_part_id' => $part->id,
        'category' => 'Benotung', 'has_properties' => true, 'properties_mode' => 'plus_minus']);
    if ($kind === 'group') {
        $groups[] = ['id' => $targetGroup, 'name' => 'Basisnote', 'parent_group_id' => $parent];
        TeachingEntryGradingPart::factory()->count($targets)->create([...$attributes, 'grading_group_id' => $targetGroup]);
    } else {
        TeachingEntryGradingPart::factory()->count($targets)->create([...$attributes, 'grading_group_id' => $parent,
            'points_assessment_mode' => $kind === 'double' ? 'sign_adjust' : 'individual']);
    }
    $area->update(['grading_part_groups' => $groups]);
    $response = $this->actingAs($this->teacher, 'sanctum')->putJson("/api/admin/teaching/entry_grading_parts/{$part->id}", ['name' => $part->name, 'points_assessment_mode' => 'sign_adjust']);
    if ($valid) {
        $response->assertOk()->assertJsonPath('data.points_assessment_mode', 'sign_adjust');
    } else {
        $response->assertUnprocessable()->assertJsonValidationErrors('points_assessment_mode');
        expect($part->fresh()->points_assessment_mode)->not->toBe('sign_adjust');
    }
})->with([
    ['parts', 1, false, true], ['parts', 2, false, false], ['parts', 0, false, false],
    ['group', 6, false, true], ['double', 1, false, false],
    ['parts', 1, true, true], ['parts', 2, true, false], ['group', 6, true, true], ['double', 1, true, false],
]);

test('group mutations and adding a part cannot break a valid adjustment pair but deletion stays available', function () {
    $area = teachingEntryAreaFor($this->teacher, $this->schoolyear, 'Anpassung');
    $attributes = ['school_id' => $this->school->id, 'schoolyear_id' => $this->schoolyear->id, 'user_id' => $this->teacher->id, 'teaching_entry_area_id' => $area->id];
    $basis = '18b12f8d-a9a2-4c09-bca4-664e89c6c941';
    $outer = '18b12f8d-a9a2-4c09-bca4-664e89c6c942';
    $parts = TeachingEntryGradingPart::factory()->count(2)->create([...$attributes, 'grading_group_id' => $basis]);
    $adjustment = TeachingEntryGradingPart::factory()->create([...$attributes, 'points_assessment_mode' => 'sign_adjust']);
    $area->update(['grading_part_groups' => [['id' => $basis, 'name' => 'Basisnote']]]);
    $url = "/api/admin/teaching/entry_areas/{$area->id}";
    $this->actingAs($this->teacher, 'sanctum');
    $this->putJson($url, ['name' => $area->name, 'grading_part_groups' => []])->assertUnprocessable()->assertJsonValidationErrors('grading_part_groups');
    $this->putJson($url, ['name' => $area->name, 'grading_part_groups' => [['id' => $outer, 'name' => 'Drei', 'part_ids' => [$parts[0]->id, $parts[1]->id, $adjustment->id]]]])->assertUnprocessable();
    $this->postJson('/api/admin/teaching/entry_grading_parts', ['teaching_entry_area_id' => $area->id, 'name' => 'Dritte Note', 'weight' => 1])->assertUnprocessable();
    $groups = [['id' => $basis, 'name' => 'Basisnote', 'part_ids' => $parts->pluck('id')->all(), 'parent_group_id' => $outer], ['id' => $outer, 'name' => 'Gesamtnote', 'part_ids' => [$adjustment->id]]];
    $this->putJson($url, ['name' => $area->name, 'grading_part_groups' => $groups])->assertOk();
    $this->putJson($url, ['name' => $area->name, 'grading_part_groups' => [$groups[0]]])->assertUnprocessable();
    $this->deleteJson("/api/admin/teaching/entry_grading_parts/{$adjustment->id}")->assertNoContent();
});

test('legacy adjustment errors allow unrelated edits and a scoped structural repair', function () {
    $area = teachingEntryAreaFor($this->teacher, $this->schoolyear, 'Altbestand');
    $attributes = ['school_id' => $this->school->id, 'schoolyear_id' => $this->schoolyear->id, 'user_id' => $this->teacher->id, 'teaching_entry_area_id' => $area->id];
    $adjustment = TeachingEntryGradingPart::factory()->create([...$attributes, 'points_assessment_mode' => 'sign_adjust']);
    $parts = TeachingEntryGradingPart::factory()->count(2)->create($attributes);
    $url = "/api/admin/teaching/entry_areas/{$area->id}";
    $this->actingAs($this->teacher, 'sanctum')->putJson($url, ['name' => 'Umbenannt'])->assertOk();
    $this->putJson("/api/admin/teaching/entry_grading_parts/{$adjustment->id}", ['name' => 'Mitarbeit'])->assertOk();
    $this->putJson($url, ['name' => 'Umbenannt', 'grading_part_groups' => []])->assertOk();
    $this->putJson($url, ['name' => 'Umbenannt', 'grading_part_groups' => [['id' => '18b12f8d-a9a2-4c09-bca4-664e89c6c941', 'name' => 'Basisnote', 'part_ids' => $parts->pluck('id')->map(fn (int $id): string => (string) $id)->all()]]])->assertOk();
    expect($adjustment->fresh()->points_assessment_mode)->toBe('sign_adjust');
});

test('legacy ambiguity can be reduced step by step without creating another invalid adjustment', function () {
    $area = teachingEntryAreaFor($this->teacher, $this->schoolyear, 'Altbestand');
    $attributes = ['school_id' => $this->school->id, 'schoolyear_id' => $this->schoolyear->id, 'user_id' => $this->teacher->id, 'teaching_entry_area_id' => $area->id];
    $parts = TeachingEntryGradingPart::factory()->count(2)->create([...$attributes, 'points_assessment_mode' => 'sign_adjust']);
    $base = TeachingEntryGradingPart::factory()->create($attributes);
    $this->actingAs($this->teacher, 'sanctum')->putJson("/api/admin/teaching/entry_grading_parts/{$parts[0]->id}", ['name' => $parts[0]->name, 'points_assessment_mode' => 'plus_minus'])->assertOk();
    $this->putJson("/api/admin/teaching/entry_areas/{$area->id}", ['name' => $area->name, 'grading_part_groups' => [['id' => '18b12f8d-a9a2-4c09-bca4-664e89c6c941', 'name' => 'Basisnote', 'part_ids' => [$parts[0]->id, $base->id]]]])->assertOk();
    expect($parts[1]->fresh()->points_assessment_mode)->toBe('sign_adjust');
});

test('adjustment siblings are scoped to the owned area and target deletion remains authorized', function () {
    $area = teachingEntryAreaFor($this->teacher, $this->schoolyear, 'Anpassung');
    $attributes = ['school_id' => $this->school->id, 'schoolyear_id' => $this->schoolyear->id, 'user_id' => $this->teacher->id, 'teaching_entry_area_id' => $area->id];
    $part = TeachingEntryGradingPart::factory()->create($attributes);
    $target = TeachingEntryGradingPart::factory()->create($attributes);
    TeachingEntryGradingPart::factory()->create([...$attributes, 'user_id' => $this->otherTeacher->id]);
    TeachingEntryDefinition::factory()->create([...$attributes, 'teaching_entry_grading_part_id' => $part->id, 'category' => 'Benotung', 'has_properties' => true, 'properties_mode' => 'plus_minus']);
    $this->actingAs($this->teacher, 'sanctum')->putJson("/api/admin/teaching/entry_grading_parts/{$part->id}", ['name' => $part->name, 'points_assessment_mode' => 'sign_adjust'])->assertOk();
    $this->deleteJson("/api/admin/teaching/entry_grading_parts/{$target->id}")->assertNoContent();
    $this->getJson('/api/admin/teaching/entry_grading_parts')->assertOk()->assertJsonCount(1, 'data');
});

test('requires two direct children when forming a group and retains singleton legacy data', function (string $selection) {
    $area = teachingEntryAreaFor($this->teacher, $this->schoolyear, 'Mindestgröße');
    $basisId = '18b12f8d-a9a2-4c09-bca4-664e89c6c941';
    $outerId = '18b12f8d-a9a2-4c09-bca4-664e89c6c942';
    $parts = TeachingEntryGradingPart::factory()->count(3)->create(['school_id' => $this->school->id, 'schoolyear_id' => $this->schoolyear->id, 'user_id' => $this->teacher->id, 'teaching_entry_area_id' => $area->id]);
    $parts[0]->update(['grading_group_id' => $basisId]);
    $parts[1]->update(['grading_group_id' => $basisId]);
    $area->update(['grading_part_groups' => [['id' => $basisId, 'name' => 'Basisnote']]]);
    $basis = ['id' => $basisId, 'name' => 'Basisnote', 'part_ids' => [$parts[0]->id, $parts[1]->id]];
    if ($selection === 'group') {
        $basis['parent_group_id'] = $outerId;
    }
    $outer = ['id' => $outerId, 'name' => 'Neue Gruppe', 'part_ids' => $selection === 'part' ? [$parts[2]->id] : []];
    $url = "/api/admin/teaching/entry_areas/{$area->id}";
    $this->actingAs($this->teacher, 'sanctum')->putJson($url, ['name' => $area->name, 'grading_part_groups' => [$basis, $outer]])->assertUnprocessable();
    expect($area->fresh()->grading_part_groups)->toHaveCount(1);
    $basis['parent_group_id'] = $outerId;
    $outer['part_ids'] = [$parts[2]->id];
    $this->putJson($url, ['name' => $area->name, 'grading_part_groups' => [$basis, $outer]])->assertOk();
    $this->putJson($url, ['name' => $area->name, 'grading_part_groups' => [$basis, [...$outer, 'part_ids' => []]]])->assertUnprocessable();
})->with(['part', 'group']);

test('nests complete groups and weights only direct children without losing inner ratios', function () {
    $area = teachingEntryAreaFor($this->teacher, $this->schoolyear, 'Hierarchie');
    $basisId = '18b12f8d-a9a2-4c09-bca4-664e89c6c941';
    $outerId = '18b12f8d-a9a2-4c09-bca4-664e89c6c942';
    $parts = TeachingEntryGradingPart::factory()->count(3)->create(['school_id' => $this->school->id, 'schoolyear_id' => $this->schoolyear->id, 'user_id' => $this->teacher->id, 'teaching_entry_area_id' => $area->id]);
    $parts[0]->update(['grading_group_id' => $basisId]);
    $parts[1]->update(['grading_group_id' => $basisId]);
    $inner = [['teaching_entry_grading_part_id' => $parts[0]->id, 'weight' => 40], ['teaching_entry_grading_part_id' => $parts[1]->id, 'weight' => 60]];
    $area->update(['grading_part_groups' => [['id' => $basisId, 'name' => 'Basisnote', 'weights' => $inner]]]);
    $inner = $area->fresh()->grading_part_groups[0]['weights'];
    $url = "/api/admin/teaching/entry_areas/{$area->id}";
    $groups = [['id' => $basisId, 'name' => 'Basisnote', 'parent_group_id' => $outerId, 'part_ids' => [$parts[0]->id, $parts[1]->id]],
        ['id' => $outerId, 'name' => 'Gesamtnote', 'part_ids' => [$parts[2]->id]]];
    $this->actingAs($this->teacher, 'sanctum')->putJson($url, ['name' => $area->name, 'grading_part_groups' => $groups])->assertOk()
        ->assertJsonPath('data.grading_part_groups.0.parent_group_id', $outerId)->assertJsonPath('data.grading_part_groups.1.child_group_ids', [$basisId]);
    expect($area->fresh()->grading_part_groups[0]['weights'])->toBe($inner);
    $this->putJson($url, ['name' => $area->name, 'grading_group_weights' => ['group_id' => $outerId, 'weights' => [['group_id' => $basisId, 'weight' => '1,5'], ['part_id' => $parts[2]->id, 'weight' => '1,3']]]])->assertOk();
    expect($area->fresh()->grading_part_groups[0]['weights'])->toBe($inner);
    $this->putJson($url, ['name' => $area->name, 'grading_group_weights' => ['group_id' => $outerId, 'weights' => [['part_id' => $parts[0]->id, 'weight' => 1], ['part_id' => $parts[2]->id, 'weight' => 1]]]])->assertUnprocessable();
    $this->putJson($url, ['name' => $area->name, 'grading_level_weights' => [['group_id' => $outerId, 'weight' => 2]]])->assertOk();
    $this->putJson($url, ['name' => $area->name, 'grading_level_weights' => [['group_id' => $basisId, 'weight' => 1], ['group_id' => $outerId, 'weight' => 1]]])->assertUnprocessable();
    $groups[0]['parent_group_id'] = null;
    $this->putJson($url, ['name' => $area->name, 'grading_part_groups' => [$groups[0]]])->assertOk()->assertJsonPath('data.grading_level_weights', null);
    expect($parts[2]->fresh()->grading_group_id)->toBeNull();
    expect($area->fresh()->grading_part_groups[0]['weights'])->toBe($inner);
});

test('rejects cyclic self and foreign group parents atomically', function (string $invalid) {
    $area = teachingEntryAreaFor($this->teacher, $this->schoolyear, 'Hierarchie');
    $first = '18b12f8d-a9a2-4c09-bca4-664e89c6c941';
    $second = '18b12f8d-a9a2-4c09-bca4-664e89c6c942';
    $third = '18b12f8d-a9a2-4c09-bca4-664e89c6c943';
    $parts = TeachingEntryGradingPart::factory()->count(4)->create(['school_id' => $this->school->id, 'schoolyear_id' => $this->schoolyear->id, 'user_id' => $this->teacher->id, 'teaching_entry_area_id' => $area->id]);
    $groups = [['id' => $first, 'name' => 'Erste', 'part_ids' => [$parts[0]->id, $parts[1]->id], 'parent_group_id' => $second], ['id' => $second, 'name' => 'Zweite', 'part_ids' => [$parts[2]->id, $parts[3]->id]]];
    if ($invalid === 'cycle') {
        $groups[1]['parent_group_id'] = $first;
    } elseif ($invalid === 'self') {
        $groups[0]['parent_group_id'] = $first;
    } else {
        $groups[0]['parent_group_id'] = $third;
    }
    $this->actingAs($this->teacher, 'sanctum')->putJson("/api/admin/teaching/entry_areas/{$area->id}", ['name' => 'Geändert', 'grading_part_groups' => $groups])->assertUnprocessable()->assertJsonValidationErrors('grading_part_groups');
    expect($area->fresh()->name)->toBe('Hierarchie')->and($area->fresh()->grading_part_groups)->toBeNull();
})->with(['cycle', 'self', 'foreign']);

test('stores and removes outer weights independently of inner group weights', function () {
    $area = teachingEntryAreaFor($this->teacher, $this->schoolyear, 'Ebenen');
    $groupId = '18b12f8d-a9a2-4c09-bca4-664e89c6c941';
    $parts = TeachingEntryGradingPart::factory()->count(3)->create(['school_id' => $this->school->id, 'schoolyear_id' => $this->schoolyear->id, 'user_id' => $this->teacher->id, 'teaching_entry_area_id' => $area->id]);
    $parts[0]->update(['grading_group_id' => $groupId]);
    $inner = [['teaching_entry_grading_part_id' => $parts[0]->id, 'weight' => 1.5]];
    $area->update(['grading_part_groups' => [['id' => $groupId, 'name' => 'Basisnote', 'weights' => $inner]]]);
    $inner = $area->fresh()->grading_part_groups[0]['weights'];
    $url = "/api/admin/teaching/entry_areas/{$area->id}";
    $weights = [['group_id' => $groupId, 'weight' => '1,5'], ['part_id' => $parts[1]->id, 'weight' => '1,3'], ['part_id' => $parts[2]->id, 'weight' => 2]];
    $this->actingAs($this->teacher, 'sanctum')->putJson($url, ['name' => $area->name, 'grading_level_weights' => $weights])->assertOk()
        ->assertJsonPath('data.grading_level_weights.0.weight', 1.5)->assertJsonPath('data.grading_level_weights.1.part_id', $parts[1]->id);
    $this->getJson('/api/admin/teaching/entry_areas')->assertOk()->assertJsonPath('data.0.grading_level_weights.1.weight', 1.3);
    expect($area->fresh()->grading_part_groups[0]['weights'])->toBe($inner);
    $outer = $area->fresh()->grading_level_weights;
    $this->putJson($url, ['name' => $area->name, 'grading_group_weights' => ['group_id' => $groupId, 'weights' => null]])->assertOk();
    expect($area->fresh()->grading_level_weights)->toBe($outer);
    $this->putJson($url, ['name' => $area->name, 'grading_level_weights' => null])->assertOk()->assertJsonPath('data.grading_level_weights', null);
    $this->getJson('/api/admin/teaching/entry_areas')->assertOk()->assertJsonPath('data.0.grading_level_weights', null);
    expect($parts[1]->fresh()->weight)->toBe($parts[1]->weight);
});

test('rejects invalid outer membership without replacing existing configuration', function (string $invalid) {
    $area = teachingEntryAreaFor($this->teacher, $this->schoolyear, 'Ebenen');
    $groupId = '18b12f8d-a9a2-4c09-bca4-664e89c6c941';
    $parts = TeachingEntryGradingPart::factory()->count(2)->create(['school_id' => $this->school->id, 'schoolyear_id' => $this->schoolyear->id, 'user_id' => $this->teacher->id, 'teaching_entry_area_id' => $area->id]);
    $parts[0]->update(['grading_group_id' => $groupId]);
    $area->update(['grading_part_groups' => [['id' => $groupId, 'name' => 'Basisnote']]]);
    $weights = [['group_id' => $groupId, 'weight' => 1], ['part_id' => $parts[1]->id, 'weight' => 1]];
    if ($invalid === 'member') {
        $weights[0] = ['part_id' => $parts[0]->id, 'weight' => 1];
    } elseif ($invalid === 'missing') {
        array_pop($weights);
    } elseif ($invalid === 'duplicate') {
        $weights[] = $weights[1];
    } elseif ($invalid === 'foreign') {
        $weights[1]['part_id'] = TeachingEntryGradingPart::factory()->create(['user_id' => $this->otherTeacher->id])->id;
    } elseif ($invalid === 'group') {
        $weights[0]['group_id'] = '18b12f8d-a9a2-4c09-bca4-664e89c6c942';
    } else {
        $weights[1]['weight'] = $invalid;
    }
    $this->actingAs($this->teacher, 'sanctum')->putJson("/api/admin/teaching/entry_areas/{$area->id}", ['name' => $area->name, 'grading_level_weights' => $weights])->assertUnprocessable();
    expect($area->fresh()->grading_level_weights)->toBeNull();
})->with(['member', 'missing', 'duplicate', 'foreign', 'group', '0', '-1', 'Infinity']);

test('clears outer configuration on reparenting and hides stale weights after deletion', function () {
    $area = teachingEntryAreaFor($this->teacher, $this->schoolyear, 'Ebenen');
    $groupId = '18b12f8d-a9a2-4c09-bca4-664e89c6c941';
    $parts = TeachingEntryGradingPart::factory()->count(2)->create(['school_id' => $this->school->id, 'schoolyear_id' => $this->schoolyear->id, 'user_id' => $this->teacher->id, 'teaching_entry_area_id' => $area->id]);
    $area->update(['grading_level_weights' => $parts->map(fn ($part) => ['teaching_entry_grading_part_id' => $part->id, 'weight' => 1.5])->all()]);
    $url = "/api/admin/teaching/entry_areas/{$area->id}";
    $this->actingAs($this->teacher, 'sanctum')->putJson($url, ['name' => $area->name, 'grading_part_groups' => [['id' => $groupId, 'name' => 'Basisnote', 'part_ids' => [$parts[0]->id, $parts[1]->id]]]])->assertOk()->assertJsonPath('data.grading_level_weights', null);
    expect($area->fresh()->grading_level_weights)->toBeNull();
    $area->update(['grading_level_weights' => [['grading_group_id' => $groupId, 'weight' => 2], ['teaching_entry_grading_part_id' => $parts[1]->id, 'weight' => 1]]]);
    $this->deleteJson("/api/admin/teaching/entry_grading_parts/{$parts[1]->id}")->assertNoContent();
    $this->getJson('/api/admin/teaching/entry_areas')->assertOk()->assertJsonPath('data.0.grading_level_weights', null);
    expect($area->fresh()->grading_level_weights)->toBeNull();
});

test('saves reloads and removes relative group weights without changing parts or other groups', function () {
    $area = teachingEntryAreaFor($this->teacher, $this->schoolyear, 'Gewichte');
    $parts = TeachingEntryGradingPart::factory()->count(4)->create(['school_id' => $this->school->id, 'schoolyear_id' => $this->schoolyear->id, 'user_id' => $this->teacher->id, 'teaching_entry_area_id' => $area->id]);
    $id = '18b12f8d-a9a2-4c09-bca4-664e89c6c941';
    $otherId = '18b12f8d-a9a2-4c09-bca4-664e89c6c942';
    $groups = [['id' => $id, 'name' => 'Basisnote', 'part_ids' => [$parts[0]->id, $parts[1]->id]], ['id' => $otherId, 'name' => 'Andere', 'part_ids' => [$parts[2]->id, $parts[3]->id]]];
    $url = "/api/admin/teaching/entry_areas/{$area->id}";
    $this->actingAs($this->teacher, 'sanctum')->putJson($url, ['name' => $area->name, 'grading_part_groups' => $groups])->assertOk();
    $before = $parts->map(fn ($part) => $part->fresh()->getRawOriginal())->all();
    $this->getJson('/api/admin/teaching/entry_areas')->assertOk()->assertJsonMissingPath('data.0.grading_part_groups.0.weights');
    foreach ([[40, 60], ['1,5', '1,3']] as $values) {
        $weights = [['part_id' => $parts[0]->id, 'weight' => $values[0]], ['part_id' => $parts[1]->id, 'weight' => $values[1]]];
        $this->putJson($url, ['name' => $area->name, 'grading_group_weights' => ['group_id' => $id, 'weights' => $weights]])->assertOk();
        $this->getJson('/api/admin/teaching/entry_areas')->assertOk()->assertJsonPath('data.0.grading_part_groups.0.weights.0.weight', fn (mixed $value): bool => (float) $value === (float) str_replace(',', '.', (string) $values[0]));
    }
    $groups[0]['name'] = 'Neue Basisnote';
    $this->putJson($url, ['name' => $area->name, 'grading_part_groups' => $groups])->assertOk()->assertJsonPath('data.grading_part_groups.0.weights.1.weight', 1.3);
    $this->putJson($url, ['name' => $area->name, 'grading_group_weights' => ['group_id' => $id, 'weights' => null]])->assertOk()->assertJsonMissingPath('data.grading_part_groups.0.weights');
    $this->getJson('/api/admin/teaching/entry_areas')->assertOk()->assertJsonMissingPath('data.0.grading_part_groups.0.weights');
    expect($parts->map(fn ($part) => $part->fresh()->getRawOriginal())->all())->toBe($before);
    expect($area->fresh()->grading_part_groups[1])->toBe(['id' => $otherId, 'name' => 'Andere']);
});

test('rejects invalid group ratios without persisting any weight', function (mixed $invalid) {
    $area = teachingEntryAreaFor($this->teacher, $this->schoolyear, 'Gewichte');
    $id = '18b12f8d-a9a2-4c09-bca4-664e89c6c941';
    $area->update(['grading_part_groups' => [['id' => $id, 'name' => 'Basisnote']]]);
    $part = TeachingEntryGradingPart::factory()->create(['school_id' => $this->school->id, 'schoolyear_id' => $this->schoolyear->id, 'user_id' => $this->teacher->id, 'teaching_entry_area_id' => $area->id, 'grading_group_id' => $id]);
    $this->actingAs($this->teacher, 'sanctum')->putJson("/api/admin/teaching/entry_areas/{$area->id}", ['name' => $area->name,
        'grading_group_weights' => ['group_id' => $id, 'weights' => [['part_id' => $part->id, 'weight' => $invalid]]]])->assertUnprocessable();
    expect($area->fresh()->grading_part_groups[0])->not->toHaveKey('weights');
})->with([0, -1, '', 'Infinity', '1e999', 'invalid', true, null]);

test('rejects group weights outside exact current membership and owner scope', function (string $boundary) {
    $area = teachingEntryAreaFor($this->teacher, $this->schoolyear, 'Gewichte');
    $id = '18b12f8d-a9a2-4c09-bca4-664e89c6c941';
    $area->update(['grading_part_groups' => [['id' => $id, 'name' => 'Basisnote']]]);
    $attributes = ['school_id' => $this->school->id, 'schoolyear_id' => $this->schoolyear->id, 'user_id' => $this->teacher->id, 'teaching_entry_area_id' => $area->id, 'grading_group_id' => $id];
    $own = TeachingEntryGradingPart::factory()->create($attributes);
    $attributes[$boundary] = match ($boundary) {
        'user_id' => $this->otherTeacher->id, 'school_id' => School::factory()->create()->id,
        'schoolyear_id' => Schoolyear::factory()->create(['school_id' => $this->school->id])->id,
        'grading_group_id' => null,
        default => teachingEntryAreaFor($this->teacher, $this->schoolyear, 'Anderer Bereich')->id,
    };
    $foreign = TeachingEntryGradingPart::factory()->create($attributes);
    $this->actingAs($this->teacher, 'sanctum')->putJson("/api/admin/teaching/entry_areas/{$area->id}", ['name' => $area->name,
        'grading_group_weights' => ['group_id' => $id, 'weights' => [['part_id' => $own->id, 'weight' => 1], ['part_id' => $foreign->id, 'weight' => 2]]]])->assertUnprocessable();
    expect($area->fresh()->grading_part_groups[0])->not->toHaveKey('weights');
})->with(['user_id', 'school_id', 'schoolyear_id', 'teaching_entry_area_id', 'grading_group_id']);

test('clears group weights when membership changes while retaining grading parts', function () {
    $area = teachingEntryAreaFor($this->teacher, $this->schoolyear, 'Gewichte');
    $id = '18b12f8d-a9a2-4c09-bca4-664e89c6c941';
    $parts = TeachingEntryGradingPart::factory()->count(3)->create(['school_id' => $this->school->id, 'schoolyear_id' => $this->schoolyear->id, 'user_id' => $this->teacher->id, 'teaching_entry_area_id' => $area->id, 'grading_group_id' => $id]);
    $area->update(['grading_part_groups' => [['id' => $id, 'name' => 'Basisnote', 'weights' => $parts->map(fn ($part) => ['teaching_entry_grading_part_id' => $part->id, 'weight' => 1.5])->all()]]]);
    $this->actingAs($this->teacher, 'sanctum')->putJson("/api/admin/teaching/entry_areas/{$area->id}", ['name' => $area->name, 'grading_part_groups' => [['id' => $id, 'name' => 'Basisnote', 'part_ids' => [$parts[0]->id, $parts[1]->id]]]])->assertOk()->assertJsonMissingPath('data.grading_part_groups.0.weights');
    expect($parts[2]->fresh()->grading_group_id)->toBeNull();
    expect($area->fresh()->grading_part_groups[0])->not->toHaveKey('weights');
});

test('groups existing grading parts and preserves all entry settings when renamed moved or dissolved', function () {
    $area = teachingEntryAreaFor($this->teacher, $this->schoolyear, 'Gruppen');
    $parts = TeachingEntryGradingPart::factory()->count(3)->create(['school_id' => $this->school->id, 'schoolyear_id' => $this->schoolyear->id, 'user_id' => $this->teacher->id, 'teaching_entry_area_id' => $area->id]);
    $entry = TeachingEntryDefinition::factory()->create(['school_id' => $this->school->id, 'schoolyear_id' => $this->schoolyear->id, 'user_id' => $this->teacher->id, 'teaching_entry_area_id' => $area->id, 'teaching_entry_grading_part_id' => $parts[0]->id]);
    $entryBefore = $entry->refresh()->getRawOriginal();
    $groupId = '18b12f8d-a9a2-4c09-bca4-664e89c6c941';
    $url = "/api/admin/teaching/entry_areas/{$area->id}";
    $this->actingAs($this->teacher, 'sanctum')->putJson($url, ['name' => $area->name, 'grading_part_groups' => [['id' => $groupId, 'name' => 'Basis', 'part_ids' => [$parts[0]->id, $parts[1]->id]]]])
        ->assertOk()->assertJsonPath('data.grading_part_groups.0.part_ids', [$parts[0]->id, $parts[1]->id]);
    expect($parts[0]->fresh()->grading_group_id)->toBe($groupId)->and($parts[2]->fresh()->grading_group_id)->toBeNull();
    $this->putJson($url, ['name' => $area->name])->assertOk()->assertJsonPath('data.grading_part_groups.0.name', 'Basis');
    $this->putJson($url, ['name' => $area->name, 'grading_part_groups' => [['id' => $groupId, 'name' => 'Neue Basis', 'part_ids' => [$parts[1]->id, $parts[2]->id]]]])->assertOk();
    expect($parts[0]->fresh()->grading_group_id)->toBeNull()->and($parts[2]->fresh()->grading_group_id)->toBe($groupId);
    $this->getJson('/api/admin/teaching/entry_areas')->assertOk()->assertJsonPath('data.0.grading_part_groups.0.name', 'Neue Basis');
    $this->putJson($url, ['name' => $area->name, 'grading_part_groups' => []])->assertOk()->assertJsonPath('data.grading_part_groups', []);
    foreach ($parts as $part) {
        expect($part->fresh()->grading_group_id)->toBeNull()->and($part->fresh()->weight)->toBe($part->weight);
    }
    expect($entry->fresh()->getRawOriginal())->toBe($entryBefore);
});

test('derives group types from actual grading entries across nested groups and ignores unrelated settings', function () {
    $area = teachingEntryAreaFor($this->teacher, $this->schoolyear, 'Gruppentypen');
    $attributes = ['school_id' => $this->school->id, 'schoolyear_id' => $this->schoolyear->id, 'user_id' => $this->teacher->id, 'teaching_entry_area_id' => $area->id];

    $pointsA = TeachingEntryGradingPart::factory()->create([...$attributes, 'name' => 'Notenteil A', 'allowed_entry_types' => 'grades']);
    $pointsB = TeachingEntryGradingPart::factory()->create([...$attributes, 'name' => 'Notenteil B', 'allowed_entry_types' => 'grades']);
    groupTypeEntryFor($pointsA, 'points');
    groupTypeEntryFor($pointsB, 'points');
    groupTypeEntryFor($pointsA, 'signs', ['category' => 'Verhalten', 'properties_mode' => 'plus', 'fixed_properties' => []]);

    $gradesA = TeachingEntryGradingPart::factory()->create([...$attributes, 'name' => 'Punkte A', 'allowed_entry_types' => 'points']);
    $gradesB = TeachingEntryGradingPart::factory()->create([...$attributes, 'name' => 'Punkte B', 'allowed_entry_types' => 'points']);
    groupTypeEntryFor($gradesA, 'grades');
    groupTypeEntryFor($gradesB, 'grades');

    $signsA = TeachingEntryGradingPart::factory()->create($attributes);
    $signsB = TeachingEntryGradingPart::factory()->create($attributes);
    groupTypeEntryFor($signsA, 'signs');
    groupTypeEntryFor($signsB, 'signs', ['properties_mode' => 'plus', 'fixed_properties' => []]);

    $emptyA = TeachingEntryGradingPart::factory()->create($attributes);
    $emptyB = TeachingEntryGradingPart::factory()->create($attributes);

    $gPoints = '18b12f8d-a9a2-4c09-bca4-000000000101';
    $gGrades = '18b12f8d-a9a2-4c09-bca4-000000000102';
    $gSigns = '18b12f8d-a9a2-4c09-bca4-000000000103';
    $gUntyped = '18b12f8d-a9a2-4c09-bca4-000000000104';
    $url = "/api/admin/teaching/entry_areas/{$area->id}";
    $this->actingAs($this->teacher, 'sanctum');

    $this->putJson($url, ['name' => $area->name, 'grading_part_groups' => [
        ['id' => $gPoints, 'name' => 'Punkte', 'part_ids' => [$pointsA->id, $pointsB->id]],
        ['id' => $gGrades, 'name' => 'Noten', 'part_ids' => [$gradesA->id, $gradesB->id]],
        ['id' => $gSigns, 'name' => 'Zeichen', 'part_ids' => [$signsA->id, $signsB->id]],
        ['id' => $gUntyped, 'name' => 'Leer', 'part_ids' => [$emptyA->id, $emptyB->id]],
    ]])->assertOk()->assertJsonCount(4, 'data.grading_part_groups');

    $this->putJson($url, ['name' => $area->name, 'grading_part_groups' => [
        ['id' => $gPoints, 'name' => 'Punkte', 'part_ids' => [$pointsA->id, $pointsB->id]],
        ['id' => $gUntyped, 'name' => 'Leer verschachtelt', 'parent_group_id' => $gPoints, 'part_ids' => [$emptyA->id, $emptyB->id]],
        ['id' => $gGrades, 'name' => 'Noten', 'part_ids' => [$gradesA->id, $gradesB->id]],
        ['id' => $gSigns, 'name' => 'Zeichen', 'part_ids' => [$signsA->id, $signsB->id]],
    ]])->assertOk()->assertJsonPath('data.grading_part_groups.1.parent_group_id', $gPoints);

    expect($pointsA->fresh()->grading_group_id)->toBe($gPoints)
        ->and($pointsB->fresh()->grading_group_id)->toBe($gPoints)
        ->and($emptyA->fresh()->grading_group_id)->toBe($gUntyped)
        ->and($gradesA->fresh()->grading_group_id)->toBe($gGrades)
        ->and($signsA->fresh()->grading_group_id)->toBe($gSigns);
    foreach ($area->fresh()->grading_part_groups as $group) {
        expect($group)->not->toHaveKey('lf_type');
    }
});

test('rejects mixing foreign entry types into points groups at any depth with 422 and no partial writes', function (string $foreignType) {
    $area = teachingEntryAreaFor($this->teacher, $this->schoolyear, 'Homogen');
    $attributes = ['school_id' => $this->school->id, 'schoolyear_id' => $this->schoolyear->id, 'user_id' => $this->teacher->id, 'teaching_entry_area_id' => $area->id];
    $p1 = TeachingEntryGradingPart::factory()->create($attributes);
    $p2 = TeachingEntryGradingPart::factory()->create($attributes);
    groupTypeEntryFor($p1, 'points');
    groupTypeEntryFor($p2, 'points');

    $foreignA = TeachingEntryGradingPart::factory()->create($attributes);
    $foreignB = TeachingEntryGradingPart::factory()->create($attributes);
    groupTypeEntryFor($foreignA, $foreignType);
    groupTypeEntryFor($foreignB, $foreignType);

    $gId = '18b12f8d-a9a2-4c09-bca4-000000000201';
    $parentId = '18b12f8d-a9a2-4c09-bca4-000000000202';
    $foreignGroupId = '18b12f8d-a9a2-4c09-bca4-000000000203';
    $url = "/api/admin/teaching/entry_areas/{$area->id}";
    $this->actingAs($this->teacher, 'sanctum');

    $this->putJson($url, ['name' => $area->name, 'grading_part_groups' => [
        ['id' => $gId, 'name' => 'Punktebasis', 'part_ids' => [$p1->id, $p2->id]],
    ]])->assertOk();
    $groupsBefore = $area->fresh()->grading_part_groups;
    $entriesBefore = TeachingEntryDefinition::query()->where('teaching_entry_area_id', $area->id)->orderBy('id')->get()->map(fn ($entry) => $entry->getRawOriginal())->all();

    $this->putJson($url, ['name' => 'Darf nicht umbenennen', 'grading_part_groups' => [
        ['id' => $gId, 'name' => 'Gemischt', 'part_ids' => [$p1->id, $p2->id, $foreignA->id]],
    ]])->assertUnprocessable()->assertJsonValidationErrors('grading_part_groups');

    $this->putJson($url, ['name' => 'Darf nicht umbenennen', 'grading_part_groups' => [
        ['id' => $gId, 'name' => 'Punktebasis', 'parent_group_id' => $parentId, 'part_ids' => [$p1->id, $p2->id]],
        ['id' => $parentId, 'name' => 'Eltern', 'part_ids' => [$foreignA->id]],
    ]])->assertUnprocessable()->assertJsonValidationErrors('grading_part_groups');

    $this->putJson($url, ['name' => 'Darf nicht umbenennen', 'grading_part_groups' => [
        ['id' => $gId, 'name' => 'Punktebasis', 'part_ids' => [$p1->id, $p2->id]],
        ['id' => $foreignGroupId, 'name' => 'Fremdgruppe', 'parent_group_id' => $gId, 'part_ids' => [$foreignA->id, $foreignB->id]],
    ]])->assertUnprocessable()->assertJsonValidationErrors('grading_part_groups');

    expect($area->fresh()->name)->toBe('Homogen')
        ->and($area->fresh()->grading_part_groups)->toEqual($groupsBefore)
        ->and($p1->fresh()->grading_group_id)->toBe($gId)
        ->and($p2->fresh()->grading_group_id)->toBe($gId)
        ->and($foreignA->fresh()->grading_group_id)->toBeNull()
        ->and($foreignB->fresh()->grading_group_id)->toBeNull();
    expect(TeachingEntryDefinition::query()->where('teaching_entry_area_id', $area->id)->orderBy('id')->get()->map(fn ($entry) => $entry->getRawOriginal())->all())->toBe($entriesBefore);
})->with(['grades', 'signs']);

test('leaves mixed ungrouped parts at root unconstrained by group homogeneity', function () {
    $area = teachingEntryAreaFor($this->teacher, $this->schoolyear, 'Wurzel');
    $attributes = ['school_id' => $this->school->id, 'schoolyear_id' => $this->schoolyear->id, 'user_id' => $this->teacher->id, 'teaching_entry_area_id' => $area->id];
    $ungrouped = TeachingEntryGradingPart::factory()->count(3)->create($attributes);
    groupTypeEntryFor($ungrouped[0], 'points');
    groupTypeEntryFor($ungrouped[1], 'grades');
    groupTypeEntryFor($ungrouped[2], 'signs');

    $groupedA = TeachingEntryGradingPart::factory()->create($attributes);
    $groupedB = TeachingEntryGradingPart::factory()->create($attributes);
    groupTypeEntryFor($groupedA, 'points');
    groupTypeEntryFor($groupedB, 'points');

    $gId = '18b12f8d-a9a2-4c09-bca4-000000000251';
    $this->actingAs($this->teacher, 'sanctum')
        ->putJson("/api/admin/teaching/entry_areas/{$area->id}", [
            'name' => $area->name,
            'grading_part_groups' => [['id' => $gId, 'name' => 'Punktegruppe', 'part_ids' => [$groupedA->id, $groupedB->id]]],
        ])->assertOk()->assertJsonPath('data.grading_part_groups.0.part_ids', [$groupedA->id, $groupedB->id]);

    expect($ungrouped->every(fn ($part): bool => $part->fresh()->grading_group_id === null))->toBeTrue()
        ->and($groupedA->fresh()->grading_group_id)->toBe($gId);
});

test('keeps legacy mixed groups or cleans them and only allows explicit exchange to a homogeneous result', function () {
    $area = teachingEntryAreaFor($this->teacher, $this->schoolyear, 'Altbestand');
    $attributes = ['school_id' => $this->school->id, 'schoolyear_id' => $this->schoolyear->id, 'user_id' => $this->teacher->id, 'teaching_entry_area_id' => $area->id];
    $gId = '18b12f8d-a9a2-4c09-bca4-000000000301';

    $p1 = TeachingEntryGradingPart::factory()->create([...$attributes, 'grading_group_id' => $gId]);
    $p2 = TeachingEntryGradingPart::factory()->create([...$attributes, 'grading_group_id' => $gId]);
    $p3 = TeachingEntryGradingPart::factory()->create([...$attributes, 'grading_group_id' => $gId]);
    groupTypeEntryFor($p1, 'points');
    groupTypeEntryFor($p2, 'points');
    groupTypeEntryFor($p3, 'grades');
    $area->update(['grading_part_groups' => [['id' => $gId, 'name' => 'Alt', 'part_ids' => [$p1->id, $p2->id, $p3->id], 'lf_type' => 'grades']]]);

    $p4 = TeachingEntryGradingPart::factory()->create($attributes);
    groupTypeEntryFor($p4, 'points');
    $p5 = TeachingEntryGradingPart::factory()->create($attributes);
    groupTypeEntryFor($p5, 'grades');

    $entriesBefore = TeachingEntryDefinition::query()->where('teaching_entry_area_id', $area->id)->orderBy('id')->get()->map(fn ($entry) => $entry->getRawOriginal())->all();
    $url = "/api/admin/teaching/entry_areas/{$area->id}";
    $this->actingAs($this->teacher, 'sanctum');

    $this->putJson($url, ['name' => $area->name, 'grading_part_groups' => [
        ['id' => $gId, 'name' => 'Alt umbenannt', 'part_ids' => [$p1->id, $p2->id, $p3->id]],
    ]])->assertOk()->assertJsonPath('data.grading_part_groups.0.part_ids', [$p1->id, $p2->id, $p3->id]);
    expect($area->fresh()->grading_part_groups[0])->not->toHaveKey('lf_type');
    expect(TeachingEntryDefinition::query()->where('teaching_entry_area_id', $area->id)->orderBy('id')->get()->map(fn ($entry) => $entry->getRawOriginal())->all())->toBe($entriesBefore);

    $this->putJson($url, ['name' => $area->name, 'grading_part_groups' => [
        ['id' => $gId, 'name' => 'Mit neuem Punkt', 'part_ids' => [$p1->id, $p2->id, $p3->id, $p4->id]],
    ]])->assertUnprocessable()->assertJsonValidationErrors('grading_part_groups');

    $this->putJson($url, ['name' => $area->name, 'grading_part_groups' => [
        ['id' => $gId, 'name' => 'Getauscht aber gemischt', 'part_ids' => [$p2->id, $p3->id, $p5->id]],
    ]])->assertUnprocessable()->assertJsonValidationErrors('grading_part_groups');

    expect($p4->fresh()->grading_group_id)->toBeNull()
        ->and($p5->fresh()->grading_group_id)->toBeNull()
        ->and($p1->fresh()->grading_group_id)->toBe($gId)
        ->and($p2->fresh()->grading_group_id)->toBe($gId)
        ->and($p3->fresh()->grading_group_id)->toBe($gId);

    $this->putJson($url, ['name' => $area->name, 'grading_part_groups' => [
        ['id' => $gId, 'name' => 'Reduziert gemischt', 'part_ids' => [$p1->id, $p3->id]],
    ]])->assertOk()->assertJsonPath('data.grading_part_groups.0.part_ids', [$p1->id, $p3->id]);
    expect($p2->fresh()->grading_group_id)->toBeNull();

    $this->putJson($url, ['name' => $area->name, 'grading_part_groups' => [
        ['id' => $gId, 'name' => 'Homogen noten', 'part_ids' => [$p3->id, $p5->id]],
    ]])->assertOk()->assertJsonPath('data.grading_part_groups.0.part_ids', [$p3->id, $p5->id]);
    expect($p1->fresh()->grading_group_id)->toBeNull()
        ->and($p3->fresh()->grading_group_id)->toBe($gId)
        ->and($p5->fresh()->grading_group_id)->toBe($gId);

    $this->putJson($url, ['name' => $area->name, 'grading_part_groups' => [
        ['id' => $gId, 'name' => 'Wieder mischen', 'part_ids' => [$p3->id, $p5->id, $p1->id]],
    ]])->assertUnprocessable()->assertJsonValidationErrors('grading_part_groups');
    expect($p1->fresh()->grading_group_id)->toBeNull();
});

test('gives free choice after cleaning a legacy group to untyped and checks only aggregating dissolve targets', function () {
    $area = teachingEntryAreaFor($this->teacher, $this->schoolyear, 'Bereinigung');
    $attributes = ['school_id' => $this->school->id, 'schoolyear_id' => $this->schoolyear->id, 'user_id' => $this->teacher->id, 'teaching_entry_area_id' => $area->id];
    $gGrades = '18b12f8d-a9a2-4c09-bca4-000000000401';
    $gMixed = '18b12f8d-a9a2-4c09-bca4-000000000402';
    $gMixedTwo = '18b12f8d-a9a2-4c09-bca4-000000000403';

    $h1 = TeachingEntryGradingPart::factory()->create([...$attributes, 'grading_group_id' => $gGrades]);
    $h2 = TeachingEntryGradingPart::factory()->create([...$attributes, 'grading_group_id' => $gGrades]);
    groupTypeEntryFor($h1, 'grades');
    groupTypeEntryFor($h2, 'grades');

    $m1 = TeachingEntryGradingPart::factory()->create([...$attributes, 'grading_group_id' => $gMixed]);
    $m2 = TeachingEntryGradingPart::factory()->create([...$attributes, 'grading_group_id' => $gMixed]);
    groupTypeEntryFor($m1, 'points');
    groupTypeEntryFor($m2, 'grades');

    $x1 = TeachingEntryGradingPart::factory()->create($attributes);
    $x2 = TeachingEntryGradingPart::factory()->create($attributes);
    groupTypeEntryFor($x1, 'points');
    groupTypeEntryFor($x2, 'grades');
    $x1->update(['grading_group_id' => $gMixedTwo]);
    $x2->update(['grading_group_id' => $gMixedTwo]);

    $e1 = TeachingEntryGradingPart::factory()->create($attributes);
    $e2 = TeachingEntryGradingPart::factory()->create($attributes);
    $s1 = TeachingEntryGradingPart::factory()->create($attributes);
    $s2 = TeachingEntryGradingPart::factory()->create($attributes);
    groupTypeEntryFor($s1, 'signs');
    groupTypeEntryFor($s2, 'signs');

    $area->update(['grading_part_groups' => [
        ['id' => $gGrades, 'name' => 'Noten', 'part_ids' => [$h1->id, $h2->id]],
        ['id' => $gMixed, 'name' => 'Gemischt', 'part_ids' => [$m1->id, $m2->id]],
        ['id' => $gMixedTwo, 'name' => 'Gemischt zwei', 'part_ids' => [$x1->id, $x2->id]],
    ]]);

    $url = "/api/admin/teaching/entry_areas/{$area->id}";
    $this->actingAs($this->teacher, 'sanctum');

    $this->putJson($url, ['name' => $area->name, 'grading_part_groups' => [
        ['id' => $gGrades, 'name' => 'Noten', 'part_ids' => [$h1->id, $h2->id]],
        ['id' => $gMixed, 'name' => 'Jetzt leer', 'part_ids' => [$e1->id, $e2->id]],
        ['id' => $gMixedTwo, 'name' => 'Gemischt zwei', 'part_ids' => [$x1->id, $x2->id]],
    ]])->assertOk();
    expect($m1->fresh()->grading_group_id)->toBeNull()
        ->and($m2->fresh()->grading_group_id)->toBeNull()
        ->and($e1->fresh()->grading_group_id)->toBe($gMixed);

    $this->putJson($url, ['name' => $area->name, 'grading_part_groups' => [
        ['id' => $gGrades, 'name' => 'Noten', 'part_ids' => [$h1->id, $h2->id]],
        ['id' => $gMixed, 'name' => 'Jetzt Zeichen', 'part_ids' => [$s1->id, $s2->id]],
        ['id' => $gMixedTwo, 'name' => 'Gemischt zwei', 'part_ids' => [$x1->id, $x2->id]],
    ]])->assertOk();
    expect($s1->fresh()->grading_group_id)->toBe($gMixed)
        ->and($e1->fresh()->grading_group_id)->toBeNull();

    $this->putJson($url, ['name' => $area->name, 'grading_part_groups' => [
        ['id' => $gGrades, 'name' => 'Noten', 'part_ids' => [$h1->id, $h2->id]],
        ['id' => $gMixed, 'name' => 'Jetzt Zeichen', 'part_ids' => [$s1->id, $s2->id]],
    ]])->assertOk();
    expect($x1->fresh()->grading_group_id)->toBeNull()
        ->and($x2->fresh()->grading_group_id)->toBeNull();

    $x1->refresh()->update(['grading_group_id' => $gMixedTwo]);
    $x2->refresh()->update(['grading_group_id' => $gMixedTwo]);
    $area->update(['grading_part_groups' => [
        ['id' => $gGrades, 'name' => 'Noten', 'part_ids' => [$h1->id, $h2->id]],
        ['id' => $gMixed, 'name' => 'Jetzt Zeichen', 'part_ids' => [$s1->id, $s2->id]],
        ['id' => $gMixedTwo, 'name' => 'Gemischt zwei', 'part_ids' => [$x1->id, $x2->id]],
    ]]);
    $groupsBefore = $area->fresh()->grading_part_groups;

    $this->putJson($url, ['name' => $area->name, 'grading_part_groups' => [
        ['id' => $gGrades, 'name' => 'Noten', 'part_ids' => [$h1->id, $h2->id, $x1->id, $x2->id]],
        ['id' => $gMixed, 'name' => 'Jetzt Zeichen', 'part_ids' => [$s1->id, $s2->id]],
    ]])->assertUnprocessable()->assertJsonValidationErrors('grading_part_groups');

    expect($area->fresh()->grading_part_groups)->toEqual($groupsBefore)
        ->and($x1->fresh()->grading_group_id)->toBe($gMixedTwo)
        ->and($x2->fresh()->grading_group_id)->toBe($gMixedTwo);
});

test('excludes adjustment parts from group types and keeps adjustment structures supported', function (string $mode, string $baseType, string $otherType) {
    $area = teachingEntryAreaFor($this->teacher, $this->schoolyear, 'Anpassung');
    $attributes = ['school_id' => $this->school->id, 'schoolyear_id' => $this->schoolyear->id, 'user_id' => $this->teacher->id, 'teaching_entry_area_id' => $area->id];
    $basePart = TeachingEntryGradingPart::factory()->create([
        ...$attributes,
        'allowed_entry_types' => 'all',
        'points_assessment_mode' => $mode === 'sign_points' ? 'sum_percent' : 'individual',
    ]);
    $adjustmentPart = TeachingEntryGradingPart::factory()->create([...$attributes, 'points_assessment_mode' => $mode]);
    groupTypeEntryFor($basePart, $baseType);
    groupTypeEntryFor($adjustmentPart, 'signs');

    $matchingEntry = groupTypeEntryFor($basePart, $baseType, ['teaching_entry_grading_part_id' => null]);
    $foreignEntry = groupTypeEntryFor($basePart, $otherType, ['teaching_entry_grading_part_id' => null]);

    $gId = '18b12f8d-a9a2-4c09-bca4-000000000501';
    $this->actingAs($this->teacher, 'sanctum');

    $this->putJson("/api/admin/teaching/entry_areas/{$area->id}", [
        'name' => $area->name,
        'grading_part_groups' => [['id' => $gId, 'name' => 'Basis mit Anpassung', 'part_ids' => [$basePart->id, $adjustmentPart->id]]],
    ])->assertOk()->assertJsonPath('data.grading_part_groups.0.part_ids', [$basePart->id, $adjustmentPart->id]);

    $this->postJson("/api/admin/teaching/entry_grading_parts/{$basePart->id}/entries", [
        'teaching_entry_definition_id' => $matchingEntry->id,
    ])->assertOk()->assertJsonPath('data.teaching_entry_grading_part_id', $basePart->id);

    $this->postJson("/api/admin/teaching/entry_grading_parts/{$basePart->id}/entries", [
        'teaching_entry_definition_id' => $foreignEntry->id,
    ])->assertUnprocessable()->assertJsonValidationErrors('teaching_entry_definition_id');

    expect($matchingEntry->fresh()->teaching_entry_grading_part_id)->toBe($basePart->id)
        ->and($foreignEntry->fresh()->teaching_entry_grading_part_id)->toBeNull()
        ->and($adjustmentPart->fresh()->points_assessment_mode)->toBe($mode);
})->with([
    'grade adjustment with sign entries in a grade group' => ['sign_adjust', 'grades', 'points'],
    'points adjustment with sign entries in a points group' => ['sign_points', 'points', 'grades'],
]);

test('prohibits inline grading_group_lf_type payloads with 422 and keeps stored state unchanged', function (mixed $configuration) {
    $area = teachingEntryAreaFor($this->teacher, $this->schoolyear, 'Inline verboten');
    $groupId = '18b12f8d-a9a2-4c09-bca4-000000000601';
    $parts = TeachingEntryGradingPart::factory()->count(2)->create(['school_id' => $this->school->id, 'schoolyear_id' => $this->schoolyear->id, 'user_id' => $this->teacher->id, 'teaching_entry_area_id' => $area->id, 'grading_group_id' => $groupId]);
    $area->update(['grading_part_groups' => [['id' => $groupId, 'name' => 'Basis', 'part_ids' => [$parts[0]->id, $parts[1]->id], 'lf_type' => 'grades', 'weights' => [['teaching_entry_grading_part_id' => $parts[0]->id, 'weight' => 50], ['teaching_entry_grading_part_id' => $parts[1]->id, 'weight' => 50]]]]]);
    $before = $area->fresh();
    $partsBefore = $parts->map(fn ($part) => $part->fresh()->getRawOriginal())->all();

    $this->actingAs($this->teacher, 'sanctum')->putJson("/api/admin/teaching/entry_areas/{$area->id}", [
        'name' => 'Soll nicht umbenennen',
        'grading_group_lf_type' => $configuration,
    ])->assertUnprocessable()->assertJsonValidationErrors('grading_group_lf_type');

    expect($area->fresh()->name)->toBe($before->name)
        ->and($area->fresh()->grading_part_groups)->toEqual($before->grading_part_groups);
    expect($parts->map(fn ($part) => $part->fresh()->getRawOriginal())->all())->toBe($partsBefore);
})->with([
    'valid looking type' => [['group_id' => '18b12f8d-a9a2-4c09-bca4-000000000601', 'lf_type' => 'points']],
    'clearing type' => [['group_id' => '18b12f8d-a9a2-4c09-bca4-000000000601', 'lf_type' => null]],
    'missing type key' => [['group_id' => '18b12f8d-a9a2-4c09-bca4-000000000601']],
    'null wrapper' => [null],
    'empty wrapper' => [[]],
    'scalar wrapper' => ['points'],
    'extra key' => [['group_id' => '18b12f8d-a9a2-4c09-bca4-000000000601', 'lf_type' => 'grades', 'weight' => 1]],
]);

test('does not whitelist structural group lf_type and forbids manual overwrites with 422', function (mixed $lfType) {
    $area = teachingEntryAreaFor($this->teacher, $this->schoolyear, 'Struktur verboten');
    $groupId = '18b12f8d-a9a2-4c09-bca4-000000000602';
    $parts = TeachingEntryGradingPart::factory()->count(2)->create(['school_id' => $this->school->id, 'schoolyear_id' => $this->schoolyear->id, 'user_id' => $this->teacher->id, 'teaching_entry_area_id' => $area->id]);
    $area->update(['grading_part_groups' => [['id' => $groupId, 'name' => 'Basis', 'lf_type' => 'grades']]]);
    $parts->each(fn ($part) => $part->update(['grading_group_id' => $groupId]));
    $before = $area->fresh()->grading_part_groups;

    $payload = [['id' => $groupId, 'name' => 'Geändert', 'part_ids' => [$parts[0]->id, $parts[1]->id], 'lf_type' => $lfType]];
    $this->actingAs($this->teacher, 'sanctum')->putJson("/api/admin/teaching/entry_areas/{$area->id}", [
        'name' => 'Soll nicht umbenennen',
        'grading_part_groups' => $payload,
    ])->assertUnprocessable()->assertJsonValidationErrors('grading_part_groups.0');

    $this->actingAs($this->otherTeacher, 'sanctum')->putJson("/api/admin/teaching/entry_areas/{$area->id}", [
        'name' => $area->name,
        'grading_group_lf_type' => ['group_id' => $groupId, 'lf_type' => 'points'],
    ])->assertForbidden();

    expect($area->fresh()->name)->toBe('Struktur verboten')
        ->and($area->fresh()->grading_part_groups)->toEqual($before);
})->with(['grades', 'plus_minus', 'points', 'signs', null]);

test('rejects grouping across owner school year and area boundaries without partial changes', function (string $boundary) {
    $area = teachingEntryAreaFor($this->teacher, $this->schoolyear, 'Gruppen');
    $attributes = ['school_id' => $this->school->id, 'schoolyear_id' => $this->schoolyear->id, 'user_id' => $this->teacher->id, 'teaching_entry_area_id' => $area->id];
    $own = TeachingEntryGradingPart::factory()->create($attributes);
    $attributes[$boundary] = match ($boundary) {
        'user_id' => $this->otherTeacher->id, 'school_id' => School::factory()->create()->id,
        'schoolyear_id' => Schoolyear::factory()->create(['school_id' => $this->school->id])->id,
        default => teachingEntryAreaFor($this->teacher, $this->schoolyear, 'Anderer Bereich')->id,
    };
    $foreign = TeachingEntryGradingPart::factory()->create($attributes);
    $this->actingAs($this->teacher, 'sanctum')->putJson("/api/admin/teaching/entry_areas/{$area->id}", ['name' => 'Geändert', 'grading_part_groups' => [['id' => '18b12f8d-a9a2-4c09-bca4-664e89c6c941', 'name' => 'Basis', 'part_ids' => [$own->id, $foreign->id]]]])->assertUnprocessable();
    expect($area->fresh()->name)->toBe('Gruppen')->and($own->fresh()->grading_group_id)->toBeNull()->and($foreign->fresh()->grading_group_id)->toBeNull();
})->with(['user_id', 'school_id', 'schoolyear_id', 'teaching_entry_area_id']);

test('rejects duplicate part membership and malformed group structure', function (string $invalid) {
    $area = teachingEntryAreaFor($this->teacher, $this->schoolyear, 'Gruppen');
    $part = TeachingEntryGradingPart::factory()->create(['school_id' => $this->school->id, 'schoolyear_id' => $this->schoolyear->id, 'user_id' => $this->teacher->id, 'teaching_entry_area_id' => $area->id]);
    $group = ['id' => '18b12f8d-a9a2-4c09-bca4-664e89c6c941', 'name' => 'Basis', 'part_ids' => [$part->id]];
    $groups = [$group];
    if ($invalid === 'membership') {
        $groups[] = [...$group, 'id' => '18b12f8d-a9a2-4c09-bca4-664e89c6c942'];
    } elseif ($invalid === 'id') {
        $groups[] = [...$group, 'part_ids' => []];
    } elseif ($invalid === 'name') {
        $groups[0]['name'] = '';
    } else {
        $groups[0]['children'] = [];
    }
    $this->actingAs($this->teacher, 'sanctum')->putJson("/api/admin/teaching/entry_areas/{$area->id}", ['name' => $area->name, 'grading_part_groups' => $groups])->assertUnprocessable();
    expect($part->fresh()->grading_group_id)->toBeNull()->and($area->fresh()->grading_part_groups)->toBeNull();
})->with(['membership', 'id', 'name', 'nested']);

test('group membership disappears when a part is deleted without duplicating other parts', function () {
    $groupId = '18b12f8d-a9a2-4c09-bca4-664e89c6c941';
    $area = teachingEntryAreaFor($this->teacher, $this->schoolyear, 'Gruppen');
    $area->update(['grading_part_groups' => [['id' => $groupId, 'name' => 'Basis']]]);
    $parts = TeachingEntryGradingPart::factory()->count(2)->create(['school_id' => $this->school->id, 'schoolyear_id' => $this->schoolyear->id, 'user_id' => $this->teacher->id, 'teaching_entry_area_id' => $area->id, 'grading_group_id' => $groupId]);
    $area->update(['grading_part_groups' => [['id' => $groupId, 'name' => 'Basis', 'weights' => $parts->map(fn ($part) => ['teaching_entry_grading_part_id' => $part->id, 'weight' => 1.5])->all()]],
        'grading_level_weights' => [['grading_group_id' => $groupId, 'weight' => 2]]]);
    $this->actingAs($this->teacher, 'sanctum')->deleteJson("/api/admin/teaching/entry_grading_parts/{$parts[0]->id}")->assertNoContent();
    $this->getJson('/api/admin/teaching/entry_areas')->assertJsonPath('data.0.grading_part_groups.0.part_ids', [$parts[1]->id]);
    expect($area->fresh()->grading_part_groups[0])->not->toHaveKey('weights');
    expect($area->fresh()->grading_level_weights[0]['weight'])->toBe(2);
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
});

function teachingEntryAreaFor(User $user, Schoolyear $schoolyear, string $name): TeachingEntryArea
{
    return TeachingEntryArea::query()->create([
        'school_id' => $user->school_id,
        'schoolyear_id' => $schoolyear->id,
        'user_id' => $user->id,
        'name' => $name,
    ]);
}

function groupTypeEntryFor(TeachingEntryGradingPart $part, string $type, array $overrides = []): TeachingEntryDefinition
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
        'short_name' => 'T'.$sequence,
        'category' => 'Benotung',
        'has_properties' => true,
        'properties_mode' => $mode,
        'maximum_points' => $type === 'points' ? 20 : null,
        'fixed_properties' => $type === 'grades' ? ['1', '2', '3', '4', '5'] : [],
        ...$overrides,
    ]);
}

test('areas require authentication and a teaching role', function () {
    $this->getJson('/api/admin/teaching/entry_areas')->assertUnauthorized();
    $this->postJson('/api/admin/teaching/entry-area-imports')->assertUnauthorized();

    $user = User::factory()->create([
        'school_id' => $this->school->id,
        'schoolyear_id' => $this->schoolyear->id,
    ]);
    $user->assignRole('user');
    $this->actingAs($user, 'sanctum')->getJson('/api/admin/teaching/entry_areas')->assertForbidden();
    $this->postJson('/api/admin/teaching/entry-area-imports')->assertForbidden();
});

test('index returns only owned areas with entry counts', function () {
    $area = teachingEntryAreaFor($this->teacher, $this->schoolyear, 'Unterstufe');
    teachingEntryAreaFor($this->otherTeacher, $this->schoolyear, 'Fremd');
    TeachingEntryDefinition::factory()->create([
        'school_id' => $this->school->id,
        'schoolyear_id' => $this->schoolyear->id,
        'user_id' => $this->teacher->id,
        'teaching_entry_area_id' => $area->id,
    ]);

    $this->actingAs($this->teacher, 'sanctum')
        ->getJson('/api/admin/teaching/entry_areas')
        ->assertOk()
        ->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.name', 'Unterstufe')
        ->assertJsonPath('data.0.entry_count', 1);
});

test('index offers a previous schoolyear import only when the current year has no areas', function () {
    $this->schoolyear->update(['concerns' => '2026/27']);
    $previousSchoolyear = Schoolyear::factory()->create([
        'school_id' => $this->school->id,
        'concerns' => '2025/26',
    ]);
    $sourceArea = teachingEntryAreaFor($this->teacher, $previousSchoolyear, 'Unterstufe');
    TeachingEntryDefinition::factory()->count(2)->create([
        'school_id' => $this->school->id,
        'schoolyear_id' => $previousSchoolyear->id,
        'user_id' => $this->teacher->id,
        'teaching_entry_area_id' => $sourceArea->id,
    ]);

    $this->actingAs($this->teacher, 'sanctum')
        ->getJson('/api/admin/teaching/entry_areas')
        ->assertOk()
        ->assertJsonPath('meta.previous_year_import.schoolyear.id', $previousSchoolyear->id)
        ->assertJsonPath('meta.previous_year_import.schoolyear.label', '2025/26')
        ->assertJsonPath('meta.previous_year_import.area_count', 1)
        ->assertJsonPath('meta.previous_year_import.entry_count', 2);

    teachingEntryAreaFor($this->teacher, $this->schoolyear, 'Aktuell');

    $this->getJson('/api/admin/teaching/entry_areas')
        ->assertOk()
        ->assertJsonPath('meta.previous_year_import', null);
});

test('imports owned areas and entries from the previous schoolyear', function () {
    $this->schoolyear->update(['concerns' => '2026/27']);
    $previousSchoolyear = Schoolyear::factory()->create([
        'school_id' => $this->school->id,
        'concerns' => '2025/26',
    ]);
    $underSchoolArea = teachingEntryAreaFor($this->teacher, $previousSchoolyear, 'Unterstufe');
    $underSchoolArea->update(['semester_count' => 2, 'semester_1_weight' => 40, 'semester_2_weight' => 60]);
    $upperSchoolArea = teachingEntryAreaFor($this->teacher, $previousSchoolyear, 'Oberstufe');
    $foreignArea = teachingEntryAreaFor($this->otherTeacher, $previousSchoolyear, 'Fremd');
    TeachingEntryDefinition::factory()->create([
        'school_id' => $this->school->id,
        'schoolyear_id' => $previousSchoolyear->id,
        'user_id' => $this->teacher->id,
        'teaching_entry_area_id' => $underSchoolArea->id,
        'short_name' => 'M',
        'name' => 'Mitarbeit',
        'fixed_properties' => ['+', '-'],
        'has_table_marking' => true,
        'table_marking_color' => 'purple',
    ]);
    TeachingEntryDefinition::factory()->create([
        'school_id' => $this->school->id,
        'schoolyear_id' => $previousSchoolyear->id,
        'user_id' => $this->teacher->id,
        'teaching_entry_area_id' => $upperSchoolArea->id,
        'short_name' => 'A',
        'name' => 'Abfrage',
        'category' => 'Weitere',
        'has_notifications' => true,
        'notification_recipients' => ['parents'],
    ]);
    TeachingEntryDefinition::factory()->create([
        'school_id' => $this->school->id,
        'schoolyear_id' => $previousSchoolyear->id,
        'user_id' => $this->otherTeacher->id,
        'teaching_entry_area_id' => $foreignArea->id,
        'short_name' => 'F',
    ]);

    $response = $this->actingAs($this->teacher, 'sanctum')
        ->postJson('/api/admin/teaching/entry-area-imports');

    $response->assertCreated()
        ->assertJsonPath('imported_area_count', 2)
        ->assertJsonPath('imported_entry_count', 2)
        ->assertJsonCount(2, 'data.areas')
        ->assertJsonCount(2, 'data.entries')
        ->assertJsonCount(2, 'data.grading_parts');

    $copiedUnderSchoolArea = TeachingEntryArea::query()
        ->where('user_id', $this->teacher->id)
        ->where('schoolyear_id', $this->schoolyear->id)
        ->where('name', 'Unterstufe')
        ->firstOrFail();

    expect($underSchoolArea->entryDefinitions()->count())->toBe(1)
        ->and($copiedUnderSchoolArea->semester_count)->toBe(2)
        ->and($copiedUnderSchoolArea->semester_1_weight)->toBe(40)
        ->and($copiedUnderSchoolArea->semester_2_weight)->toBe(60)
        ->and($upperSchoolArea->entryDefinitions()->count())->toBe(1)
        ->and($copiedUnderSchoolArea->entryDefinitions()->firstOrFail()->fixed_properties)->toBe(['+', '-'])
        ->and($copiedUnderSchoolArea->entryDefinitions()->firstOrFail()->has_table_marking)->toBeTrue()
        ->and($copiedUnderSchoolArea->entryDefinitions()->firstOrFail()->table_marking_color)->toBe('purple')
        ->and($copiedUnderSchoolArea->gradingParts()->value('name'))->toBe('Unterstufe')
        ->and(TeachingEntryArea::query()
            ->where('user_id', $this->teacher->id)
            ->where('schoolyear_id', $this->schoolyear->id)
            ->where('name', 'Fremd')
            ->exists())->toBeFalse();
});

test('previous schoolyear import is rejected when current areas already exist', function () {
    $this->schoolyear->update(['concerns' => '2026/27']);
    $previousSchoolyear = Schoolyear::factory()->create([
        'school_id' => $this->school->id,
        'concerns' => '2025/26',
    ]);
    teachingEntryAreaFor($this->teacher, $previousSchoolyear, 'Unterstufe');
    teachingEntryAreaFor($this->teacher, $this->schoolyear, 'Aktuell');

    $this->actingAs($this->teacher, 'sanctum')
        ->postJson('/api/admin/teaching/entry-area-imports')
        ->assertConflict();
});

test('previous schoolyear import is rejected when no source areas exist', function () {
    $this->schoolyear->update(['concerns' => '2026/27']);
    Schoolyear::factory()->create([
        'school_id' => $this->school->id,
        'concerns' => '2025/26',
    ]);

    $this->actingAs($this->teacher, 'sanctum')
        ->postJson('/api/admin/teaching/entry-area-imports')
        ->assertUnprocessable()
        ->assertJsonPath('message', 'Im vorherigen Schuljahr sind keine Bereiche vorhanden.');
});

test('store trims names and rejects duplicate names', function () {
    $this->actingAs($this->teacher, 'sanctum')
        ->postJson('/api/admin/teaching/entry_areas', ['name' => '  Oberstufe  '])
        ->assertCreated()
        ->assertJsonPath('data.name', 'Oberstufe')
        ->assertJsonPath('data.semester_count', 1)
        ->assertJsonPath('data.semester_1_weight', 100)
        ->assertJsonPath('data.semester_2_weight', 0)
        ->assertJsonPath('data.entry_count', 0)
        ->assertJsonPath('grading_part.name', 'Oberstufe');

    expect(TeachingEntryGradingPart::query()
        ->where('teaching_entry_area_id', TeachingEntryArea::query()->where('name', 'Oberstufe')->value('id'))
        ->value('name'))->toBe('Oberstufe');

    $this->postJson('/api/admin/teaching/entry_areas', ['name' => 'Oberstufe'])
        ->assertUnprocessable()
        ->assertJsonValidationErrors('name');
});

test('update renames an owned area but rejects a foreign area', function () {
    $area = teachingEntryAreaFor($this->teacher, $this->schoolyear, 'Unterstufe');
    $foreignArea = teachingEntryAreaFor($this->otherTeacher, $this->schoolyear, 'Fremd');
    $this->actingAs($this->teacher, 'sanctum');

    $this->putJson("/api/admin/teaching/entry_areas/{$area->id}", ['name' => 'Mittelstufe'])
        ->assertOk()
        ->assertJsonPath('data.name', 'Mittelstufe');
    $this->putJson("/api/admin/teaching/entry_areas/{$foreignArea->id}", ['name' => 'Geändert'])
        ->assertForbidden();
});

test('semester settings persist per area and survive name-only updates', function () {
    $area = teachingEntryAreaFor($this->teacher, $this->schoolyear, 'Unterstufe');
    $otherArea = teachingEntryAreaFor($this->teacher, $this->schoolyear, 'Oberstufe');
    $this->actingAs($this->teacher, 'sanctum');

    $this->putJson("/api/admin/teaching/entry_areas/{$area->id}", [
        'name' => 'Unterstufe',
        'semester_count' => 2,
        'semester_1_weight' => 40,
        'semester_2_weight' => 60,
    ])->assertOk()
        ->assertJsonPath('data.semester_count', 2)
        ->assertJsonPath('data.semester_1_weight', 40)
        ->assertJsonPath('data.semester_2_weight', 60);

    $this->putJson("/api/admin/teaching/entry_areas/{$area->id}", ['name' => 'Mittelstufe'])
        ->assertOk()
        ->assertJsonPath('data.semester_count', 2)
        ->assertJsonPath('data.semester_1_weight', 40)
        ->assertJsonPath('data.semester_2_weight', 60);

    $this->getJson('/api/admin/teaching/entry_areas')->assertOk()->assertJsonFragment([
        'id' => $area->id,
        'name' => 'Mittelstufe',
        'semester_count' => 2,
        'semester_1_weight' => 40,
        'semester_2_weight' => 60,
        'entry_count' => 0,
    ]);

    expect($otherArea->refresh()->semester_count)->toBe(1)
        ->and($otherArea->semester_1_weight)->toBe(100)
        ->and($otherArea->semester_2_weight)->toBe(0);

    $this->putJson("/api/admin/teaching/entry_areas/{$area->id}", [
        'name' => 'Mittelstufe',
        'semester_count' => 1,
        'semester_1_weight' => 100,
        'semester_2_weight' => 0,
    ])->assertOk()->assertJsonPath('data.semester_count', 1);
});

test('semester settings reject invalid values without changing the area', function (array $settings, string $error) {
    $area = teachingEntryAreaFor($this->teacher, $this->schoolyear, 'Unterstufe');

    $this->actingAs($this->teacher, 'sanctum')
        ->putJson("/api/admin/teaching/entry_areas/{$area->id}", ['name' => 'Unterstufe', ...$settings])
        ->assertUnprocessable()
        ->assertJsonValidationErrors($error);

    expect($area->refresh()->semester_count)->toBe(1)
        ->and($area->semester_1_weight)->toBe(100)
        ->and($area->semester_2_weight)->toBe(0);
})->with([
    'zero semesters' => [['semester_count' => 0], 'semester_count'],
    'three semesters' => [['semester_count' => 3], 'semester_count'],
    'missing semester choice' => [['semester_count' => null], 'semester_count'],
    'negative weight' => [['semester_1_weight' => -1], 'semester_1_weight'],
    'excess weight' => [['semester_2_weight' => 101], 'semester_2_weight'],
    'fractional weight' => [['semester_1_weight' => 49.5], 'semester_1_weight'],
    'missing weight' => [['semester_2_weight' => null], 'semester_2_weight'],
    'incomplete total' => [['semester_count' => 2, 'semester_1_weight' => 40, 'semester_2_weight' => 50], 'semester_2_weight'],
    'partial update checks stored weight' => [['semester_count' => 2, 'semester_1_weight' => 40], 'semester_2_weight'],
]);

test('semester settings cannot be changed for another teacher or schoolyear', function () {
    $previousYear = Schoolyear::factory()->create(['school_id' => $this->school->id]);
    $areas = [
        teachingEntryAreaFor($this->otherTeacher, $this->schoolyear, 'Fremd'),
        teachingEntryAreaFor($this->teacher, $previousYear, 'Vorjahr'),
    ];
    $this->actingAs($this->teacher, 'sanctum');

    foreach ($areas as $area) {
        $this->putJson("/api/admin/teaching/entry_areas/{$area->id}", [
            'name' => $area->name,
            'semester_count' => 2,
            'semester_1_weight' => 50,
            'semester_2_weight' => 50,
        ])->assertForbidden();

        expect($area->refresh()->semester_count)->toBe(1);
    }
});

test('destroy removes an empty area and protects an area with entries', function () {
    $emptyArea = teachingEntryAreaFor($this->teacher, $this->schoolyear, 'Leer');
    $usedArea = teachingEntryAreaFor($this->teacher, $this->schoolyear, 'Unterstufe');
    TeachingEntryDefinition::factory()->create([
        'school_id' => $this->school->id,
        'schoolyear_id' => $this->schoolyear->id,
        'user_id' => $this->teacher->id,
        'teaching_entry_area_id' => $usedArea->id,
    ]);
    $this->actingAs($this->teacher, 'sanctum');

    $this->deleteJson("/api/admin/teaching/entry_areas/{$emptyArea->id}")->assertNoContent();
    $this->deleteJson("/api/admin/teaching/entry_areas/{$usedArea->id}")
        ->assertConflict()
        ->assertJsonPath('entry_count', 1);

    $this->assertModelMissing($emptyArea);
    $this->assertModelExists($usedArea);
});

test('destroy protects an area used as a course grading schema', function () {
    $usedArea = teachingEntryAreaFor($this->teacher, $this->schoolyear, 'Unterstufe');
    TeachingCourse::factory()->create([
        'school_id' => $this->school->id,
        'schoolyear_id' => $this->schoolyear->id,
        'user_id' => $this->teacher->id,
        'teaching_entry_area_id' => $usedArea->id,
    ]);
    $this->actingAs($this->teacher, 'sanctum');

    $this->deleteJson("/api/admin/teaching/entry_areas/{$usedArea->id}")
        ->assertConflict()
        ->assertJsonPath('course_count', 1);

    $this->assertModelExists($usedArea);
});

test('copies all entries from one owned area to another', function () {
    $sourceArea = teachingEntryAreaFor($this->teacher, $this->schoolyear, 'Unterstufe');
    $targetArea = teachingEntryAreaFor($this->teacher, $this->schoolyear, 'Oberstufe');
    TeachingEntryDefinition::factory()->create([
        'school_id' => $this->school->id,
        'schoolyear_id' => $this->schoolyear->id,
        'user_id' => $this->teacher->id,
        'teaching_entry_area_id' => $sourceArea->id,
        'short_name' => 'M',
        'name' => 'Mitarbeit',
        'fixed_properties' => ['+', '-'],
        'has_table_marking' => true,
        'table_marking_color' => 'purple',
    ]);
    TeachingEntryDefinition::factory()->create([
        'school_id' => $this->school->id,
        'schoolyear_id' => $this->schoolyear->id,
        'user_id' => $this->teacher->id,
        'teaching_entry_area_id' => $sourceArea->id,
        'short_name' => 'A',
        'name' => 'Abfrage',
        'category' => 'Weitere',
        'has_notifications' => true,
        'notification_recipients' => ['class_teacher', 'student'],
    ]);

    $response = $this->actingAs($this->teacher, 'sanctum')->postJson(
        "/api/admin/teaching/entry_areas/{$targetArea->id}/entry-copies",
        ['source_area_id' => $sourceArea->id]
    );

    $response->assertCreated()
        ->assertJsonPath('copied_count', 2)
        ->assertJsonCount(2, 'data');

    expect($sourceArea->entryDefinitions()->count())->toBe(2)
        ->and($targetArea->entryDefinitions()->count())->toBe(2)
        ->and($targetArea->entryDefinitions()->where('short_name', 'M')->firstOrFail()->fixed_properties)
        ->toBe(['+', '-'])
        ->and($targetArea->entryDefinitions()->where('short_name', 'M')->firstOrFail()->has_table_marking)
        ->toBeTrue()
        ->and($targetArea->entryDefinitions()->where('short_name', 'M')->firstOrFail()->table_marking_color)
        ->toBe('purple')
        ->and($targetArea->entryDefinitions()->where('short_name', 'A')->firstOrFail()->has_notifications)
        ->toBeTrue()
        ->and($targetArea->entryDefinitions()->where('short_name', 'A')->firstOrFail()->notification_recipients)
        ->toBe(['class_teacher', 'student']);
});

test('rejects copying when a short name already exists in the target area', function () {
    $sourceArea = teachingEntryAreaFor($this->teacher, $this->schoolyear, 'Unterstufe');
    $targetArea = teachingEntryAreaFor($this->teacher, $this->schoolyear, 'Oberstufe');
    foreach ([$sourceArea, $targetArea] as $area) {
        TeachingEntryDefinition::factory()->create([
            'school_id' => $this->school->id,
            'schoolyear_id' => $this->schoolyear->id,
            'user_id' => $this->teacher->id,
            'teaching_entry_area_id' => $area->id,
            'short_name' => 'M',
        ]);
    }

    $this->actingAs($this->teacher, 'sanctum')
        ->postJson("/api/admin/teaching/entry_areas/{$targetArea->id}/entry-copies", [
            'source_area_id' => $sourceArea->id,
        ])
        ->assertUnprocessable()
        ->assertJsonValidationErrors('source_area_id');

    expect($targetArea->entryDefinitions()->count())->toBe(1);
});

test('rejects copying entries from a foreign area or into the same area', function () {
    $targetArea = teachingEntryAreaFor($this->teacher, $this->schoolyear, 'Oberstufe');
    $foreignArea = teachingEntryAreaFor($this->otherTeacher, $this->schoolyear, 'Fremd');
    $this->actingAs($this->teacher, 'sanctum');

    $this->postJson("/api/admin/teaching/entry_areas/{$targetArea->id}/entry-copies", [
        'source_area_id' => $foreignArea->id,
    ])->assertUnprocessable()->assertJsonValidationErrors('source_area_id');

    $this->postJson("/api/admin/teaching/entry_areas/{$targetArea->id}/entry-copies", [
        'source_area_id' => $targetArea->id,
    ])->assertUnprocessable()->assertJsonValidationErrors('source_area_id');
});

test('adds selected unassigned points entries as direct parts into an existing group and keeps outer weights', function () {
    $area = teachingEntryAreaFor($this->teacher, $this->schoolyear, 'Direktaufnahme');
    $attributes = ['school_id' => $this->school->id, 'schoolyear_id' => $this->schoolyear->id, 'user_id' => $this->teacher->id, 'teaching_entry_area_id' => $area->id];
    $gId = '18b12f8d-a9a2-4c09-bca4-000000000901';
    $p1 = TeachingEntryGradingPart::factory()->create([...$attributes, 'grading_group_id' => $gId, 'name' => 'Bestand A']);
    $p2 = TeachingEntryGradingPart::factory()->create([...$attributes, 'grading_group_id' => $gId, 'name' => 'Bestand B']);
    $rootPart = TeachingEntryGradingPart::factory()->create($attributes);
    groupTypeEntryFor($p1, 'points');
    groupTypeEntryFor($p2, 'points');
    $area->update(['grading_part_groups' => [['id' => $gId, 'name' => 'Punkte', 'part_ids' => [$p1->id, $p2->id]]]]);

    $this->actingAs($this->teacher, 'sanctum');
    $url = "/api/admin/teaching/entry_areas/{$area->id}";
    $this->putJson($url, ['name' => $area->name, 'grading_group_weights' => ['group_id' => $gId, 'weights' => [['part_id' => $p1->id, 'weight' => 40], ['part_id' => $p2->id, 'weight' => 60]]]])->assertOk();
    $this->putJson($url, ['name' => $area->name, 'grading_level_weights' => [['group_id' => $gId, 'weight' => 2], ['part_id' => $rootPart->id, 'weight' => 3]]])->assertOk();

    $weightsBefore = $area->fresh()->grading_level_weights;
    expect($weightsBefore)->toHaveCount(2)->and($area->fresh()->exclude_unassigned_from_grade)->toBeFalse();

    $lf1 = groupTypeEntryFor($p1, 'points', ['teaching_entry_grading_part_id' => null, 'name' => 'Mündlich']);
    $lf2 = groupTypeEntryFor($p1, 'points', ['teaching_entry_grading_part_id' => null, 'name' => 'Mündlich']);
    $unselected = groupTypeEntryFor($p1, 'points', ['teaching_entry_grading_part_id' => null, 'name' => 'Nicht gewählt']);

    $response = $this->putJson($url, [
        'name' => $area->name,
        'grading_part_groups' => [[
            'id' => $gId,
            'name' => 'Punkte',
            'part_ids' => [$p1->id, $p2->id],
            'direct_entry_definition_ids' => [$lf1->id, $lf2->id],
        ]],
    ])->assertOk()
        ->assertJsonPath('data.exclude_unassigned_from_grade', true)
        ->assertJsonPath('data.grading_level_weights.0.group_id', $gId)
        ->assertJsonPath('grading_parts.0.is_direct_grading', true)
        ->assertJsonPath('grading_parts.0.grading_group_id', $gId)
        ->assertJsonPath('grading_parts.0.allowed_entry_types', 'points')
        ->assertJsonPath('grading_parts.0.name', 'Mündlich')
        ->assertJsonPath('grading_parts.1.name', 'Mündlich (2)')
        ->assertJsonMissingPath('data.grading_part_groups.0.weights');

    $response->assertJsonMissingPath('data.grading_part_groups.0.direct_entry_definition_ids');
    expect($response->json('grading_parts'))->toHaveCount(2)
        ->and($response->json('entry_definitions'))->toHaveCount(2)
        ->and($response->json('data.grading_part_groups.0.part_ids'))->toEqualCanonicalizing($response->json('data.grading_part_groups.0.part_ids'));

    $newPartIds = collect($response->json('grading_parts'))->pluck('id')->map(fn (mixed $id): int => (int) $id)->all();
    expect($response->json('data.grading_part_groups.0.part_ids'))->toEqualCanonicalizing([$p1->id, $p2->id, ...$newPartIds])
        ->and($response->json('entry_definitions.0.id'))->toBe($lf1->id)
        ->and($response->json('entry_definitions.0.teaching_entry_grading_part_id'))->toBe($newPartIds[0])
        ->and($response->json('entry_definitions.1.id'))->toBe($lf2->id)
        ->and($response->json('entry_definitions.1.teaching_entry_grading_part_id'))->toBe($newPartIds[1]);

    $freshArea = $area->fresh();
    expect($freshArea->grading_level_weights)->toEqual($weightsBefore)
        ->and($freshArea->exclude_unassigned_from_grade)->toBeTrue()
        ->and($lf1->fresh()->teaching_entry_grading_part_id)->toBe($newPartIds[0])
        ->and($lf2->fresh()->teaching_entry_grading_part_id)->toBe($newPartIds[1])
        ->and($unselected->fresh()->teaching_entry_grading_part_id)->toBeNull()
        ->and($rootPart->fresh()->grading_group_id)->toBeNull()
        ->and($p1->fresh()->grading_group_id)->toBe($gId)
        ->and($p2->fresh()->grading_group_id)->toBe($gId);
});

test('counts selected entries toward minimum direct children when forming groups', function () {
    $area = teachingEntryAreaFor($this->teacher, $this->schoolyear, 'Mindestgröße mit LF');
    $attributes = ['school_id' => $this->school->id, 'schoolyear_id' => $this->schoolyear->id, 'user_id' => $this->teacher->id, 'teaching_entry_area_id' => $area->id];
    $existing = TeachingEntryGradingPart::factory()->create($attributes);
    $existing->update(['name' => 'Bestandsteil']);
    $lf1 = groupTypeEntryFor($existing, 'points', ['teaching_entry_grading_part_id' => null]);
    $lf2 = groupTypeEntryFor($existing, 'points', ['teaching_entry_grading_part_id' => null]);
    $lf3 = groupTypeEntryFor($existing, 'grades', ['teaching_entry_grading_part_id' => null]);

    $gPoints = '18b12f8d-a9a2-4c09-bca4-000000000911';
    $gMixedParts = '18b12f8d-a9a2-4c09-bca4-000000000912';
    $this->actingAs($this->teacher, 'sanctum')
        ->putJson("/api/admin/teaching/entry_areas/{$area->id}", [
            'name' => $area->name,
            'grading_part_groups' => [
                ['id' => $gPoints, 'name' => 'Nur aus LF', 'part_ids' => [], 'direct_entry_definition_ids' => [$lf1->id, $lf2->id]],
                ['id' => $gMixedParts, 'name' => 'Teil plus LF', 'part_ids' => [$existing->id], 'direct_entry_definition_ids' => [$lf3->id]],
            ],
        ])->assertOk()
        ->assertJsonPath('data.exclude_unassigned_from_grade', true)
        ->assertJsonCount(2, 'data.grading_part_groups')
        ->assertJsonCount(3, 'grading_parts')
        ->assertJsonCount(3, 'entry_definitions');

    expect($lf1->fresh()->teaching_entry_grading_part_id)->not->toBeNull()
        ->and($lf2->fresh()->teaching_entry_grading_part_id)->not->toBeNull()
        ->and($lf1->fresh()->teaching_entry_grading_part_id)->not->toBe($lf2->fresh()->teaching_entry_grading_part_id)
        ->and($lf1->fresh()->teaching_entry_grading_part_id)->not->toBe($lf3->fresh()->teaching_entry_grading_part_id)
        ->and($existing->fresh()->grading_group_id)->toBe($gMixedParts);

    $lf1PartId = $lf1->fresh()->teaching_entry_grading_part_id;
    $lf2PartId = $lf2->fresh()->teaching_entry_grading_part_id;
    $lf3PartId = $lf3->fresh()->teaching_entry_grading_part_id;
    expect(TeachingEntryGradingPart::query()->whereKey($lf1PartId)->value('grading_group_id'))->toBe($gPoints)
        ->and(TeachingEntryGradingPart::query()->whereKey($lf2PartId)->value('grading_group_id'))->toBe($gPoints)
        ->and(TeachingEntryGradingPart::query()->whereKey($lf3PartId)->value('grading_group_id'))->toBe($gMixedParts)
        ->and(TeachingEntryGradingPart::query()->findOrFail($lf3PartId)->is_direct_grading)->toBeTrue();
});

test('rejects selected entries of wrong group type with 422 and rolls back parts and links', function (bool $existingGroup) {
    $area = teachingEntryAreaFor($this->teacher, $this->schoolyear, 'Typkonflikt LF');
    $attributes = ['school_id' => $this->school->id, 'schoolyear_id' => $this->schoolyear->id, 'user_id' => $this->teacher->id, 'teaching_entry_area_id' => $area->id];
    $gId = '18b12f8d-a9a2-4c09-bca4-000000000921';
    $p1 = TeachingEntryGradingPart::factory()->create($attributes);
    $p2 = TeachingEntryGradingPart::factory()->create($attributes);
    groupTypeEntryFor($p1, 'points');
    groupTypeEntryFor($p2, 'points');
    $this->actingAs($this->teacher, 'sanctum');
    $url = "/api/admin/teaching/entry_areas/{$area->id}";
    if ($existingGroup) {
        $this->putJson($url, ['name' => $area->name, 'grading_part_groups' => [['id' => $gId, 'name' => 'Punkte', 'part_ids' => [$p1->id, $p2->id]]]])->assertOk();
    }
    $pointsLf = groupTypeEntryFor($p1, 'points', ['teaching_entry_grading_part_id' => null]);
    $gradesLf = groupTypeEntryFor($p1, 'grades', ['teaching_entry_grading_part_id' => null]);
    $partsBefore = TeachingEntryGradingPart::query()->where('teaching_entry_area_id', $area->id)->orderBy('id')->get()->map(fn ($part) => $part->getRawOriginal())->all();
    $groupsBefore = $area->fresh()->grading_part_groups;

    $this->putJson($url, [
        'name' => 'Soll zurückgerollt werden',
        'grading_part_groups' => [[
            'id' => $gId,
            'name' => 'Gruppe',
            'part_ids' => $existingGroup ? [$p1->id, $p2->id] : [],
            'direct_entry_definition_ids' => $existingGroup ? [$gradesLf->id] : [$pointsLf->id, $gradesLf->id],
        ]],
    ])->assertUnprocessable()->assertJsonValidationErrors('grading_part_groups');

    expect(TeachingEntryGradingPart::query()->where('teaching_entry_area_id', $area->id)->orderBy('id')->get()->map(fn ($part) => $part->getRawOriginal())->all())->toEqual($partsBefore)
        ->and($area->fresh()->grading_part_groups)->toEqual($groupsBefore)
        ->and($area->fresh()->name)->toBe('Typkonflikt LF')
        ->and($area->fresh()->exclude_unassigned_from_grade)->toBeFalse()
        ->and($pointsLf->fresh()->teaching_entry_grading_part_id)->toBeNull()
        ->and($gradesLf->fresh()->teaching_entry_grading_part_id)->toBeNull();
})->with(['existing points group with grades lf' => true, 'new group with two mixed lfs' => false]);

test('rejects already assigned or out-of-scope selected entries with 422 and without creating parts', function (string $case) {
    $area = teachingEntryAreaFor($this->teacher, $this->schoolyear, 'Scope LF');
    $attributes = ['school_id' => $this->school->id, 'schoolyear_id' => $this->schoolyear->id, 'user_id' => $this->teacher->id, 'teaching_entry_area_id' => $area->id];
    $gId = '18b12f8d-a9a2-4c09-bca4-000000000931';
    $p1 = TeachingEntryGradingPart::factory()->create($attributes);
    $p2 = TeachingEntryGradingPart::factory()->create($attributes);
    $this->actingAs($this->teacher, 'sanctum');
    $url = "/api/admin/teaching/entry_areas/{$area->id}";
    $this->putJson($url, ['name' => $area->name, 'grading_part_groups' => [['id' => $gId, 'name' => 'Basis', 'part_ids' => [$p1->id, $p2->id]]]])->assertOk();

    $template = TeachingEntryGradingPart::factory()->create($attributes);
    $entryId = match ($case) {
        'already assigned' => groupTypeEntryFor($p1, 'points')->id,
        'non grading' => groupTypeEntryFor($template, 'grades', ['category' => 'Verhalten'])->id,
        'other area' => groupTypeEntryFor(TeachingEntryGradingPart::factory()->create([
            ...$attributes, 'teaching_entry_area_id' => teachingEntryAreaFor($this->teacher, $this->schoolyear, 'Anderer')->id,
        ]), 'points')->id,
        'other owner' => groupTypeEntryFor(TeachingEntryGradingPart::factory()->create([
            ...$attributes, 'user_id' => $this->otherTeacher->id, 'teaching_entry_area_id' => teachingEntryAreaFor($this->otherTeacher, $this->schoolyear, 'Fremd')->id,
        ]), 'points')->id,
        default => 99999999,
    };
    $partsBefore = TeachingEntryGradingPart::query()->where('teaching_entry_area_id', $area->id)->count();
    $groupsBefore = $area->fresh()->grading_part_groups;

    $this->putJson($url, [
        'name' => $area->name,
        'grading_part_groups' => [[
            'id' => $gId,
            'name' => 'Basis',
            'part_ids' => [$p1->id, $p2->id],
            'direct_entry_definition_ids' => [$entryId],
        ]],
    ])->assertUnprocessable()->assertJsonValidationErrors('grading_part_groups.0.direct_entry_definition_ids.0');

    expect(TeachingEntryGradingPart::query()->where('teaching_entry_area_id', $area->id)->count())->toBe($partsBefore)
        ->and($area->fresh()->grading_part_groups)->toEqual($groupsBefore);
})->with(['already assigned', 'non grading', 'other area', 'other owner', 'unknown id']);

test('rejects duplicate selected entry ids with 422 and no partial state', function (bool $withinGroup) {
    $area = teachingEntryAreaFor($this->teacher, $this->schoolyear, 'Doppelte LF');
    $attributes = ['school_id' => $this->school->id, 'schoolyear_id' => $this->schoolyear->id, 'user_id' => $this->teacher->id, 'teaching_entry_area_id' => $area->id];
    $lf = groupTypeEntryFor(TeachingEntryGradingPart::factory()->create($attributes), 'points', ['teaching_entry_grading_part_id' => null]);
    $g1 = '18b12f8d-a9a2-4c09-bca4-000000000941';
    $g2 = '18b12f8d-a9a2-4c09-bca4-000000000942';
    $groups = $withinGroup
        ? [['id' => $g1, 'name' => 'Eins', 'part_ids' => [], 'direct_entry_definition_ids' => [$lf->id, $lf->id]]]
        : [
            ['id' => $g1, 'name' => 'Eins', 'part_ids' => [], 'direct_entry_definition_ids' => [$lf->id]],
            ['id' => $g2, 'name' => 'Zwei', 'part_ids' => [], 'direct_entry_definition_ids' => [$lf->id]],
        ];

    $partsBefore = TeachingEntryGradingPart::query()->where('teaching_entry_area_id', $area->id)->count();
    $response = $this->actingAs($this->teacher, 'sanctum')
        ->putJson("/api/admin/teaching/entry_areas/{$area->id}", ['name' => $area->name, 'grading_part_groups' => $groups])
        ->assertUnprocessable();

    expect($response->json('errors'))->not->toBeEmpty()
        ->and(TeachingEntryGradingPart::query()->where('teaching_entry_area_id', $area->id)->count())->toBe($partsBefore)
        ->and($area->fresh()->grading_part_groups)->toBeNull()
        ->and($lf->fresh()->teaching_entry_grading_part_id)->toBeNull();
})->with(['within group' => true, 'across groups' => false]);

test('rechecks entry availability under the area lock and rolls back on concurrent assignment race', function () {
    $area = teachingEntryAreaFor($this->teacher, $this->schoolyear, 'Race LF');
    $attributes = ['school_id' => $this->school->id, 'schoolyear_id' => $this->schoolyear->id, 'user_id' => $this->teacher->id, 'teaching_entry_area_id' => $area->id];
    $gId = '18b12f8d-a9a2-4c09-bca4-000000000951';
    $p1 = TeachingEntryGradingPart::factory()->create($attributes);
    $p2 = TeachingEntryGradingPart::factory()->create($attributes);
    $otherPart = TeachingEntryGradingPart::factory()->create($attributes);
    groupTypeEntryFor($p1, 'points');
    groupTypeEntryFor($p2, 'points');
    $this->actingAs($this->teacher, 'sanctum');
    $url = "/api/admin/teaching/entry_areas/{$area->id}";
    $this->putJson($url, ['name' => $area->name, 'grading_part_groups' => [['id' => $gId, 'name' => 'Punkte', 'part_ids' => [$p1->id, $p2->id]]]])->assertOk();

    $lf = groupTypeEntryFor($p1, 'points', ['teaching_entry_grading_part_id' => null]);
    $partsBefore = TeachingEntryGradingPart::query()->where('teaching_entry_area_id', $area->id)->count();
    $groupsBefore = $area->fresh()->grading_part_groups;
    $raced = false;

    DB::listen(function ($query) use (&$raced, $lf, $otherPart): void {
        if ($raced || ! str_contains($query->sql, 'teaching_entry_areas') || ! str_contains(strtolower($query->sql), 'for update')) {
            return;
        }
        $raced = true;
        $lf->update(['teaching_entry_grading_part_id' => $otherPart->id]);
    });

    $this->putJson($url, [
        'name' => $area->name,
        'grading_part_groups' => [[
            'id' => $gId,
            'name' => 'Punkte',
            'part_ids' => [$p1->id, $p2->id],
            'direct_entry_definition_ids' => [$lf->id],
        ]],
    ])->assertUnprocessable()->assertJsonValidationErrors('grading_part_groups');

    expect($raced)->toBeTrue()
        ->and(TeachingEntryGradingPart::query()->where('teaching_entry_area_id', $area->id)->count())->toBe($partsBefore)
        ->and($area->fresh()->grading_part_groups)->toEqual($groupsBefore)
        ->and($lf->fresh()->teaching_entry_grading_part_id)->toBeNull();
});

test('rejects direct entry addition as third sibling in a valid adjustment group with 422 and rolls back parts and links', function (string $mode, string $baseType) {
    $area = teachingEntryAreaFor($this->teacher, $this->schoolyear, 'Anpassung unverändert');
    $attributes = ['school_id' => $this->school->id, 'schoolyear_id' => $this->schoolyear->id, 'user_id' => $this->teacher->id, 'teaching_entry_area_id' => $area->id];
    $basePart = TeachingEntryGradingPart::factory()->create([
        ...$attributes,
        'allowed_entry_types' => 'all',
        'points_assessment_mode' => $mode === 'sign_points' ? 'sum_percent' : 'individual',
    ]);
    $adjustmentPart = TeachingEntryGradingPart::factory()->create([...$attributes, 'points_assessment_mode' => $mode]);
    groupTypeEntryFor($basePart, $baseType);
    groupTypeEntryFor($adjustmentPart, 'signs');

    $gId = '18b12f8d-a9a2-4c09-bca4-000000000961';
    $this->actingAs($this->teacher, 'sanctum');
    $url = "/api/admin/teaching/entry_areas/{$area->id}";
    $this->putJson($url, [
        'name' => $area->name,
        'grading_part_groups' => [['id' => $gId, 'name' => 'Basis mit Anpassung', 'part_ids' => [$basePart->id, $adjustmentPart->id]]],
    ])->assertOk();

    $lf = groupTypeEntryFor($basePart, $baseType, ['teaching_entry_grading_part_id' => null]);
    $partsBefore = TeachingEntryGradingPart::query()->where('teaching_entry_area_id', $area->id)->count();
    $groupsBefore = $area->fresh()->grading_part_groups;

    $this->putJson($url, [
        'name' => $area->name,
        'grading_part_groups' => [[
            'id' => $gId,
            'name' => 'Basis mit Anpassung',
            'part_ids' => [$basePart->id, $adjustmentPart->id],
            'direct_entry_definition_ids' => [$lf->id],
        ]],
    ])->assertUnprocessable()->assertJsonValidationErrors('grading_part_groups');

    expect(TeachingEntryGradingPart::query()->where('teaching_entry_area_id', $area->id)->count())->toBe($partsBefore)
        ->and($lf->fresh()->teaching_entry_grading_part_id)->toBeNull()
        ->and($area->fresh()->grading_part_groups)->toEqual($groupsBefore)
        ->and($area->fresh()->exclude_unassigned_from_grade)->toBeFalse()
        ->and($basePart->fresh()->grading_group_id)->toBe($gId)
        ->and($adjustmentPart->fresh()->grading_group_id)->toBe($gId)
        ->and($adjustmentPart->fresh()->points_assessment_mode)->toBe($mode)
        ->and($basePart->fresh()->entryDefinitions()->count())->toBe(1)
        ->and($adjustmentPart->fresh()->entryDefinitions()->count())->toBe(1);
})->with([
    'points adjustment with matching points lf' => ['sign_points', 'points'],
    'grade adjustment with matching grades lf' => ['sign_adjust', 'grades'],
]);

test('stores optional group calculation_type metadata, preserves it when omitted and rejects invalid values', function (mixed $invalidValue) {
    $area = teachingEntryAreaFor($this->teacher, $this->schoolyear, 'Berechnungsart');
    $attributes = ['school_id' => $this->school->id, 'schoolyear_id' => $this->schoolyear->id, 'user_id' => $this->teacher->id, 'teaching_entry_area_id' => $area->id];
    $parts = TeachingEntryGradingPart::factory()->count(4)->create($attributes);
    $g1 = '18b12f8d-a9a2-4c09-bca4-000000000a01';
    $g2 = '18b12f8d-a9a2-4c09-bca4-000000000a02';
    $groups = fn (): array => [
        ['id' => $g1, 'name' => 'Erste', 'part_ids' => [$parts[0]->id, $parts[1]->id]],
        ['id' => $g2, 'name' => 'Zweite', 'part_ids' => [$parts[2]->id, $parts[3]->id]],
    ];
    $url = "/api/admin/teaching/entry_areas/{$area->id}";
    $this->actingAs($this->teacher, 'sanctum');

    $this->putJson($url, ['name' => $area->name, 'grading_part_groups' => $groups()])
        ->assertOk()
        ->assertJsonMissingPath('data.grading_part_groups.0.calculation_type')
        ->assertJsonMissingPath('data.grading_part_groups.1.calculation_type');
    expect($area->fresh()->grading_part_groups[0])->not->toHaveKey('calculation_type');

    $custom = $groups();
    $custom[0]['calculation_type'] = 'custom';
    $this->putJson($url, ['name' => $area->name, 'grading_part_groups' => $custom])
        ->assertOk()
        ->assertJsonPath('data.grading_part_groups.0.calculation_type', 'custom')
        ->assertJsonMissingPath('data.grading_part_groups.1.calculation_type');
    expect($area->fresh()->grading_part_groups[0]['calculation_type'])->toBe('custom');

    $renamedOther = $groups();
    $renamedOther[1]['name'] = 'Zweite umbenannt';
    $this->putJson($url, ['name' => $area->name, 'grading_part_groups' => $renamedOther])
        ->assertOk()
        ->assertJsonPath('data.grading_part_groups.0.calculation_type', 'custom')
        ->assertJsonPath('data.grading_part_groups.1.name', 'Zweite umbenannt')
        ->assertJsonMissingPath('data.grading_part_groups.1.calculation_type');
    expect($area->fresh()->grading_part_groups[0]['calculation_type'])->toBe('custom');

    $preset = $groups();
    $preset[0]['calculation_type'] = 'preset';
    $this->putJson($url, ['name' => $area->name, 'grading_part_groups' => $preset])
        ->assertOk()
        ->assertJsonPath('data.grading_part_groups.0.calculation_type', 'preset');
    expect($area->fresh()->grading_part_groups[0]['calculation_type'])->toBe('preset');

    $invalid = $groups();
    $invalid[0]['calculation_type'] = $invalidValue;
    $before = $area->fresh();
    $this->putJson($url, ['name' => 'Darf nicht gespeichert werden', 'grading_part_groups' => $invalid])
        ->assertUnprocessable()
        ->assertJsonValidationErrors('grading_part_groups.0.calculation_type');

    expect($area->fresh()->name)->toBe($before->name)
        ->and($area->fresh()->grading_part_groups)->toEqual($before->grading_part_groups)
        ->and($parts[0]->fresh()->grading_group_id)->toBe($g1);
})->with([
    'unknown value' => ['other'],
    'null' => [null],
]);

test('stores optional preset_pass_threshold and preserves it across omitted updates and mode changes', function (string $threshold) {
    $area = teachingEntryAreaFor($this->teacher, $this->schoolyear, 'Positivgrenze');
    $attributes = ['school_id' => $this->school->id, 'schoolyear_id' => $this->schoolyear->id, 'user_id' => $this->teacher->id, 'teaching_entry_area_id' => $area->id];
    $parts = TeachingEntryGradingPart::factory()->count(4)->create($attributes);
    $g1 = '18b12f8d-a9a2-4c09-bca4-000000000b01';
    $g2 = '18b12f8d-a9a2-4c09-bca4-000000000b02';
    $groups = fn (): array => [
        ['id' => $g1, 'name' => 'Erste', 'part_ids' => [$parts[0]->id, $parts[1]->id]],
        ['id' => $g2, 'name' => 'Zweite', 'part_ids' => [$parts[2]->id, $parts[3]->id]],
    ];
    $url = "/api/admin/teaching/entry_areas/{$area->id}";
    $this->actingAs($this->teacher, 'sanctum');

    $this->putJson($url, ['name' => $area->name, 'grading_part_groups' => $groups()])
        ->assertOk()
        ->assertJsonMissingPath('data.grading_part_groups.0.preset_pass_threshold')
        ->assertJsonMissingPath('data.grading_part_groups.1.preset_pass_threshold');
    expect($area->fresh()->grading_part_groups[0])->not->toHaveKey('preset_pass_threshold');

    $selected = $groups();
    $selected[0]['calculation_type'] = 'preset';
    $selected[0]['preset_pass_threshold'] = $threshold;
    $this->putJson($url, ['name' => $area->name, 'grading_part_groups' => $selected])
        ->assertOk()
        ->assertJsonPath('data.grading_part_groups.0.preset_pass_threshold', $threshold)
        ->assertJsonMissingPath('data.grading_part_groups.1.preset_pass_threshold');
    expect($area->fresh()->grading_part_groups[0]['preset_pass_threshold'])->toBe($threshold);
    $this->getJson('/api/admin/teaching/entry_areas')
        ->assertOk()
        ->assertJsonPath('data.0.grading_part_groups.0.preset_pass_threshold', $threshold);

    $custom = $groups();
    $custom[0]['calculation_type'] = 'custom';
    $this->putJson($url, ['name' => $area->name, 'grading_part_groups' => $custom])
        ->assertOk()
        ->assertJsonPath('data.grading_part_groups.0.calculation_type', 'custom')
        ->assertJsonPath('data.grading_part_groups.0.preset_pass_threshold', $threshold)
        ->assertJsonMissingPath('data.grading_part_groups.1.preset_pass_threshold');
    expect($area->fresh()->grading_part_groups[0]['preset_pass_threshold'])->toBe($threshold);

    $backToPreset = $groups();
    $backToPreset[0]['calculation_type'] = 'preset';
    $this->putJson($url, ['name' => $area->name, 'grading_part_groups' => $backToPreset])
        ->assertOk()
        ->assertJsonPath('data.grading_part_groups.0.calculation_type', 'preset')
        ->assertJsonPath('data.grading_part_groups.0.preset_pass_threshold', $threshold);
    expect($area->fresh()->grading_part_groups[0]['preset_pass_threshold'])->toBe($threshold);

    $changed = $backToPreset;
    $changed[0]['preset_pass_threshold'] = $threshold === 'at_50' ? 'over_50' : 'at_50';
    $this->putJson($url, ['name' => $area->name, 'grading_part_groups' => $changed])
        ->assertOk()
        ->assertJsonPath('data.grading_part_groups.0.preset_pass_threshold', $changed[0]['preset_pass_threshold']);
    expect($area->fresh()->grading_part_groups[0]['preset_pass_threshold'])->toBe($changed[0]['preset_pass_threshold']);
})->with([
    'at 50' => ['at_50'],
    'over 50' => ['over_50'],
]);

test('rejects invalid preset_pass_threshold values with 422 and leaves stored groups unchanged', function (mixed $invalidValue) {
    $area = teachingEntryAreaFor($this->teacher, $this->schoolyear, 'Ungültige Positivgrenze');
    $attributes = ['school_id' => $this->school->id, 'schoolyear_id' => $this->schoolyear->id, 'user_id' => $this->teacher->id, 'teaching_entry_area_id' => $area->id];
    $parts = TeachingEntryGradingPart::factory()->count(2)->create($attributes);
    $g1 = '18b12f8d-a9a2-4c09-bca4-000000000b11';
    $url = "/api/admin/teaching/entry_areas/{$area->id}";
    $this->actingAs($this->teacher, 'sanctum');
    $validGroup = [
        'id' => $g1,
        'name' => 'Basis',
        'part_ids' => [$parts[0]->id, $parts[1]->id],
        'calculation_type' => 'preset',
        'preset_pass_threshold' => 'over_50',
    ];
    $this->putJson($url, ['name' => $area->name, 'grading_part_groups' => [$validGroup]])->assertOk();
    $before = $area->fresh();

    $invalidGroup = [...$validGroup, 'name' => 'Verändert', 'preset_pass_threshold' => $invalidValue];
    $this->putJson($url, ['name' => 'Darf nicht gespeichert werden', 'grading_part_groups' => [$invalidGroup]])
        ->assertUnprocessable()
        ->assertJsonValidationErrors('grading_part_groups.0.preset_pass_threshold');

    expect($area->fresh()->name)->toBe($before->name)
        ->and($area->fresh()->grading_part_groups)->toEqual($before->grading_part_groups)
        ->and($area->fresh()->grading_part_groups[0]['preset_pass_threshold'])->toBe('over_50')
        ->and($parts[0]->fresh()->grading_group_id)->toBe($g1);
})->with([
    'null' => [null],
    'unknown value' => ['at_60'],
    'numeric value' => [50],
    'array value' => [['at_50']],
]);

test('stores valid custom_grade_thresholds as JSON numbers and preserves them when omitted or modes change', function () {
    $this->actingAs($this->teacher, 'sanctum');
    $emptyIndex = $this->getJson('/api/admin/teaching/entry_areas')->assertOk()->assertJsonPath('data', []);
    expect(is_array($emptyIndex->json('meta')))->toBeTrue();

    $area = teachingEntryAreaFor($this->teacher, $this->schoolyear, 'Notenschwellen');
    $attributes = ['school_id' => $this->school->id, 'schoolyear_id' => $this->schoolyear->id, 'user_id' => $this->teacher->id, 'teaching_entry_area_id' => $area->id];
    $parts = TeachingEntryGradingPart::factory()->count(2)->create($attributes);
    $g1 = '18b12f8d-a9a2-4c09-bca4-000000000b21';
    $url = "/api/admin/teaching/entry_areas/{$area->id}";
    $baseGroup = ['id' => $g1, 'name' => 'Eigen', 'part_ids' => [$parts[0]->id, $parts[1]->id]];

    $this->putJson($url, ['name' => $area->name, 'grading_part_groups' => [[...$baseGroup, 'calculation_type' => 'custom']]])
        ->assertOk()
        ->assertJsonMissingPath('data.grading_part_groups.0.custom_grade_thresholds')
        ->assertJsonMissingPath('data.grading_part_groups.0.preset_pass_threshold');
    expect($area->fresh()->grading_part_groups[0])->not->toHaveKey('custom_grade_thresholds');
    $this->getJson('/api/admin/teaching/entry_areas')
        ->assertOk()
        ->assertJsonPath('data.0.grading_part_groups.0.calculation_type', 'custom')
        ->assertJsonMissingPath('data.0.grading_part_groups.0.custom_grade_thresholds')
        ->assertJsonMissingPath('data.0.grading_part_groups.0.preset_pass_threshold');

    $thresholds = ['1' => 92.5, '2' => 81.25, '3' => 64, '4' => 50.5];
    $validGroup = [...$baseGroup, 'calculation_type' => 'custom', 'preset_pass_threshold' => 'over_50', 'custom_grade_thresholds' => $thresholds];
    $this->putJson($url, ['name' => $area->name, 'grading_part_groups' => [$validGroup]])
        ->assertOk()
        ->assertJsonPath('data.grading_part_groups.0.custom_grade_thresholds.1', 92.5)
        ->assertJsonPath('data.grading_part_groups.0.custom_grade_thresholds.2', 81.25)
        ->assertJsonPath('data.grading_part_groups.0.custom_grade_thresholds.3', 64)
        ->assertJsonPath('data.grading_part_groups.0.custom_grade_thresholds.4', 50.5);

    $savedThresholds = $area->fresh()->grading_part_groups[0]['custom_grade_thresholds'];
    expect($savedThresholds)->toEqual($thresholds)->toHaveCount(4)
        ->and(array_is_list($savedThresholds))->toBeFalse()
        ->and(array_map('strval', array_keys($savedThresholds)))->toBe(['1', '2', '3', '4']);
    foreach ($savedThresholds as $value) {
        expect(is_int($value) || is_float($value))->toBeTrue();
    }
    $this->getJson('/api/admin/teaching/entry_areas')
        ->assertOk()
        ->assertJsonPath('data.0.grading_part_groups.0.custom_grade_thresholds', $thresholds)
        ->assertJsonPath('data.0.grading_part_groups.0.part_ids', [$parts[0]->id, $parts[1]->id]);

    $this->putJson($url, ['name' => $area->name, 'grading_part_groups' => [[...$baseGroup, 'calculation_type' => 'preset']]])
        ->assertOk()
        ->assertJsonPath('data.grading_part_groups.0.calculation_type', 'preset')
        ->assertJsonPath('data.grading_part_groups.0.preset_pass_threshold', 'over_50')
        ->assertJsonPath('data.grading_part_groups.0.custom_grade_thresholds', $thresholds);

    $this->putJson($url, ['name' => $area->name, 'grading_part_groups' => [[...$baseGroup, 'name' => 'Eigen umbenannt']]])
        ->assertOk()
        ->assertJsonPath('data.grading_part_groups.0.name', 'Eigen umbenannt')
        ->assertJsonPath('data.grading_part_groups.0.calculation_type', 'preset')
        ->assertJsonPath('data.grading_part_groups.0.preset_pass_threshold', 'over_50')
        ->assertJsonPath('data.grading_part_groups.0.custom_grade_thresholds', $thresholds);

    $this->putJson($url, ['name' => $area->name, 'grading_part_groups' => [[...$baseGroup, 'calculation_type' => 'custom']]])
        ->assertOk()
        ->assertJsonPath('data.grading_part_groups.0.calculation_type', 'custom')
        ->assertJsonPath('data.grading_part_groups.0.custom_grade_thresholds', $thresholds)
        ->assertJsonPath('data.grading_part_groups.0.preset_pass_threshold', 'over_50');
    expect($area->fresh()->grading_part_groups[0]['custom_grade_thresholds'])->toEqual($thresholds);

    $boundaryThresholds = ['1' => 100, '2' => 80, '3' => 60, '4' => 0.5];
    $this->putJson($url, ['name' => $area->name, 'grading_part_groups' => [[...$baseGroup, 'custom_grade_thresholds' => $boundaryThresholds]]])
        ->assertOk()
        ->assertJsonPath('data.grading_part_groups.0.custom_grade_thresholds', $boundaryThresholds)
        ->assertJsonPath('data.grading_part_groups.0.preset_pass_threshold', 'over_50');
    expect($area->fresh()->grading_part_groups[0]['custom_grade_thresholds'])->toEqual($boundaryThresholds);
});

test('rejects invalid custom_grade_thresholds with 422 and leaves stored groups unchanged', function (mixed $invalidThresholds) {
    $area = teachingEntryAreaFor($this->teacher, $this->schoolyear, 'Ungültige Notenschwellen');
    $attributes = ['school_id' => $this->school->id, 'schoolyear_id' => $this->schoolyear->id, 'user_id' => $this->teacher->id, 'teaching_entry_area_id' => $area->id];
    $parts = TeachingEntryGradingPart::factory()->count(2)->create($attributes);
    $g1 = '18b12f8d-a9a2-4c09-bca4-000000000b31';
    $url = "/api/admin/teaching/entry_areas/{$area->id}";
    $this->actingAs($this->teacher, 'sanctum');
    $validGroup = [
        'id' => $g1,
        'name' => 'Eigen',
        'part_ids' => [$parts[0]->id, $parts[1]->id],
        'calculation_type' => 'custom',
        'preset_pass_threshold' => 'over_50',
        'custom_grade_thresholds' => ['1' => 90, '2' => 80, '3' => 70, '4' => 60],
    ];
    $this->putJson($url, ['name' => $area->name, 'grading_part_groups' => [$validGroup]])->assertOk();
    $before = $area->fresh();

    $invalidGroup = [...$validGroup, 'name' => 'Verändert', 'custom_grade_thresholds' => $invalidThresholds];
    $this->putJson($url, ['name' => 'Darf nicht gespeichert werden', 'grading_part_groups' => [$invalidGroup]])
        ->assertUnprocessable()
        ->assertJsonValidationErrors('grading_part_groups.0.custom_grade_thresholds');

    expect($area->fresh()->name)->toBe($before->name)
        ->and($area->fresh()->grading_part_groups)->toEqual($before->grading_part_groups)
        ->and($area->fresh()->grading_part_groups[0]['custom_grade_thresholds'])->toEqual($validGroup['custom_grade_thresholds'])
        ->and($parts[0]->fresh()->grading_group_id)->toBe($g1);
})->with([
    'null' => [null],
    'missing grade 4' => [['1' => 90, '2' => 80, '3' => 70]],
    'extra key for grade 5' => [['1' => 90, '2' => 80, '3' => 70, '4' => 60, '5' => 50]],
    'wrong key set' => [['1' => 90, '2' => 80, '3' => 70, '5' => 60]],
    'plain list without exact keys' => [[90, 80, 70, 60]],
    'empty array' => [[]],
    'scalar string' => ['90'],
    'equal thresholds for grades 1 and 2' => [['1' => 80, '2' => 80, '3' => 70, '4' => 60]],
    'equal thresholds for grades 3 and 4' => [['1' => 90, '2' => 80, '3' => 70, '4' => 70]],
    'overlapping or inverted span' => [['1' => 90, '2' => 70, '3' => 80, '4' => 60]],
    'note 1 above 100' => [['1' => 100.1, '2' => 80, '3' => 70, '4' => 60]],
    'note 4 at zero' => [['1' => 90, '2' => 80, '3' => 70, '4' => 0]],
    'note 4 negative' => [['1' => 90, '2' => 80, '3' => 70, '4' => -5]],
    'non numeric value' => [['1' => 90, '2' => 'hoch', '3' => 70, '4' => 60]],
    'boolean value' => [['1' => 90, '2' => true, '3' => 70, '4' => 60]],
    'infinite numeric value' => [['1' => '1e999', '2' => 80, '3' => 70, '4' => 60]],
]);

function partialNotePointsEntryFor(TeachingEntryArea $area, ?int $gradingPartId = null, int|float|null $maximumPoints = 20, array $overrides = []): TeachingEntryDefinition
{
    static $sequence = 0;
    $sequence++;

    return TeachingEntryDefinition::factory()->create([
        'school_id' => $area->school_id,
        'schoolyear_id' => $area->schoolyear_id,
        'user_id' => $area->user_id,
        'teaching_entry_area_id' => $area->id,
        'teaching_entry_grading_part_id' => $gradingPartId,
        'short_name' => 'PN'.$sequence,
        'category' => 'Benotung',
        'has_properties' => true,
        'properties_mode' => 'points',
        'maximum_points' => $maximumPoints,
        'fixed_properties' => [],
        ...$overrides,
    ]);
}

test('partial note drafts persist create read and update without touching active fields', function () {
    $area = teachingEntryAreaFor($this->teacher, $this->schoolyear, 'Mathematik');
    $groupUuid = '18b12f8d-a9a2-4c09-bca4-000000000c01';
    $part = TeachingEntryGradingPart::factory()->create([
        'school_id' => $this->school->id,
        'schoolyear_id' => $this->schoolyear->id,
        'user_id' => $this->teacher->id,
        'teaching_entry_area_id' => $area->id,
        'name' => 'Bestandsteil',
        'grading_group_id' => $groupUuid,
        'weight' => 1.5,
    ]);
    $area->update([
        'semester_count' => 2,
        'semester_1_weight' => 40,
        'semester_2_weight' => 60,
        'exclude_unassigned_from_grade' => true,
        'grading_part_groups' => [[
            'id' => $groupUuid,
            'name' => 'Bestandsgruppe',
            'part_ids' => [$part->id],
        ]],
    ]);
    $savedGroups = $area->fresh()->grading_part_groups;
    $first = partialNotePointsEntryFor($area, null, 20);
    $second = partialNotePointsEntryFor($area, null, 30);
    $url = "/api/admin/teaching/entry_areas/{$area->id}/partial-note-drafts";

    $create = $this->actingAs($this->teacher, 'sanctum')->putJson($url, [
        'name' => '  Schriftliche Arbeit  ',
        'entry_definition_ids' => [$second->id, $first->id],
        'mode' => 'custom_percent',
        'thresholds' => ['1' => 90, '2' => 80, '3' => 65, '4' => 50],
        'semester_count' => 1,
        'semester_1_weight' => 100,
        'semester_2_weight' => 0,
        'exclude_unassigned_from_grade' => false,
        'grading_part_groups' => [],
    ]);

    $create->assertOk()
        ->assertJsonPath('data.id', $area->id)
        ->assertJsonPath('data.semester_count', 2)
        ->assertJsonPath('data.semester_1_weight', 40)
        ->assertJsonPath('data.semester_2_weight', 60)
        ->assertJsonPath('data.exclude_unassigned_from_grade', true)
        ->assertJsonCount(1, 'data.partial_note_drafts')
        ->assertJsonPath('data.partial_note_drafts.0.name', 'Schriftliche Arbeit')
        ->assertJsonPath('data.partial_note_drafts.0.entry_definition_ids', [$first->id, $second->id])
        ->assertJsonPath('data.partial_note_drafts.0.mode', 'custom_percent')
        ->assertJsonPath('data.partial_note_drafts.0.thresholds', ['1' => 90, '2' => 80, '3' => 65, '4' => 50]);

    $draftId = $create->json('data.partial_note_drafts.0.id');
    expect(Str::isUuid($draftId))->toBeTrue();

    $this->getJson('/api/admin/teaching/entry_areas')
        ->assertOk()
        ->assertJsonCount(1, 'data.0.partial_note_drafts')
        ->assertJsonPath('data.0.partial_note_drafts.0.id', $draftId)
        ->assertJsonPath('data.0.partial_note_drafts.0.entry_definition_ids', [$first->id, $second->id])
        ->assertJsonPath('data.0.partial_note_drafts.0.thresholds.1', 90);

    $this->putJson($url, [
        'id' => $draftId,
        'name' => 'Überarbeitete Teilnote',
        'entry_definition_ids' => [$second->id, $first->id],
        'mode' => 'over_50',
        'thresholds' => ['1' => 80, '2' => 70, '3' => 60, '4' => 50],
    ])->assertOk()
        ->assertJsonCount(1, 'data.partial_note_drafts')
        ->assertJsonPath('data.partial_note_drafts.0.id', $draftId)
        ->assertJsonPath('data.partial_note_drafts.0.name', 'Überarbeitete Teilnote')
        ->assertJsonPath('data.partial_note_drafts.0.mode', 'over_50')
        ->assertJsonPath('data.partial_note_drafts.0.entry_definition_ids', [$first->id, $second->id])
        ->assertJsonMissingPath('data.partial_note_drafts.0.thresholds');

    $fresh = $area->fresh();
    expect($fresh->partial_note_drafts)->toHaveCount(1)
        ->and($fresh->partial_note_drafts[0]['id'])->toBe($draftId)
        ->and($fresh->partial_note_drafts[0]['entry_definition_ids'])->toBe([$first->id, $second->id])
        ->and($fresh->partial_note_drafts[0])->not->toHaveKey('thresholds')
        ->and($fresh->name)->toBe('Mathematik')
        ->and($fresh->semester_count)->toBe(2)
        ->and($fresh->semester_1_weight)->toBe(40)
        ->and($fresh->semester_2_weight)->toBe(60)
        ->and($fresh->exclude_unassigned_from_grade)->toBeTrue()
        ->and($fresh->grading_part_groups)->toEqual($savedGroups)
        ->and($fresh->grading_level_weights)->toBeNull()
        ->and($first->fresh()->teaching_entry_grading_part_id)->toBeNull()
        ->and($second->fresh()->teaching_entry_grading_part_id)->toBeNull()
        ->and(TeachingEntryGradingPart::query()->where('teaching_entry_area_id', $area->id)->count())->toBe(1);

    $freshPart = $part->fresh();
    expect($freshPart->grading_group_id)->toBe($groupUuid)
        ->and((float) $freshPart->weight)->toBe(1.5);
});

test('partial note draft create update and group dissolve reuse assigned types without touching old structure', function () {
    $area = teachingEntryAreaFor($this->teacher, $this->schoolyear, 'Unabhängige Berechnung');
    $groupUuid = '18b12f8d-a9a2-4c09-bca4-000000000c02';
    $part = TeachingEntryGradingPart::factory()->create([
        'school_id' => $this->school->id,
        'schoolyear_id' => $this->schoolyear->id,
        'user_id' => $this->teacher->id,
        'teaching_entry_area_id' => $area->id,
        'name' => 'Bisheriger Benotungsteil',
        'grading_group_id' => $groupUuid,
        'weight' => 1.75,
    ]);
    $area->update([
        'semester_count' => 2,
        'semester_1_weight' => 45,
        'semester_2_weight' => 55,
        'grading_part_groups' => [[
            'id' => $groupUuid,
            'name' => 'Bisherige Gruppe',
            'part_ids' => [$part->id],
        ]],
        'grading_level_weights' => [['grading_group_id' => $groupUuid, 'weight' => 2]],
    ]);
    $assignedA = partialNotePointsEntryFor($area, $part->id, 20);
    $assignedB = partialNotePointsEntryFor($area, $part->id, 30);
    $assignedSign = partialNoteSignsEntryFor($area, $part->id);

    $areaAttributesBefore = collect($area->fresh()->getRawOriginal())
        ->except(['partial_note_drafts', 'updated_at'])
        ->all();
    $partsBefore = TeachingEntryGradingPart::query()->where('teaching_entry_area_id', $area->id)->orderBy('id')->get()
        ->map(fn (TeachingEntryGradingPart $item): array => $item->getRawOriginal())->all();
    $entriesBefore = TeachingEntryDefinition::query()->where('teaching_entry_area_id', $area->id)->orderBy('id')->get()
        ->map(fn (TeachingEntryDefinition $entry): array => $entry->getRawOriginal())->all();

    $url = "/api/admin/teaching/entry_areas/{$area->id}";
    $this->actingAs($this->teacher, 'sanctum');

    $pointsDraftId = $this->putJson($url.'/partial-note-drafts', [
        'name' => 'Neue Punkteberechnung',
        'entry_definition_ids' => [$assignedA->id],
        'mode' => 'at_50',
    ])->assertOk()->json('data.partial_note_drafts.0.id');

    $signDraftId = $this->putJson($url.'/partial-note-drafts', [
        'name' => 'Neue Zeichenberechnung',
        'entry_definition_ids' => [$assignedSign->id],
        'mode' => 'sign_grade',
        'thresholds' => [1 => 4, 2 => 2, 3 => 0, 4 => -2],
    ])->assertOk()->json('data.partial_note_drafts.1.id');

    $groupId = $this->putJson($url, [
        'partial_note_group' => ['name' => 'Neue Teilnotengruppe', 'member_ids' => [$pointsDraftId, $signDraftId]],
    ])->assertOk()->assertJsonCount(3, 'data.partial_note_drafts')->json('data.partial_note_drafts.2.id');

    $draftsBeforeUpdate = $area->fresh()->partial_note_drafts;

    $this->putJson($url.'/partial-note-drafts', [
        'id' => $pointsDraftId,
        'name' => 'Erweiterte Punkteberechnung',
        'entry_definition_ids' => [$assignedB->id, $assignedA->id],
        'mode' => 'over_50',
    ])->assertOk()
        ->assertJsonCount(3, 'data.partial_note_drafts')
        ->assertJsonPath('data.partial_note_drafts.0.id', $pointsDraftId)
        ->assertJsonPath('data.partial_note_drafts.0.entry_definition_ids', [$assignedA->id, $assignedB->id])
        ->assertJsonPath('data.partial_note_drafts.0.mode', 'over_50')
        ->assertJsonPath('data.partial_note_drafts.2.id', $groupId)
        ->assertJsonPath('data.partial_note_drafts.2.member_ids', [$pointsDraftId, $signDraftId]);

    $this->putJson($url, [
        'partial_note_group' => ['id' => $groupId, 'member_ids' => []],
    ])->assertOk()
        ->assertJsonCount(2, 'data.partial_note_drafts')
        ->assertJsonPath('data.partial_note_drafts.0.id', $pointsDraftId)
        ->assertJsonPath('data.partial_note_drafts.1.id', $signDraftId);

    $freshArea = $area->fresh();
    expect(collect($freshArea->getRawOriginal())->except(['partial_note_drafts', 'updated_at'])->all())->toEqual($areaAttributesBefore)
        ->and($freshArea->partial_note_drafts)->toHaveCount(2)
        ->and($freshArea->partial_note_drafts[0]['id'])->toBe($pointsDraftId)
        ->and($freshArea->partial_note_drafts[0]['entry_definition_ids'])->toBe([$assignedA->id, $assignedB->id])
        ->and($freshArea->partial_note_drafts[1]['id'])->toBe($signDraftId)
        ->and(TeachingEntryGradingPart::query()->where('teaching_entry_area_id', $area->id)->orderBy('id')->get()
            ->map(fn (TeachingEntryGradingPart $item): array => $item->getRawOriginal())->all())->toBe($partsBefore)
        ->and(TeachingEntryDefinition::query()->where('teaching_entry_area_id', $area->id)->orderBy('id')->get()
            ->map(fn (TeachingEntryDefinition $entry): array => $entry->getRawOriginal())->all())->toBe($entriesBefore)
        ->and($assignedA->fresh()->teaching_entry_grading_part_id)->toBe($part->id)
        ->and($assignedB->fresh()->teaching_entry_grading_part_id)->toBe($part->id)
        ->and($assignedSign->fresh()->teaching_entry_grading_part_id)->toBe($part->id)
        ->and($draftsBeforeUpdate)->toHaveCount(3);
});

test('partial note draft retry without id maps to identical selection and rejects overlapping selection', function () {
    $area = teachingEntryAreaFor($this->teacher, $this->schoolyear, 'Teilnoten');
    $a = partialNotePointsEntryFor($area, null, 20);
    $b = partialNotePointsEntryFor($area, null, 20);
    $c = partialNotePointsEntryFor($area, null, 20);
    $url = "/api/admin/teaching/entry_areas/{$area->id}/partial-note-drafts";

    $firstResponse = $this->actingAs($this->teacher, 'sanctum')->putJson($url, [
        'name' => 'Erster Entwurf',
        'entry_definition_ids' => [$b->id, $a->id],
        'mode' => 'at_50',
    ])->assertOk()->assertJsonCount(1, 'data.partial_note_drafts');
    $firstDraftId = $firstResponse->json('data.partial_note_drafts.0.id');

    $this->putJson($url, [
        'name' => 'Retry mit geänderter Einstellung',
        'entry_definition_ids' => [$a->id, $b->id],
        'mode' => 'over_50',
    ])->assertOk()
        ->assertJsonCount(1, 'data.partial_note_drafts')
        ->assertJsonPath('data.partial_note_drafts.0.id', $firstDraftId)
        ->assertJsonPath('data.partial_note_drafts.0.name', 'Retry mit geänderter Einstellung')
        ->assertJsonPath('data.partial_note_drafts.0.mode', 'over_50')
        ->assertJsonPath('data.partial_note_drafts.0.entry_definition_ids', [$a->id, $b->id]);

    $secondResponse = $this->putJson($url, [
        'name' => 'Zweiter Entwurf',
        'entry_definition_ids' => [$c->id],
        'mode' => 'at_50',
    ])->assertOk()->assertJsonCount(2, 'data.partial_note_drafts');
    $secondDraftId = $secondResponse->json('data.partial_note_drafts.1.id');
    expect($secondDraftId)->not->toBe($firstDraftId);

    $before = $area->fresh()->partial_note_drafts;
    $this->putJson($url, [
        'name' => 'Überlappender Entwurf',
        'entry_definition_ids' => [$b->id, $c->id],
        'mode' => 'at_50',
    ])->assertUnprocessable()->assertJsonValidationErrors('entry_definition_ids');

    expect($area->fresh()->partial_note_drafts)->toEqual($before);
});

test('partial note draft update returns 404 for unknown or foreign draft id without fallback', function () {
    $area = teachingEntryAreaFor($this->teacher, $this->schoolyear, 'Bereich A');
    $otherArea = teachingEntryAreaFor($this->teacher, $this->schoolyear, 'Bereich B');
    $a = partialNotePointsEntryFor($area, null, 20);
    $b = partialNotePointsEntryFor($area, null, 20);
    $otherEntry = partialNotePointsEntryFor($otherArea, null, 20);
    $urlA = "/api/admin/teaching/entry_areas/{$area->id}/partial-note-drafts";

    $draftId = $this->actingAs($this->teacher, 'sanctum')->putJson($urlA, [
        'name' => 'Entwurf A',
        'entry_definition_ids' => [$a->id, $b->id],
        'mode' => 'at_50',
    ])->assertOk()->json('data.partial_note_drafts.0.id');

    $otherDraftId = $this->putJson("/api/admin/teaching/entry_areas/{$otherArea->id}/partial-note-drafts", [
        'name' => 'Entwurf B',
        'entry_definition_ids' => [$otherEntry->id],
        'mode' => 'at_50',
    ])->assertOk()->json('data.partial_note_drafts.0.id');

    $snapshotA = $area->fresh()->partial_note_drafts;
    $snapshotB = $otherArea->fresh()->partial_note_drafts;

    $this->putJson($urlA, [
        'id' => (string) Str::uuid(),
        'name' => 'Unbekannte UUID mit identischer Auswahl',
        'entry_definition_ids' => [$b->id, $a->id],
        'mode' => 'over_50',
    ])->assertNotFound();

    $this->putJson($urlA, [
        'id' => $otherDraftId,
        'name' => 'Fremde Draft-ID aus Bereich B',
        'entry_definition_ids' => [$a->id, $b->id],
        'mode' => 'over_50',
    ])->assertNotFound();

    $this->putJson($urlA, [
        'id' => (string) Str::uuid(),
        'name' => 'Unbekannte UUID mit neuer Auswahl',
        'entry_definition_ids' => [$a->id],
        'mode' => 'at_50',
    ])->assertNotFound();

    expect($area->fresh()->partial_note_drafts)->toEqual($snapshotA)
        ->and($otherArea->fresh()->partial_note_drafts)->toEqual($snapshotB);
});

test('partial note draft update toggles membership in isolated draft json without live effects', function () {
    $area = teachingEntryAreaFor($this->teacher, $this->schoolyear, 'Bereich A');
    $otherArea = teachingEntryAreaFor($this->teacher, $this->schoolyear, 'Bereich B');
    $part = TeachingEntryGradingPart::factory()->create([
        'school_id' => $this->school->id,
        'schoolyear_id' => $this->schoolyear->id,
        'user_id' => $this->teacher->id,
        'teaching_entry_area_id' => $area->id,
        'name' => 'Bestandsteil',
        'weight' => 1.5,
    ]);
    $area->update([
        'semester_count' => 2,
        'semester_1_weight' => 40,
        'semester_2_weight' => 60,
        'exclude_unassigned_from_grade' => true,
    ]);

    $kept = partialNotePointsEntryFor($area, null, 20);
    $keptLive = partialNotePointsEntryFor($area, null, 30);
    $removed = partialNotePointsEntryFor($area, null, 25);
    $added = partialNotePointsEntryFor($area, null, 40);
    $otherDraftEntry = partialNotePointsEntryFor($area, null, 50);
    $foreignEntry = partialNotePointsEntryFor($otherArea, null, 20);

    $url = "/api/admin/teaching/entry_areas/{$area->id}/partial-note-drafts";
    $this->actingAs($this->teacher, 'sanctum');

    $draftId = $this->putJson($url, [
        'name' => 'Original',
        'entry_definition_ids' => [$removed->id, $keptLive->id, $kept->id],
        'mode' => 'at_50',
    ])->assertOk()->json('data.partial_note_drafts.0.id');

    $otherDraftId = $this->putJson($url, [
        'name' => 'Anderer Entwurf',
        'entry_definition_ids' => [$otherDraftEntry->id],
        'mode' => 'over_50',
    ])->assertOk()->json('data.partial_note_drafts.1.id');

    $this->putJson("/api/admin/teaching/entry_areas/{$otherArea->id}/partial-note-drafts", [
        'name' => 'Entwurf Bereich B',
        'entry_definition_ids' => [$foreignEntry->id],
        'mode' => 'at_50',
    ])->assertOk();

    $keptLive->update(['teaching_entry_grading_part_id' => $part->id]);

    $areaAttributesBefore = collect($area->fresh()->getRawOriginal())
        ->except(['partial_note_drafts', 'updated_at'])
        ->all();
    $entriesBefore = TeachingEntryDefinition::query()->where('teaching_entry_area_id', $area->id)->orderBy('id')->get()
        ->map(fn (TeachingEntryDefinition $entry): array => $entry->getRawOriginal())->all();
    $partsBefore = TeachingEntryGradingPart::query()->where('teaching_entry_area_id', $area->id)->orderBy('id')->get()
        ->map(fn (TeachingEntryGradingPart $item): array => $item->getRawOriginal())->all();
    $otherAreaDraftsBefore = $otherArea->fresh()->partial_note_drafts;

    $this->putJson($url, [
        'id' => $draftId,
        'name' => 'Getoggelte Teilnote',
        'entry_definition_ids' => [$added->id, $keptLive->id, $kept->id],
        'mode' => 'custom_points',
        'thresholds' => ['1' => 80, '2' => 60, '3' => 45, '4' => 30],
    ])->assertOk()
        ->assertJsonCount(2, 'data.partial_note_drafts')
        ->assertJsonPath('data.partial_note_drafts.0.id', $draftId)
        ->assertJsonPath('data.partial_note_drafts.0.name', 'Getoggelte Teilnote')
        ->assertJsonPath('data.partial_note_drafts.0.entry_definition_ids', [$kept->id, $keptLive->id, $added->id])
        ->assertJsonPath('data.partial_note_drafts.0.mode', 'custom_points')
        ->assertJsonPath('data.partial_note_drafts.0.thresholds.1', 80)
        ->assertJsonPath('data.partial_note_drafts.1.id', $otherDraftId)
        ->assertJsonPath('data.partial_note_drafts.1.name', 'Anderer Entwurf')
        ->assertJsonPath('data.partial_note_drafts.1.entry_definition_ids', [$otherDraftEntry->id])
        ->assertJsonPath('data.partial_note_drafts.1.mode', 'over_50');

    $freshArea = $area->fresh();
    expect($freshArea->partial_note_drafts)->toHaveCount(2)
        ->and($freshArea->partial_note_drafts[0]['entry_definition_ids'])->toBe([$kept->id, $keptLive->id, $added->id])
        ->and($freshArea->partial_note_drafts[1]['id'])->toBe($otherDraftId)
        ->and(collect($freshArea->getRawOriginal())->except(['partial_note_drafts', 'updated_at'])->all())->toEqual($areaAttributesBefore)
        ->and(TeachingEntryDefinition::query()->where('teaching_entry_area_id', $area->id)->orderBy('id')->get()
            ->map(fn (TeachingEntryDefinition $entry): array => $entry->getRawOriginal())->all())->toBe($entriesBefore)
        ->and(TeachingEntryGradingPart::query()->where('teaching_entry_area_id', $area->id)->orderBy('id')->get()
            ->map(fn (TeachingEntryGradingPart $item): array => $item->getRawOriginal())->all())->toBe($partsBefore)
        ->and($otherArea->fresh()->partial_note_drafts)->toEqual($otherAreaDraftsBefore);

    $this->putJson($url, [
        'id' => $otherDraftId,
        'name' => 'Anderer Entwurf erweitert',
        'entry_definition_ids' => [$otherDraftEntry->id, $removed->id],
        'mode' => 'over_50',
    ])->assertOk()
        ->assertJsonCount(2, 'data.partial_note_drafts')
        ->assertJsonPath('data.partial_note_drafts.0.id', $draftId)
        ->assertJsonPath('data.partial_note_drafts.0.entry_definition_ids', [$kept->id, $keptLive->id, $added->id])
        ->assertJsonPath('data.partial_note_drafts.1.id', $otherDraftId)
        ->assertJsonPath('data.partial_note_drafts.1.entry_definition_ids', [$removed->id, $otherDraftEntry->id]);

    $afterTakeover = $area->fresh()->partial_note_drafts;
    $this->putJson($url, [
        'id' => $draftId,
        'name' => 'Konflikt mit anderem Entwurf',
        'entry_definition_ids' => [$kept->id, $removed->id],
        'mode' => 'at_50',
    ])->assertUnprocessable()->assertJsonValidationErrors('entry_definition_ids');

    expect($area->fresh()->partial_note_drafts)->toEqual($afterTakeover)
        ->and($removed->fresh()->teaching_entry_grading_part_id)->toBeNull()
        ->and($added->fresh()->teaching_entry_grading_part_id)->toBeNull()
        ->and($keptLive->fresh()->teaching_entry_grading_part_id)->toBe($part->id);
});

test('partial note draft update rejects invalid toggled membership with 422 and keeps all drafts unchanged', function (string $case) {
    $area = teachingEntryAreaFor($this->teacher, $this->schoolyear, 'Bereich A');
    $otherArea = teachingEntryAreaFor($this->teacher, $this->schoolyear, 'Bereich B');
    $part = TeachingEntryGradingPart::factory()->create([
        'school_id' => $this->school->id,
        'schoolyear_id' => $this->schoolyear->id,
        'user_id' => $this->teacher->id,
        'teaching_entry_area_id' => $area->id,
    ]);
    $kept = partialNotePointsEntryFor($area, null, 20);
    $keptLive = partialNotePointsEntryFor($area, null, 30);
    $otherDraftEntry = partialNotePointsEntryFor($area, null, 20);
    $otherAreaEntry = partialNotePointsEntryFor($otherArea, null, 20);
    $foreignArea = teachingEntryAreaFor($this->otherTeacher, $this->schoolyear, 'Fremder Benutzer');
    $foreignUserEntry = partialNotePointsEntryFor($foreignArea, null, 20);
    $nonBenotung = partialNotePointsEntryFor($area, null, 20, ['category' => 'Weitere']);
    $signs = partialNotePointsEntryFor($area, null, null, ['properties_mode' => 'plus_minus']);

    $url = "/api/admin/teaching/entry_areas/{$area->id}/partial-note-drafts";
    $this->actingAs($this->teacher, 'sanctum');

    $this->putJson($url, [
        'name' => 'Erster Entwurf',
        'entry_definition_ids' => [$kept->id, $keptLive->id],
        'mode' => 'at_50',
    ])->assertOk();

    $draftId = $area->fresh()->partial_note_drafts[0]['id'];

    $this->putJson($url, [
        'name' => 'Zweiter Entwurf',
        'entry_definition_ids' => [$otherDraftEntry->id],
        'mode' => 'at_50',
    ])->assertOk();

    $keptLive->update(['teaching_entry_grading_part_id' => $part->id]);

    $ids = match ($case) {
        'other area entry' => [$kept->id, $otherAreaEntry->id],
        'other owner entry' => [$kept->id, $foreignUserEntry->id],
        'non Benotung category' => [$kept->id, $nonBenotung->id],
        'non points mode' => [$kept->id, $signs->id],
        'unknown entry id' => [$kept->id, 999999999],
        'overlapping other draft' => [$kept->id, $otherDraftEntry->id],
        'empty selection' => [],
        'duplicate selection' => [$kept->id, $kept->id],
    };

    $before = $area->fresh()->partial_note_drafts;
    $otherAreaBefore = $otherArea->fresh()->partial_note_drafts;
    $entriesBefore = TeachingEntryDefinition::query()->where('teaching_entry_area_id', $area->id)->orderBy('id')->get()
        ->map(fn (TeachingEntryDefinition $entry): array => $entry->getRawOriginal())->all();

    $this->putJson($url, [
        'id' => $draftId,
        'name' => 'Ungültige Änderung',
        'entry_definition_ids' => $ids,
        'mode' => 'over_50',
    ])->assertUnprocessable()->assertJsonValidationErrors(
        $case === 'duplicate selection' ? ['entry_definition_ids.0', 'entry_definition_ids.1'] : 'entry_definition_ids',
    );

    expect($area->fresh()->partial_note_drafts)->toEqual($before)
        ->and($otherArea->fresh()->partial_note_drafts)->toEqual($otherAreaBefore)
        ->and(TeachingEntryDefinition::query()->where('teaching_entry_area_id', $area->id)->orderBy('id')->get()
            ->map(fn (TeachingEntryDefinition $entry): array => $entry->getRawOriginal())->all())->toBe($entriesBefore);
})->with([
    'other area entry',
    'other owner entry',
    'non Benotung category',
    'non points mode',
    'unknown entry id',
    'overlapping other draft',
    'empty selection',
    'duplicate selection',
]);

test('partial note draft update uses new selection maximum for custom points thresholds', function () {
    $area = teachingEntryAreaFor($this->teacher, $this->schoolyear, 'Neue Maximalsumme');
    $a = partialNotePointsEntryFor($area, null, 20);
    $b = partialNotePointsEntryFor($area, null, 30);
    $c = partialNotePointsEntryFor($area, null, 80);
    $url = "/api/admin/teaching/entry_areas/{$area->id}/partial-note-drafts";

    $draftId = $this->actingAs($this->teacher, 'sanctum')->putJson($url, [
        'name' => 'Punktegrenzen',
        'entry_definition_ids' => [$a->id, $b->id],
        'mode' => 'custom_points',
        'thresholds' => ['1' => 45, '2' => 35, '3' => 25, '4' => 15],
    ])->assertOk()->json('data.partial_note_drafts.0.id');
    $before = $area->fresh()->partial_note_drafts;

    $this->putJson($url, [
        'id' => $draftId,
        'name' => 'Nach Wegnahme zu hoch',
        'entry_definition_ids' => [$a->id],
        'mode' => 'custom_points',
        'thresholds' => ['1' => 45, '2' => 35, '3' => 25, '4' => 15],
    ])->assertUnprocessable()->assertJsonValidationErrors('thresholds');

    expect($area->fresh()->partial_note_drafts)->toEqual($before);

    $this->putJson($url, [
        'id' => $draftId,
        'name' => 'Nach Hinzunahme höher möglich',
        'entry_definition_ids' => [$c->id, $a->id],
        'mode' => 'custom_points',
        'thresholds' => ['1' => 95, '2' => 80, '3' => 60, '4' => 40],
    ])->assertOk()
        ->assertJsonPath('data.partial_note_drafts.0.id', $draftId)
        ->assertJsonPath('data.partial_note_drafts.0.name', 'Nach Hinzunahme höher möglich')
        ->assertJsonPath('data.partial_note_drafts.0.entry_definition_ids', [$a->id, $c->id])
        ->assertJsonPath('data.partial_note_drafts.0.thresholds.1', 95);

    expect($area->fresh()->partial_note_drafts)->toHaveCount(1)
        ->and($a->fresh()->teaching_entry_grading_part_id)->toBeNull()
        ->and($b->fresh()->teaching_entry_grading_part_id)->toBeNull()
        ->and($c->fresh()->teaching_entry_grading_part_id)->toBeNull();
});

test('partial note draft area authorization matches existing area operations', function () {
    $area = teachingEntryAreaFor($this->teacher, $this->schoolyear, 'Geschützt');
    $entry = partialNotePointsEntryFor($area, null, 20);
    $url = "/api/admin/teaching/entry_areas/{$area->id}/partial-note-drafts";
    $payload = [
        'name' => 'Entwurf',
        'entry_definition_ids' => [$entry->id],
        'mode' => 'at_50',
    ];

    $this->putJson($url, $payload)->assertUnauthorized();

    $plainUser = User::factory()->create([
        'school_id' => $this->school->id,
        'schoolyear_id' => $this->schoolyear->id,
    ]);
    $plainUser->assignRole('user');
    $this->actingAs($plainUser, 'sanctum')->putJson($url, $payload)->assertForbidden();

    $this->actingAs($this->otherTeacher, 'sanctum')->putJson($url, $payload)->assertForbidden();

    $otherYear = Schoolyear::factory()->create(['school_id' => $this->school->id]);
    $otherYearArea = teachingEntryAreaFor($this->teacher, $otherYear, 'Anderes Schuljahr');
    $this->actingAs($this->teacher, 'sanctum')
        ->putJson("/api/admin/teaching/entry_areas/{$otherYearArea->id}/partial-note-drafts", $payload)
        ->assertForbidden();

    expect($area->fresh()->partial_note_drafts)->toBeNull()
        ->and($otherYearArea->fresh()->partial_note_drafts)->toBeNull();
});

test('partial note drafts only accept point definitions in the same scope and type', function (string $case) {
    $area = teachingEntryAreaFor($this->teacher, $this->schoolyear, 'Auswahl');
    $otherArea = teachingEntryAreaFor($this->teacher, $this->schoolyear, 'Fremder Bereich');
    $otherAreaEntry = partialNotePointsEntryFor($otherArea, null, 20);
    $foreignArea = teachingEntryAreaFor($this->otherTeacher, $this->schoolyear, 'Fremder Benutzer');
    $foreignUserEntry = partialNotePointsEntryFor($foreignArea, null, 20);
    $otherYear = Schoolyear::factory()->create(['school_id' => $this->school->id]);
    $otherYearArea = teachingEntryAreaFor($this->teacher, $otherYear, 'Anderes Jahr');
    $otherYearEntry = partialNotePointsEntryFor($otherYearArea, null, 20);
    $yearMismatchEntry = partialNotePointsEntryFor($area, null, 20, ['schoolyear_id' => $otherYear->id]);
    $userMismatchEntry = partialNotePointsEntryFor($area, null, 20, ['user_id' => $this->otherTeacher->id]);
    $nonBenotung = partialNotePointsEntryFor($area, null, 20, ['category' => 'Weitere']);
    $signs = partialNotePointsEntryFor($area, null, null, ['properties_mode' => 'plus_minus']);

    $ids = match ($case) {
        'unknown id' => [999999999],
        'other area same owner' => [$otherAreaEntry->id],
        'other user' => [$foreignUserEntry->id],
        'other schoolyear' => [$otherYearEntry->id],
        'schoolyear mismatch inside area' => [$yearMismatchEntry->id],
        'user mismatch inside area' => [$userMismatchEntry->id],
        'non Benotung category' => [$nonBenotung->id],
        'non points mode' => [$signs->id],
    };

    $this->actingAs($this->teacher, 'sanctum')
        ->putJson("/api/admin/teaching/entry_areas/{$area->id}/partial-note-drafts", [
            'name' => 'Entwurf',
            'entry_definition_ids' => $ids,
            'mode' => 'at_50',
        ])
        ->assertUnprocessable()
        ->assertJsonValidationErrors('entry_definition_ids');

    expect($area->fresh()->partial_note_drafts)->toBeNull();
})->with([
    'unknown id',
    'other area same owner',
    'other user',
    'other schoolyear',
    'schoolyear mismatch inside area',
    'user mismatch inside area',
    'non Benotung category',
    'non points mode',
]);

test('partial note draft edit allows unchanged point types in area even after grading part assignment', function () {
    $area = teachingEntryAreaFor($this->teacher, $this->schoolyear, 'Nachträgliche Zuordnung');
    $part = TeachingEntryGradingPart::factory()->create([
        'school_id' => $this->school->id,
        'schoolyear_id' => $this->schoolyear->id,
        'user_id' => $this->teacher->id,
        'teaching_entry_area_id' => $area->id,
    ]);
    $a = partialNotePointsEntryFor($area, null, 20);
    $b = partialNotePointsEntryFor($area, null, 20);
    $url = "/api/admin/teaching/entry_areas/{$area->id}/partial-note-drafts";

    $draftId = $this->actingAs($this->teacher, 'sanctum')->putJson($url, [
        'name' => 'Gemeinsame Punkte',
        'entry_definition_ids' => [$a->id, $b->id],
        'mode' => 'at_50',
    ])->assertOk()->json('data.partial_note_drafts.0.id');

    $b->update(['teaching_entry_grading_part_id' => $part->id]);

    $this->putJson($url, [
        'id' => $draftId,
        'name' => 'Gemeinsame Punkte angepasst',
        'entry_definition_ids' => [$b->id, $a->id],
        'mode' => 'custom_points',
        'thresholds' => ['1' => 35, '2' => 28, '3' => 22, '4' => 15],
    ])->assertOk()
        ->assertJsonPath('data.partial_note_drafts.0.id', $draftId)
        ->assertJsonPath('data.partial_note_drafts.0.mode', 'custom_points')
        ->assertJsonPath('data.partial_note_drafts.0.entry_definition_ids', [$a->id, $b->id]);

    expect($b->fresh()->teaching_entry_grading_part_id)->toBe($part->id)
        ->and($a->fresh()->teaching_entry_grading_part_id)->toBeNull();
});

test('partial note drafts validate base request fields with 422', function (string $case) {
    $area = teachingEntryAreaFor($this->teacher, $this->schoolyear, 'Basisvalidierung');
    $entry = partialNotePointsEntryFor($area, null, 20);
    $payload = [
        'name' => 'Gültiger Name',
        'entry_definition_ids' => [$entry->id],
        'mode' => 'custom_percent',
        'thresholds' => ['1' => 90, '2' => 80, '3' => 70, '4' => 60],
    ];

    $payload = match ($case) {
        'empty entry ids' => [...$payload, 'entry_definition_ids' => []],
        'duplicate entry ids' => [...$payload, 'entry_definition_ids' => [$entry->id, $entry->id]],
        'name too long' => [...$payload, 'name' => str_repeat('a', 101)],
        'blank name' => [...$payload, 'name' => '   '],
        'unknown mode' => [...$payload, 'mode' => 'at_60'],
        'non uuid id' => [...$payload, 'id' => 'keine-uuid'],
        'missing thresholds' => array_diff_key($payload, ['thresholds' => true]),
    };

    $this->actingAs($this->teacher, 'sanctum')
        ->putJson("/api/admin/teaching/entry_areas/{$area->id}/partial-note-drafts", $payload)
        ->assertUnprocessable();

    expect($area->fresh()->partial_note_drafts)->toBeNull();
})->with([
    'empty entry ids',
    'duplicate entry ids',
    'name too long',
    'blank name',
    'unknown mode',
    'non uuid id',
    'missing thresholds',
]);

test('partial note drafts reject invalid manual thresholds with 422 and keep stored draft unchanged', function (string $mode, mixed $thresholds) {
    $area = teachingEntryAreaFor($this->teacher, $this->schoolyear, 'Schwellen');
    $entry = partialNotePointsEntryFor($area, null, 20);
    $url = "/api/admin/teaching/entry_areas/{$area->id}/partial-note-drafts";

    $draftId = $this->actingAs($this->teacher, 'sanctum')->putJson($url, [
        'name' => 'Grenzen',
        'entry_definition_ids' => [$entry->id],
        'mode' => 'at_50',
    ])->assertOk()->json('data.partial_note_drafts.0.id');
    $before = $area->fresh()->partial_note_drafts;

    $this->putJson($url, [
        'id' => $draftId,
        'name' => 'Ungültige Grenzen',
        'entry_definition_ids' => [$entry->id],
        'mode' => $mode,
        'thresholds' => $thresholds,
    ])->assertUnprocessable()->assertJsonValidationErrors('thresholds');

    expect($area->fresh()->partial_note_drafts)->toEqual($before);
})->with([
    'percent missing grade 4' => ['custom_percent', ['1' => 90, '2' => 80, '3' => 70]],
    'percent extra grade 5' => ['custom_percent', ['1' => 90, '2' => 80, '3' => 70, '4' => 60, '5' => 50]],
    'percent plain list' => ['custom_percent', [90, 80, 70, 60]],
    'percent above 100' => ['custom_percent', ['1' => 100.1, '2' => 80, '3' => 70, '4' => 60]],
    'percent zero note 4' => ['custom_percent', ['1' => 90, '2' => 80, '3' => 70, '4' => 0]],
    'percent equal thresholds' => ['custom_percent', ['1' => 80, '2' => 80, '3' => 70, '4' => 60]],
    'percent inverted thresholds' => ['custom_percent', ['1' => 90, '2' => 70, '3' => 80, '4' => 60]],
    'points negative threshold' => ['custom_points', ['1' => 50, '2' => 40, '3' => 30, '4' => -1]],
    'points infinite value' => ['custom_points', ['1' => '1e999', '2' => 40, '3' => 30, '4' => 10]],
    'points non numeric string' => ['custom_points', ['1' => 50, '2' => 'hoch', '3' => 30, '4' => 10]],
    'points boolean value' => ['custom_points', ['1' => true, '2' => 40, '3' => 30, '4' => 10]],
    'null thresholds' => ['custom_points', null],
    'scalar thresholds' => ['custom_percent', '90'],
]);

test('partial note custom points thresholds respect maximum sum only when all maxima are known and positive', function () {
    $area = teachingEntryAreaFor($this->teacher, $this->schoolyear, 'Punkteobergrenze');
    $a = partialNotePointsEntryFor($area, null, 20);
    $b = partialNotePointsEntryFor($area, null, 30);
    $c = partialNotePointsEntryFor($area, null, null);
    $url = "/api/admin/teaching/entry_areas/{$area->id}/partial-note-drafts";

    $this->actingAs($this->teacher, 'sanctum')->putJson($url, [
        'name' => 'Bekannte Summe',
        'entry_definition_ids' => [$a->id, $b->id],
        'mode' => 'custom_points',
        'thresholds' => ['1' => 50, '2' => 40, '3' => 30, '4' => 20],
    ])->assertOk()->assertJsonPath('data.partial_note_drafts.0.thresholds.1', 50);

    $draftId = $area->fresh()->partial_note_drafts[0]['id'];
    $before = $area->fresh()->partial_note_drafts;

    $this->putJson($url, [
        'id' => $draftId,
        'name' => 'Über Summe',
        'entry_definition_ids' => [$a->id, $b->id],
        'mode' => 'custom_points',
        'thresholds' => ['1' => 50.5, '2' => 40, '3' => 30, '4' => 20],
    ])->assertUnprocessable()->assertJsonValidationErrors('thresholds');

    expect($area->fresh()->partial_note_drafts)->toEqual($before);

    $this->putJson($url, [
        'name' => 'Unbekannte Summe',
        'entry_definition_ids' => [$c->id],
        'mode' => 'custom_points',
        'thresholds' => ['1' => 80, '2' => 60, '3' => 40, '4' => 10],
    ])->assertOk()->assertJsonCount(2, 'data.partial_note_drafts');

    $d = partialNotePointsEntryFor($area, null, 25);
    $this->putJson($url, [
        'name' => 'Prozentgrenze 100 erlaubt',
        'entry_definition_ids' => [$d->id],
        'mode' => 'custom_percent',
        'thresholds' => ['1' => 100, '2' => 80, '3' => 60, '4' => 40],
    ])->assertOk()->assertJsonPath('data.partial_note_drafts.2.thresholds.1', 100);
});

test('partial note drafts limit stored draft count defensively without blocking updates', function () {
    $area = teachingEntryAreaFor($this->teacher, $this->schoolyear, 'Limit');
    $a = partialNotePointsEntryFor($area, null, 20);
    $b = partialNotePointsEntryFor($area, null, 20);
    $existingUuid = (string) Str::uuid();
    $seeded = [[
        'id' => $existingUuid,
        'name' => 'Bestehender Entwurf',
        'entry_definition_ids' => [$a->id],
        'mode' => 'at_50',
    ]];
    for ($i = 1; $i < 100; $i++) {
        $seeded[] = [
            'id' => (string) Str::uuid(),
            'name' => 'Entwurf '.$i,
            'entry_definition_ids' => [9000000 + $i],
            'mode' => 'at_50',
        ];
    }
    $area->update(['partial_note_drafts' => $seeded]);

    $url = "/api/admin/teaching/entry_areas/{$area->id}/partial-note-drafts";
    $this->actingAs($this->teacher, 'sanctum');

    $this->putJson($url, [
        'name' => 'Über Limit',
        'entry_definition_ids' => [$b->id],
        'mode' => 'at_50',
    ])->assertUnprocessable()->assertJsonValidationErrors('partial_note_drafts');

    $this->putJson($url, [
        'id' => $existingUuid,
        'name' => 'Aktualisiert trotz Limit',
        'entry_definition_ids' => [$a->id],
        'mode' => 'over_50',
    ])->assertOk()->assertJsonPath('data.partial_note_drafts.0.name', 'Aktualisiert trotz Limit');

    expect($area->fresh()->partial_note_drafts)->toHaveCount(100);
});

test('previous schoolyear import does not copy partial note drafts', function () {
    $this->schoolyear->update(['concerns' => '2026/27']);
    $previousSchoolyear = Schoolyear::factory()->create([
        'school_id' => $this->school->id,
        'concerns' => '2025/26',
    ]);
    $sourceArea = teachingEntryAreaFor($this->teacher, $previousSchoolyear, 'Unterstufe');
    $sourceEntry = partialNotePointsEntryFor($sourceArea, null, 20);
    $sourceArea->update([
        'partial_note_drafts' => [[
            'id' => (string) Str::uuid(),
            'name' => 'Alter Entwurf',
            'entry_definition_ids' => [$sourceEntry->id],
            'mode' => 'at_50',
        ]],
    ]);

    $this->actingAs($this->teacher, 'sanctum')
        ->postJson('/api/admin/teaching/entry-area-imports')
        ->assertCreated()
        ->assertJsonPath('data.areas.0.partial_note_drafts', []);

    $copiedArea = TeachingEntryArea::query()
        ->where('user_id', $this->teacher->id)
        ->where('schoolyear_id', $this->schoolyear->id)
        ->firstOrFail();

    expect($copiedArea->partial_note_drafts)->toBeNull()
        ->and($sourceArea->fresh()->partial_note_drafts)->toHaveCount(1);
});

test('partial note drafts return 409 on save and empty list on read when storage column is missing', function () {
    $area = teachingEntryAreaFor($this->teacher, $this->schoolyear, 'Unmigriert');
    $entry = partialNotePointsEntryFor($area, null, 20);

    Schema::partialMock();
    Schema::shouldReceive('hasColumn')
        ->with('teaching_entry_areas', 'partial_note_drafts')
        ->andReturn(false);
    Schema::shouldReceive('hasColumn')
        ->withAnyArgs()
        ->andReturnUsing(fn (string $table, string $column): bool => DB::connection()->getSchemaBuilder()->hasColumn($table, $column))
        ->byDefault();

    $this->actingAs($this->teacher, 'sanctum')
        ->putJson("/api/admin/teaching/entry_areas/{$area->id}/partial-note-drafts", [
            'name' => 'Nicht speicherbar',
            'entry_definition_ids' => [$entry->id],
            'mode' => 'at_50',
        ])
        ->assertConflict()
        ->assertJsonPath('message', 'Der Speicher für Teilnoten-Entwürfe ist noch nicht eingerichtet.');

    $this->getJson('/api/admin/teaching/entry_areas')
        ->assertOk()
        ->assertJsonPath('data.0.partial_note_drafts', []);

    expect($area->fresh()->partial_note_drafts)->toBeNull();
});

function partialNoteSignsEntryFor(TeachingEntryArea $area, ?int $gradingPartId = null, string $propertiesMode = 'plus_minus', array $fixedProperties = ['+', '-'], array $overrides = []): TeachingEntryDefinition
{
    static $sequence = 0;
    $sequence++;

    return TeachingEntryDefinition::factory()->create([
        'school_id' => $area->school_id,
        'schoolyear_id' => $area->schoolyear_id,
        'user_id' => $area->user_id,
        'teaching_entry_area_id' => $area->id,
        'teaching_entry_grading_part_id' => $gradingPartId,
        'short_name' => 'PS'.$sequence,
        'category' => 'Benotung',
        'has_properties' => true,
        'properties_mode' => $propertiesMode,
        'maximum_points' => null,
        'fixed_properties' => $fixedProperties,
        ...$overrides,
    ]);
}

test('partial note sign drafts persist saldo thresholds and switch modes without live effects', function () {
    $area = teachingEntryAreaFor($this->teacher, $this->schoolyear, 'Zeichenteilnoten');
    $groupUuid = '18b12f8d-a9a2-4c09-bca4-000000000d01';
    $part = TeachingEntryGradingPart::factory()->create([
        'school_id' => $this->school->id,
        'schoolyear_id' => $this->schoolyear->id,
        'user_id' => $this->teacher->id,
        'teaching_entry_area_id' => $area->id,
        'name' => 'Zeichenbestand',
        'grading_group_id' => $groupUuid,
        'weight' => 1.5,
        'points_assessment_mode' => 'sign_grade',
        'sign_grade_thresholds' => [4 => -1, 3 => 0, 2 => 1, 1 => 2],
    ]);
    $area->update([
        'semester_count' => 2,
        'semester_1_weight' => 40,
        'semester_2_weight' => 60,
        'exclude_unassigned_from_grade' => true,
        'grading_part_groups' => [[
            'id' => $groupUuid,
            'name' => 'Bestandsgruppe',
            'part_ids' => [$part->id],
        ]],
    ]);

    $plusMinus = partialNoteSignsEntryFor($area, null, 'plus_minus', ['+', '-']);
    $plusOnly = partialNoteSignsEntryFor($area, null, 'plus', ['+', '++']);
    $legacyFixed = partialNoteSignsEntryFor($area, null, 'fixed', ['+', '-', '0', '~', '++', '−']);
    $legacyFree = partialNoteSignsEntryFor($area, null, 'free', ['+', '-']);
    $points = partialNotePointsEntryFor($area, null, 20);
    $expectedIds = collect([$plusMinus->id, $plusOnly->id, $legacyFixed->id, $legacyFree->id])->sort(SORT_NUMERIC)->values()->all();

    $areaAttributesBefore = collect($area->fresh()->getRawOriginal())
        ->except(['partial_note_drafts', 'updated_at'])
        ->all();
    $entriesBefore = TeachingEntryDefinition::query()->where('teaching_entry_area_id', $area->id)->orderBy('id')->get()
        ->map(fn (TeachingEntryDefinition $entry): array => $entry->getRawOriginal())->all();
    $partsBefore = TeachingEntryGradingPart::query()->where('teaching_entry_area_id', $area->id)->orderBy('id')->get()
        ->map(fn (TeachingEntryGradingPart $item): array => $item->getRawOriginal())->all();

    $url = "/api/admin/teaching/entry_areas/{$area->id}/partial-note-drafts";
    $this->actingAs($this->teacher, 'sanctum');

    $create = $this->putJson($url, [
        'name' => '  Mitarbeit Plus/Minus  ',
        'entry_definition_ids' => [$legacyFree->id, $legacyFixed->id, $plusOnly->id, $plusMinus->id],
        'mode' => 'sign_grade',
        'thresholds' => ['1' => 4, '2' => 2, '3' => 0, '4' => -2],
        'sign_grade_thresholds' => [4 => -2, 3 => 0, 2 => 2, 1 => 4],
        'exclude_unassigned_from_grade' => false,
        'semester_count' => 1,
        'grading_part_groups' => [],
    ]);

    $create->assertOk()
        ->assertJsonCount(1, 'data.partial_note_drafts')
        ->assertJsonPath('data.partial_note_drafts.0.name', 'Mitarbeit Plus/Minus')
        ->assertJsonPath('data.partial_note_drafts.0.entry_definition_ids', $expectedIds)
        ->assertJsonPath('data.partial_note_drafts.0.mode', 'sign_grade')
        ->assertJsonPath('data.partial_note_drafts.0.thresholds', [1 => 4, 2 => 2, 3 => 0, 4 => -2]);

    $draftId = $create->json('data.partial_note_drafts.0.id');
    expect(Str::isUuid($draftId))->toBeTrue();

    $storedDraft = $area->fresh()->partial_note_drafts[0];
    expect($storedDraft['thresholds'])->toEqual([1 => 4, 2 => 2, 3 => 0, 4 => -2]);

    $this->getJson('/api/admin/teaching/entry_areas')
        ->assertOk()
        ->assertJsonPath('data.0.partial_note_drafts.0.id', $draftId)
        ->assertJsonPath('data.0.partial_note_drafts.0.mode', 'sign_grade')
        ->assertJsonPath('data.0.partial_note_drafts.0.thresholds', [1 => 4, 2 => 2, 3 => 0, 4 => -2]);

    $targetId = $this->putJson($url, [
        'name' => 'Zielnote',
        'entry_definition_ids' => [$points->id],
        'mode' => 'at_50',
    ])->assertOk()->json('data.partial_note_drafts.1.id');

    $this->putJson($url, [
        'id' => $draftId,
        'name' => 'Zeichen anpassen',
        'entry_definition_ids' => [$plusMinus->id, $legacyFree->id, $legacyFixed->id, $plusOnly->id],
        'mode' => 'sign_adjust',
        'target_partial_note_id' => $targetId,
        'adjustment_method' => 'earned_points_percent',
        'adjustment_percent' => 5.25,
        'thresholds' => ['1' => 5, '2' => 3, '3' => 1, '4' => -1],
    ])->assertOk()
        ->assertJsonCount(2, 'data.partial_note_drafts')
        ->assertJsonPath('data.partial_note_drafts.0.id', $draftId)
        ->assertJsonPath('data.partial_note_drafts.0.name', 'Zeichen anpassen')
        ->assertJsonPath('data.partial_note_drafts.0.mode', 'sign_adjust')
        ->assertJsonPath('data.partial_note_drafts.0.target_partial_note_id', $targetId)
        ->assertJsonPath('data.partial_note_drafts.0.adjustment_method', 'earned_points_percent')
        ->assertJsonPath('data.partial_note_drafts.0.adjustment_percent', 5.25)
        ->assertJsonPath('data.partial_note_drafts.0.entry_definition_ids', $expectedIds)
        ->assertJsonMissingPath('data.partial_note_drafts.0.thresholds');

    $this->getJson('/api/admin/teaching/entry_areas')
        ->assertOk()
        ->assertJsonPath('data.0.partial_note_drafts.0.target_partial_note_id', $targetId)
        ->assertJsonPath('data.0.partial_note_drafts.0.adjustment_method', 'earned_points_percent')
        ->assertJsonPath('data.0.partial_note_drafts.0.adjustment_percent', 5.25);

    $this->putJson($url, [
        'name' => 'Retry ohne ID wechselt zurück',
        'entry_definition_ids' => [$legacyFixed->id, $plusMinus->id, $legacyFree->id, $plusOnly->id],
        'mode' => 'sign_grade',
        'thresholds' => [1 => 5, 2 => 3, 3 => 1, 4 => -1],
        'target_partial_note_id' => $targetId,
        'adjustment_method' => 'earned_points_percent',
        'adjustment_percent' => 5.25,
    ])->assertOk()
        ->assertJsonCount(2, 'data.partial_note_drafts')
        ->assertJsonPath('data.partial_note_drafts.0.id', $draftId)
        ->assertJsonPath('data.partial_note_drafts.0.name', 'Retry ohne ID wechselt zurück')
        ->assertJsonPath('data.partial_note_drafts.0.mode', 'sign_grade')
        ->assertJsonMissingPath('data.partial_note_drafts.0.target_partial_note_id')
        ->assertJsonMissingPath('data.partial_note_drafts.0.adjustment_method')
        ->assertJsonMissingPath('data.partial_note_drafts.0.adjustment_percent')
        ->assertJsonPath('data.partial_note_drafts.0.thresholds', [1 => 5, 2 => 3, 3 => 1, 4 => -1]);

    $freshArea = $area->fresh();
    $finalDraft = $freshArea->partial_note_drafts[0];
    expect($freshArea->partial_note_drafts)->toHaveCount(2)
        ->and(array_keys($finalDraft))->toEqualCanonicalizing(['id', 'name', 'entry_definition_ids', 'mode', 'thresholds'])
        ->and(collect($freshArea->getRawOriginal())->except(['partial_note_drafts', 'updated_at'])->all())->toEqual($areaAttributesBefore)
        ->and(TeachingEntryDefinition::query()->where('teaching_entry_area_id', $area->id)->orderBy('id')->get()
            ->map(fn (TeachingEntryDefinition $entry): array => $entry->getRawOriginal())->all())->toBe($entriesBefore)
        ->and(TeachingEntryGradingPart::query()->where('teaching_entry_area_id', $area->id)->orderBy('id')->get()
            ->map(fn (TeachingEntryGradingPart $item): array => $item->getRawOriginal())->all())->toBe($partsBefore);
});

test('partial note weights are saved together without changing adjustments or the area name', function () {
    $area = teachingEntryAreaFor($this->teacher, $this->schoolyear, 'Gewichtete Teilnoten');
    $points = partialNotePointsEntryFor($area, null, 20);
    $own = [
        'id' => (string) Str::uuid(),
        'name' => 'Aufträge',
        'entry_definition_ids' => [$points->id],
        'mode' => 'at_50',
    ];
    $second = [
        'id' => (string) Str::uuid(),
        'name' => 'Mitarbeit',
        'entry_definition_ids' => [partialNoteSignsEntryFor($area)->id],
        'mode' => 'sign_grade',
        'thresholds' => [1 => 4, 2 => 2, 3 => 0, 4 => -2],
    ];
    $adjustment = [
        'id' => (string) Str::uuid(),
        'name' => 'Anpassung',
        'entry_definition_ids' => [partialNoteSignsEntryFor($area)->id],
        'mode' => 'sign_adjust',
        'target_partial_note_id' => $own['id'],
        'adjustment_method' => 'earned_points_percent',
        'adjustment_percent' => 5,
    ];
    $area->update(['partial_note_drafts' => [$own, $second, $adjustment]]);
    $url = "/api/admin/teaching/entry_areas/{$area->id}";
    $weights = ['partial_note_weights' => [
        ['id' => $second['id'], 'weight' => 1],
        ['id' => $own['id'], 'weight' => 2.5],
    ]];

    $this->actingAs($this->otherTeacher, 'sanctum')->putJson($url, $weights)->assertForbidden();
    expect($area->fresh()->partial_note_drafts)->toEqual([$own, $second, $adjustment]);

    $this->actingAs($this->teacher, 'sanctum')->putJson($url, $weights)->assertOk()
        ->assertJsonPath('data.name', $area->name)
        ->assertJsonPath('data.partial_note_drafts.0.weight', 2.5)
        ->assertJsonPath('data.partial_note_drafts.1.weight', 1)
        ->assertJsonMissingPath('data.partial_note_drafts.2.weight');

    $this->putJson($url.'/partial-note-drafts', [...$own, 'name' => 'Geänderte Aufträge'])
        ->assertOk()->assertJsonPath('data.partial_note_drafts.0.weight', 2.5);

    $this->getJson('/api/admin/teaching/entry_areas')->assertOk()
        ->assertJsonPath('data.0.partial_note_drafts.0.weight', 2.5)
        ->assertJsonPath('data.0.partial_note_drafts.2.target_partial_note_id', $own['id']);

    $this->putJson($url.'/partial-note-drafts', [
        ...$second,
        'mode' => 'sign_adjust',
        'target_partial_note_id' => $own['id'],
        'adjustment_method' => 'earned_points_percent',
        'adjustment_percent' => 5,
    ])->assertOk()
        ->assertJsonMissingPath('data.partial_note_drafts.1.weight');
    expect($area->fresh()->partial_note_drafts[1])->not->toHaveKey('weight');
});

test('partial note weights reject stale, unrelated or invalid weights without partial writes', function (string $case, string $errorField) {
    $area = teachingEntryAreaFor($this->teacher, $this->schoolyear, 'Teilnotengewichte');
    $ids = [(string) Str::uuid(), (string) Str::uuid(), (string) Str::uuid()];
    $drafts = [
        ['id' => $ids[0], 'name' => 'Punkte', 'mode' => 'at_50', 'entry_definition_ids' => [partialNotePointsEntryFor($area, null, 20)->id]],
        ['id' => $ids[1], 'name' => 'Zeichen', 'mode' => 'sign_grade', 'entry_definition_ids' => [partialNoteSignsEntryFor($area)->id]],
        ['id' => $ids[2], 'name' => 'Anpassung', 'mode' => 'sign_adjust', 'entry_definition_ids' => [partialNoteSignsEntryFor($area)->id]],
    ];
    $area->update(['partial_note_drafts' => $drafts]);
    $second = match ($case) {
        'adjustment' => ['id' => $ids[2], 'weight' => 1],
        'unknown id' => ['id' => (string) Str::uuid(), 'weight' => 1],
        'duplicate' => ['id' => $ids[0], 'weight' => 1],
        'zero' => ['id' => $ids[1], 'weight' => 0],
        'too precise' => ['id' => $ids[1], 'weight' => 1.23456],
        default => ['id' => $ids[1], 'weight' => 1],
    };
    $weights = [['id' => $ids[0], 'weight' => 2]];
    if ($case !== 'omitted') {
        $weights[] = $second;
    }

    $this->actingAs($this->teacher, 'sanctum')
        ->putJson("/api/admin/teaching/entry_areas/{$area->id}", ['partial_note_weights' => $weights])
        ->assertUnprocessable()
        ->assertJsonValidationErrors($errorField);

    expect($area->fresh()->partial_note_drafts)->toEqual($drafts);
})->with([
    'adjustment' => ['adjustment', 'partial_note_weights'],
    'unknown id' => ['unknown id', 'partial_note_weights'],
    'duplicate' => ['duplicate', 'partial_note_weights.1.id'],
    'zero' => ['zero', 'partial_note_weights.1.weight'],
    'too precise' => ['too precise', 'partial_note_weights.1.weight'],
    'omitted' => ['omitted', 'partial_note_weights'],
]);

test('partial note grouping preserves inner weights and saves the direct exam and group as separate weighted nodes', function () {
    $area = teachingEntryAreaFor($this->teacher, $this->schoolyear, 'Teilnotenstruktur');
    $entries = [partialNotePointsEntryFor($area), partialNoteSignsEntryFor($area)];
    $examination = partialNoteSignsEntryFor($area, null, 'fixed', ['1', '2', '3', '4', '5']);
    $points = ['id' => (string) Str::uuid(), 'name' => 'Aufträge', 'mode' => 'at_50', 'entry_definition_ids' => [$entries[0]->id], 'weight' => 60];
    $signs = ['id' => (string) Str::uuid(), 'name' => 'Mitarbeit', 'mode' => 'sign_grade', 'entry_definition_ids' => [$entries[1]->id], 'weight' => 40,
        'thresholds' => [1 => 4, 2 => 2, 3 => 0, 4 => -2]];
    $area->update(['partial_note_drafts' => [$points, $signs]]);
    $url = "/api/admin/teaching/entry_areas/{$area->id}";
    $this->actingAs($this->teacher, 'sanctum');

    $group = ['name' => 'Laufende Leistungen', 'member_ids' => [$points['id'], $signs['id']]];
    $groupId = $this->putJson($url, ['partial_note_group' => $group])->assertOk()
        ->assertJsonPath('data.partial_note_drafts.0.weight', 60)
        ->assertJsonPath('data.partial_note_drafts.1.weight', 40)
        ->assertJsonPath('data.partial_note_drafts.2.mode', 'draft_group')
        ->assertJsonPath('data.partial_note_drafts.2.member_ids', $group['member_ids'])
        ->assertJsonPath('data.partial_note_drafts.2.weight', 1)
        ->json('data.partial_note_drafts.2.id');

    $examDraft = ['name' => 'Prüfung', 'mode' => 'direct_grade', 'entry_definition_ids' => [$examination->id]];
    $examId = $this->putJson($url.'/partial-note-drafts', $examDraft)->assertOk()
        ->assertJsonPath('data.partial_note_drafts.3.mode', 'direct_grade')
        ->assertJsonMissingPath('data.partial_note_drafts.3.weight')
        ->json('data.partial_note_drafts.3.id');

    $this->putJson($url, ['partial_note_weights' => [
        ['id' => $points['id'], 'weight' => 60],
        ['id' => $signs['id'], 'weight' => 40],
        ['id' => $groupId, 'weight' => 2],
        ['id' => $examId, 'weight' => 1],
    ]])->assertOk()
        ->assertJsonPath('data.partial_note_drafts.0.weight', 60)
        ->assertJsonPath('data.partial_note_drafts.1.weight', 40)
        ->assertJsonPath('data.partial_note_drafts.2.weight', 2)
        ->assertJsonPath('data.partial_note_drafts.3.weight', 1);

    $this->putJson($url, ['partial_note_group' => [...$group, 'id' => $groupId, 'name' => 'Unterricht']])->assertOk()
        ->assertJsonPath('data.partial_note_drafts.2.name', 'Unterricht')
        ->assertJsonPath('data.partial_note_drafts.2.weight', 2);

    $this->getJson('/api/admin/teaching/entry_areas')->assertOk()
        ->assertJsonPath('data.0.partial_note_drafts.2.member_ids', $group['member_ids']);

    $this->putJson($url, ['partial_note_group' => ['id' => $groupId, 'member_ids' => []]])->assertOk()
        ->assertJsonCount(3, 'data.partial_note_drafts')
        ->assertJsonPath('data.partial_note_drafts.0.weight', 60)
        ->assertJsonPath('data.partial_note_drafts.1.weight', 40)
        ->assertJsonPath('data.partial_note_drafts.2.id', $examId);
    expect($examination->fresh()->teaching_entry_grading_part_id)->toBeNull();
});

test('partial note grouping rejects overlaps and incompatible notes without writing changes', function () {
    $area = teachingEntryAreaFor($this->teacher, $this->schoolyear, 'Teilnotengruppen');
    $points = ['id' => (string) Str::uuid(), 'name' => 'Punkte', 'mode' => 'at_50', 'entry_definition_ids' => [partialNotePointsEntryFor($area)->id]];
    $signs = ['id' => (string) Str::uuid(), 'name' => 'Zeichen', 'mode' => 'sign_grade', 'entry_definition_ids' => [partialNoteSignsEntryFor($area)->id]];
    $outer = ['id' => (string) Str::uuid(), 'name' => 'Außen', 'mode' => 'at_50', 'entry_definition_ids' => [partialNotePointsEntryFor($area)->id]];
    $adjustment = ['id' => (string) Str::uuid(), 'name' => 'Anpassung', 'mode' => 'sign_adjust', 'entry_definition_ids' => [partialNoteSignsEntryFor($area)->id]];
    $group = ['id' => (string) Str::uuid(), 'name' => 'Gruppe', 'mode' => 'draft_group', 'entry_definition_ids' => [], 'member_ids' => [$points['id'], $signs['id']]];
    $original = [$points, $signs, $outer, $adjustment, $group];
    $area->update(['partial_note_drafts' => $original]);
    $storedOriginal = $area->fresh()->partial_note_drafts;
    $url = "/api/admin/teaching/entry_areas/{$area->id}";
    $this->actingAs($this->teacher, 'sanctum');

    foreach ([
        [$outer['id']],
        [$outer['id'], $signs['id']],
        [$outer['id'], $adjustment['id']],
        [$outer['id'], $group['id']],
        [$outer['id'], (string) Str::uuid()],
        [$outer['id'], $outer['id']],
    ] as $members) {
        $this->putJson($url, ['partial_note_group' => ['name' => 'Andere Gruppe', 'member_ids' => $members]])->assertUnprocessable();
    }

    $this->putJson($url.'/partial-note-drafts', [
        ...$signs, 'mode' => 'sign_adjust', 'target_partial_note_id' => $adjustment['id'],
        'adjustment_method' => 'earned_points_percent', 'adjustment_percent' => 5,
    ])->assertUnprocessable()->assertJsonValidationErrors('target_partial_note_id');

    $this->putJson($url.'/partial-note-drafts', [
        'name' => 'Keine Standardnote', 'mode' => 'direct_grade', 'entry_definition_ids' => $points['entry_definition_ids'],
    ])->assertUnprocessable()->assertJsonValidationErrors('entry_definition_ids');
    expect($area->fresh()->partial_note_drafts)->toBe($storedOriginal);
});

test('partial note switch to adjustment dissolves a two member group and transfers its outer weight', function () {
    $area = teachingEntryAreaFor($this->teacher, $this->schoolyear, 'Gruppenauflösung');
    $target = [
        'id' => (string) Str::uuid(),
        'name' => 'Zielnote',
        'entry_definition_ids' => [partialNotePointsEntryFor($area, null, 20)->id],
        'mode' => 'at_50',
        'weight' => 1,
    ];
    $source = [
        'id' => (string) Str::uuid(),
        'name' => 'Zeichennote',
        'entry_definition_ids' => [partialNoteSignsEntryFor($area)->id],
        'mode' => 'sign_grade',
        'thresholds' => [1 => 4, 2 => 2, 3 => 0, 4 => -2],
        'weight' => 3,
    ];
    $outside = [
        'id' => (string) Str::uuid(),
        'name' => 'Außerhalb',
        'entry_definition_ids' => [partialNotePointsEntryFor($area, null, 30)->id],
        'mode' => 'at_50',
        'weight' => 4,
    ];
    $group = [
        'id' => (string) Str::uuid(),
        'name' => 'Zweiergruppe',
        'entry_definition_ids' => [],
        'mode' => 'draft_group',
        'member_ids' => [$source['id'], $target['id']],
        'weight' => 2.5,
    ];
    $area->update(['partial_note_drafts' => [$target, $source, $outside, $group]]);

    $this->actingAs($this->teacher, 'sanctum')
        ->putJson("/api/admin/teaching/entry_areas/{$area->id}/partial-note-drafts", [
            'id' => $source['id'],
            'name' => $source['name'],
            'entry_definition_ids' => $source['entry_definition_ids'],
            'mode' => 'sign_adjust',
            'target_partial_note_id' => $target['id'],
            'adjustment_method' => 'earned_points_percent',
            'adjustment_percent' => 7.5,
        ])
        ->assertOk()
        ->assertJsonCount(3, 'data.partial_note_drafts')
        ->assertJsonPath('data.partial_note_drafts.0.id', $target['id'])
        ->assertJsonPath('data.partial_note_drafts.0.weight', 2.5)
        ->assertJsonPath('data.partial_note_drafts.1.id', $source['id'])
        ->assertJsonPath('data.partial_note_drafts.1.mode', 'sign_adjust')
        ->assertJsonPath('data.partial_note_drafts.1.target_partial_note_id', $target['id'])
        ->assertJsonPath('data.partial_note_drafts.1.adjustment_percent', 7.5)
        ->assertJsonMissingPath('data.partial_note_drafts.1.weight')
        ->assertJsonMissingPath('data.partial_note_drafts.1.thresholds')
        ->assertJsonPath('data.partial_note_drafts.2.id', $outside['id'])
        ->assertJsonPath('data.partial_note_drafts.2.weight', 4);

    $stored = $area->fresh()->partial_note_drafts;
    expect($stored)->toHaveCount(3)
        ->and(array_column($stored, 'id'))->toBe([$target['id'], $source['id'], $outside['id']])
        ->and((float) $stored[0]['weight'])->toBe(2.5)
        ->and($stored[1])->not->toHaveKey('weight')
        ->and($stored[1]['target_partial_note_id'])->toBe($target['id'])
        ->and((float) $stored[1]['adjustment_percent'])->toBe(7.5)
        ->and((float) $stored[2]['weight'])->toBe(4.0);
});

test('partial note switch to adjustment keeps remaining members and weights of a three member group', function () {
    $area = teachingEntryAreaFor($this->teacher, $this->schoolyear, 'Gruppenerhalt');
    $target = [
        'id' => (string) Str::uuid(),
        'name' => 'Ziel in Gruppe',
        'entry_definition_ids' => [partialNotePointsEntryFor($area, null, 20)->id],
        'mode' => 'at_50',
        'weight' => 20,
    ];
    $source = [
        'id' => (string) Str::uuid(),
        'name' => 'Umgestellte Zeichennote',
        'entry_definition_ids' => [partialNoteSignsEntryFor($area)->id],
        'mode' => 'sign_grade',
        'thresholds' => [1 => 4, 2 => 2, 3 => 0, 4 => -2],
        'weight' => 1,
    ];
    $third = [
        'id' => (string) Str::uuid(),
        'name' => 'Weitere Gruppennote',
        'entry_definition_ids' => [partialNotePointsEntryFor($area, null, 25)->id],
        'mode' => 'at_50',
        'weight' => 30,
    ];
    $group = [
        'id' => (string) Str::uuid(),
        'name' => 'Dreiergruppe',
        'entry_definition_ids' => [],
        'mode' => 'draft_group',
        'member_ids' => [$source['id'], $target['id'], $third['id']],
        'weight' => 3.5,
    ];
    $area->update(['partial_note_drafts' => [$target, $source, $third, $group]]);

    $this->actingAs($this->teacher, 'sanctum')
        ->putJson("/api/admin/teaching/entry_areas/{$area->id}/partial-note-drafts", [
            'id' => $source['id'],
            'name' => $source['name'],
            'entry_definition_ids' => $source['entry_definition_ids'],
            'mode' => 'sign_adjust',
            'target_partial_note_id' => $target['id'],
            'adjustment_method' => 'earned_points_percent',
            'adjustment_percent' => 12.5,
        ])
        ->assertOk()
        ->assertJsonCount(4, 'data.partial_note_drafts')
        ->assertJsonPath('data.partial_note_drafts.0.id', $target['id'])
        ->assertJsonPath('data.partial_note_drafts.0.weight', 20)
        ->assertJsonPath('data.partial_note_drafts.1.id', $source['id'])
        ->assertJsonPath('data.partial_note_drafts.1.mode', 'sign_adjust')
        ->assertJsonPath('data.partial_note_drafts.1.target_partial_note_id', $target['id'])
        ->assertJsonPath('data.partial_note_drafts.1.adjustment_percent', 12.5)
        ->assertJsonMissingPath('data.partial_note_drafts.1.weight')
        ->assertJsonMissingPath('data.partial_note_drafts.1.thresholds')
        ->assertJsonPath('data.partial_note_drafts.2.id', $third['id'])
        ->assertJsonPath('data.partial_note_drafts.2.weight', 30)
        ->assertJsonPath('data.partial_note_drafts.3.id', $group['id'])
        ->assertJsonPath('data.partial_note_drafts.3.mode', 'draft_group')
        ->assertJsonPath('data.partial_note_drafts.3.name', $group['name'])
        ->assertJsonPath('data.partial_note_drafts.3.weight', 3.5)
        ->assertJsonPath('data.partial_note_drafts.3.member_ids', [$target['id'], $third['id']]);

    $stored = $area->fresh()->partial_note_drafts;
    expect($stored)->toHaveCount(4)
        ->and($stored[3]['id'])->toBe($group['id'])
        ->and($stored[3]['member_ids'])->toBe([$target['id'], $third['id']])
        ->and((float) $stored[3]['weight'])->toBe(3.5)
        ->and((float) $stored[0]['weight'])->toBe(20.0)
        ->and((float) $stored[2]['weight'])->toBe(30.0)
        ->and($stored[1])->not->toHaveKey('weight')
        ->and($stored[1]['target_partial_note_id'])->toBe($target['id']);
});

test('partial note adjustment rejects invalid targets and preserves stored drafts', function (string $case, string $errorField) {
    $area = teachingEntryAreaFor($this->teacher, $this->schoolyear, 'Zeichenregeln');
    $otherArea = teachingEntryAreaFor($this->teacher, $this->schoolyear, 'Andere Regeln');
    $source = [
        'id' => (string) Str::uuid(),
        'name' => 'Erste Teilnote',
        'entry_definition_ids' => [partialNoteSignsEntryFor($area)->id],
        'mode' => 'sign_grade',
        'thresholds' => [1 => 4, 2 => 2, 3 => 0, 4 => -2],
    ];
    $ownGrade = [
        'id' => (string) Str::uuid(),
        'name' => 'Zweite Teilnote',
        'entry_definition_ids' => [partialNotePointsEntryFor($area, null, 20)->id],
        'mode' => 'at_50',
    ];
    $adjustment = [
        'id' => (string) Str::uuid(),
        'name' => 'Weitere Anpassung',
        'entry_definition_ids' => [partialNoteSignsEntryFor($area)->id],
        'mode' => 'sign_adjust',
        ...($case === 'referenced source' ? ['target_partial_note_id' => $source['id']] : []),
    ];
    $foreignGrade = [
        ...$ownGrade,
        'id' => (string) Str::uuid(),
        'entry_definition_ids' => [partialNotePointsEntryFor($otherArea, null, 20)->id],
    ];
    $signGrade = [
        ...$source,
        'id' => (string) Str::uuid(),
        'entry_definition_ids' => [partialNoteSignsEntryFor($area)->id],
    ];
    $area->update(['partial_note_drafts' => [$source, $ownGrade, $adjustment, $signGrade]]);
    $otherArea->update(['partial_note_drafts' => [$foreignGrade]]);

    $targetId = match ($case) {
        'no target' => null,
        'malformed target' => 'keine-uuid',
        'unknown target' => (string) Str::uuid(),
        'other area' => $foreignGrade['id'],
        'self', 'self on retry without id' => $source['id'],
        'other adjustment' => $adjustment['id'],
        'sign grade target' => $signGrade['id'],
        'referenced source' => $ownGrade['id'],
    };

    $this->actingAs($this->teacher, 'sanctum')
        ->putJson("/api/admin/teaching/entry_areas/{$area->id}/partial-note-drafts", [
            ...($case === 'self on retry without id' ? [] : ['id' => $source['id']]),
            'name' => $source['name'],
            'entry_definition_ids' => $source['entry_definition_ids'],
            'mode' => 'sign_adjust',
            'adjustment_method' => 'earned_points_percent',
            'adjustment_percent' => 5,
            ...($targetId === null ? [] : ['target_partial_note_id' => $targetId]),
        ])
        ->assertUnprocessable()
        ->assertJsonValidationErrors($errorField);

    expect($area->fresh()->partial_note_drafts)->toEqual([$source, $ownGrade, $adjustment, $signGrade])
        ->and($otherArea->fresh()->partial_note_drafts)->toEqual([$foreignGrade]);
})->with([
    'no target' => ['no target', 'target_partial_note_id'],
    'malformed target' => ['malformed target', 'target_partial_note_id'],
    'unknown target' => ['unknown target', 'target_partial_note_id'],
    'other area' => ['other area', 'target_partial_note_id'],
    'self' => ['self', 'target_partial_note_id'],
    'self on retry without id' => ['self on retry without id', 'target_partial_note_id'],
    'other adjustment' => ['other adjustment', 'target_partial_note_id'],
    'sign grade target' => ['sign grade target', 'adjustment_method'],
    'referenced source' => ['referenced source', 'mode'],
]);

test('partial note adjustment requires a supported adjustment and a valid percent without changing legacy drafts', function (array $rule, string $errorField) {
    $area = teachingEntryAreaFor($this->teacher, $this->schoolyear, 'Punkteanpassung');
    $target = [
        'id' => (string) Str::uuid(),
        'name' => 'Zielnote',
        'entry_definition_ids' => [partialNotePointsEntryFor($area, null, 20)->id],
        'mode' => 'at_50',
    ];
    $legacy = [
        'id' => (string) Str::uuid(),
        'name' => 'Bestehende Zuordnung',
        'entry_definition_ids' => [partialNoteSignsEntryFor($area)->id],
        'mode' => 'sign_adjust',
        'target_partial_note_id' => $target['id'],
    ];
    $area->update(['partial_note_drafts' => [$target, $legacy]]);

    $this->actingAs($this->teacher, 'sanctum')
        ->getJson('/api/admin/teaching/entry_areas')
        ->assertOk()
        ->assertJsonPath('data.0.partial_note_drafts.1', $legacy);

    $this->putJson("/api/admin/teaching/entry_areas/{$area->id}/partial-note-drafts", [...$legacy, ...$rule])
        ->assertUnprocessable()
        ->assertJsonValidationErrors($errorField);

    expect($area->fresh()->partial_note_drafts)->toEqual([$target, $legacy]);
})->with([
    'missing method' => [['adjustment_percent' => 5], 'adjustment_method'],
    'unsupported method' => [['adjustment_method' => 'relative_grade', 'adjustment_percent' => 5], 'adjustment_method'],
    'missing percent' => [['adjustment_method' => 'earned_points_percent'], 'adjustment_percent'],
    'zero' => [['adjustment_method' => 'earned_points_percent', 'adjustment_percent' => 0], 'adjustment_percent'],
    'negative' => [['adjustment_method' => 'earned_points_percent', 'adjustment_percent' => -5], 'adjustment_percent'],
    'over 100' => [['adjustment_method' => 'earned_points_percent', 'adjustment_percent' => 100.01], 'adjustment_percent'],
    'excess precision' => [['adjustment_method' => 'earned_points_percent', 'adjustment_percent' => 5.12345], 'adjustment_percent'],
]);

test('partial note sign drafts reject invalid saldo thresholds and keep a legacy draft unchanged', function (?array $thresholds) {
    $area = teachingEntryAreaFor($this->teacher, $this->schoolyear, 'Saldo-Grenzen');
    $sign = partialNoteSignsEntryFor($area);
    $legacy = [
        'id' => (string) Str::uuid(),
        'name' => 'Bestehender Entwurf',
        'entry_definition_ids' => [$sign->id],
        'mode' => 'sign_grade',
    ];
    $area->update(['partial_note_drafts' => [$legacy]]);

    $this->actingAs($this->teacher, 'sanctum')
        ->getJson('/api/admin/teaching/entry_areas')
        ->assertOk()
        ->assertJsonPath('data.0.partial_note_drafts.0', $legacy);

    $this->putJson("/api/admin/teaching/entry_areas/{$area->id}/partial-note-drafts", [
        ...$legacy,
        ...($thresholds === null ? [] : ['thresholds' => $thresholds]),
    ])->assertUnprocessable()->assertJsonValidationErrors('thresholds');

    expect($area->fresh()->partial_note_drafts)->toEqual([$legacy]);
})->with([
    'missing' => [null],
    'missing grade' => [[1 => 4, 2 => 2, 4 => -2]],
    'duplicate' => [[1 => 4, 2 => 2, 3 => 2, 4 => -2]],
    'wrong order' => [[1 => 4, 2 => 2, 3 => -3, 4 => -2]],
    'fractional number' => [[1 => 4, 2 => 2, 3 => 0, 4 => -2.5]],
    'boolean' => [[1 => 4, 2 => 2, 3 => true, 4 => -2]],
    'unsafe integer' => [[1 => 4, 2 => 2, 3 => 0, 4 => -9007199254740992]],
]);

test('partial note sign drafts enforce scope and duplicate rules', function (string $case) {
    $area = teachingEntryAreaFor($this->teacher, $this->schoolyear, 'Zeichenauswahl');
    $otherArea = teachingEntryAreaFor($this->teacher, $this->schoolyear, 'Anderer Bereich');
    $foreignArea = teachingEntryAreaFor($this->otherTeacher, $this->schoolyear, 'Fremder Bereich');
    $part = TeachingEntryGradingPart::factory()->create([
        'school_id' => $this->school->id,
        'schoolyear_id' => $this->schoolyear->id,
        'user_id' => $this->teacher->id,
        'teaching_entry_area_id' => $area->id,
    ]);
    $ownSign = partialNoteSignsEntryFor($area);
    $secondSign = partialNoteSignsEntryFor($area, null, 'plus', ['+']);
    $assignedSign = partialNoteSignsEntryFor($area, $part->id);
    $otherAreaSign = partialNoteSignsEntryFor($otherArea);
    $foreignUserSign = partialNoteSignsEntryFor($foreignArea);
    $nonBenotungSign = partialNoteSignsEntryFor($area, null, 'plus_minus', ['+', '-'], ['category' => 'Verhalten']);

    $url = "/api/admin/teaching/entry_areas/{$area->id}/partial-note-drafts";
    $this->actingAs($this->teacher, 'sanctum');

    $firstDraftId = $this->putJson($url, [
        'name' => 'Erster Zeichentwurf',
        'entry_definition_ids' => [$ownSign->id],
        'mode' => 'sign_grade',
        'thresholds' => [1 => 4, 2 => 2, 3 => 0, 4 => -2],
    ])->assertOk()->json('data.partial_note_drafts.0.id');

    $pointTarget = $this->putJson($url, [
        'name' => 'Punkteziel',
        'entry_definition_ids' => [partialNotePointsEntryFor($area, null, 20)->id],
        'mode' => 'at_50',
    ])->assertOk()->json('data.partial_note_drafts.1.id');

    $this->putJson($url, [
        'name' => 'Zweiter Zeichentwurf',
        'entry_definition_ids' => [$secondSign->id],
        'mode' => 'sign_adjust',
        'target_partial_note_id' => $pointTarget,
        'adjustment_method' => 'earned_points_percent',
        'adjustment_percent' => 5,
    ])->assertOk()->assertJsonCount(3, 'data.partial_note_drafts');

    $payload = match ($case) {
        'new draft overlapping other draft' => ['entry_definition_ids' => [$ownSign->id, $secondSign->id], 'mode' => 'sign_grade'],
        'other area sign' => ['entry_definition_ids' => [$otherAreaSign->id], 'mode' => 'sign_adjust'],
        'foreign owner sign' => ['entry_definition_ids' => [$foreignUserSign->id], 'mode' => 'sign_grade'],
        'non Benotung sign' => ['entry_definition_ids' => [$nonBenotungSign->id], 'mode' => 'sign_adjust'],
    };

    $before = $area->fresh()->partial_note_drafts;
    $otherAreaBefore = $otherArea->fresh()->partial_note_drafts;
    $entriesBefore = TeachingEntryDefinition::query()->where('teaching_entry_area_id', $area->id)->orderBy('id')->get()
        ->map(fn (TeachingEntryDefinition $entry): array => $entry->getRawOriginal())->all();

    $this->putJson($url, [
        'name' => 'Ungültiger Zeichenentwurf',
        ...$payload,
        ...($payload['mode'] === 'sign_grade' ? ['thresholds' => [1 => 4, 2 => 2, 3 => 0, 4 => -2]] : []),
        ...($payload['mode'] === 'sign_adjust' ? [
            'target_partial_note_id' => $pointTarget,
            'adjustment_method' => 'earned_points_percent',
            'adjustment_percent' => 5,
        ] : []),
    ])->assertUnprocessable()->assertJsonValidationErrors('entry_definition_ids');

    expect($area->fresh()->partial_note_drafts)->toEqual($before)
        ->and($otherArea->fresh()->partial_note_drafts)->toEqual($otherAreaBefore)
        ->and(TeachingEntryDefinition::query()->where('teaching_entry_area_id', $area->id)->orderBy('id')->get()
            ->map(fn (TeachingEntryDefinition $entry): array => $entry->getRawOriginal())->all())->toBe($entriesBefore)
        ->and($assignedSign->fresh()->teaching_entry_grading_part_id)->toBe($part->id);
})->with([
    'new draft overlapping other draft',
    'other area sign',
    'foreign owner sign',
    'non Benotung sign',
]);

test('partial note sign draft edit allows unchanged sign types after grading part assignment', function () {
    $area = teachingEntryAreaFor($this->teacher, $this->schoolyear, 'Nachträgliche Zeichenzuordnung');
    $part = TeachingEntryGradingPart::factory()->create([
        'school_id' => $this->school->id,
        'schoolyear_id' => $this->schoolyear->id,
        'user_id' => $this->teacher->id,
        'teaching_entry_area_id' => $area->id,
        'points_assessment_mode' => 'sign_grade',
    ]);
    $a = partialNoteSignsEntryFor($area);
    $b = partialNoteSignsEntryFor($area, null, 'fixed', ['+', '-', '0', '~']);
    $url = "/api/admin/teaching/entry_areas/{$area->id}/partial-note-drafts";

    $draftId = $this->actingAs($this->teacher, 'sanctum')->putJson($url, [
        'name' => 'Gemeinsame Zeichen',
        'entry_definition_ids' => [$a->id, $b->id],
        'mode' => 'sign_grade',
        'thresholds' => [1 => 4, 2 => 2, 3 => 0, 4 => -2],
    ])->assertOk()->json('data.partial_note_drafts.0.id');

    $b->update(['teaching_entry_grading_part_id' => $part->id]);
    $targetId = $this->putJson($url, [
        'name' => 'Zielnote',
        'entry_definition_ids' => [partialNotePointsEntryFor($area, null, 20)->id],
        'mode' => 'at_50',
    ])->assertOk()->json('data.partial_note_drafts.1.id');

    $this->putJson($url, [
        'id' => $draftId,
        'name' => 'Gemeinsame Zeichen angepasst',
        'entry_definition_ids' => [$b->id, $a->id],
        'mode' => 'sign_adjust',
        'target_partial_note_id' => $targetId,
        'adjustment_method' => 'earned_points_percent',
        'adjustment_percent' => 5,
        'sign_adjustment' => ['improvement_factor' => 1],
    ])->assertOk()
        ->assertJsonPath('data.partial_note_drafts.0.id', $draftId)
        ->assertJsonPath('data.partial_note_drafts.0.mode', 'sign_adjust')
        ->assertJsonPath('data.partial_note_drafts.0.entry_definition_ids', [$a->id, $b->id])
        ->assertJsonMissingPath('data.partial_note_drafts.0.thresholds');

    expect($b->fresh()->teaching_entry_grading_part_id)->toBe($part->id)
        ->and($a->fresh()->teaching_entry_grading_part_id)->toBeNull()
        ->and($part->fresh()->sign_adjustment)->toBeNull()
        ->and($area->fresh()->partial_note_drafts[0])->not->toHaveKey('thresholds');
});

test('partial note drafts reject mismatched modes mixed entry types and non sign fixed properties with 422', function (string $mode, string $selection, string $errorField) {
    $area = teachingEntryAreaFor($this->teacher, $this->schoolyear, 'Typprüfung');
    $points = partialNotePointsEntryFor($area, null, 20);
    $sign = partialNoteSignsEntryFor($area, null, 'plus_minus', ['+', '-']);
    $legacySign = partialNoteSignsEntryFor($area, null, 'fixed', ['+', '-', '0', '~', '−']);
    $normGrade = partialNoteSignsEntryFor($area, null, 'fixed', ['1', '2', '3', '4', '5']);
    $mixedFixed = partialNoteSignsEntryFor($area, null, 'fixed', ['+', '-', '1']);

    $ids = match ($selection) {
        'points' => [$points->id],
        'sign' => [$sign->id],
        'legacy sign' => [$legacySign->id],
        'norm grade' => [$normGrade->id],
        'mixed fixed non sign' => [$mixedFixed->id],
        'points and sign' => [$points->id, $sign->id],
        'two signs' => [$sign->id, $legacySign->id],
        'sign and norm grade' => [$sign->id, $normGrade->id],
    };

    $entriesBefore = TeachingEntryDefinition::query()->where('teaching_entry_area_id', $area->id)->orderBy('id')->get()
        ->map(fn (TeachingEntryDefinition $entry): array => $entry->getRawOriginal())->all();

    $this->actingAs($this->teacher, 'sanctum')
        ->putJson("/api/admin/teaching/entry_areas/{$area->id}/partial-note-drafts", [
            'name' => 'Manipulierter Entwurf',
            'entry_definition_ids' => $ids,
            'mode' => $mode,
            ...((str_starts_with($mode, 'custom_') || $mode === 'sign_grade') ? ['thresholds' => [1 => 10, 2 => 8, 3 => 6, 4 => 4]] : []),
            ...($mode === 'sign_adjust' ? [
                'target_partial_note_id' => (string) Str::uuid(),
                'adjustment_method' => 'earned_points_percent',
                'adjustment_percent' => 5,
            ] : []),
        ])
        ->assertUnprocessable()
        ->assertJsonValidationErrors($errorField);

    expect($area->fresh()->partial_note_drafts)->toBeNull()
        ->and(TeachingEntryDefinition::query()->where('teaching_entry_area_id', $area->id)->orderBy('id')->get()
            ->map(fn (TeachingEntryDefinition $entry): array => $entry->getRawOriginal())->all())->toBe($entriesBefore);
})->with([
    'points preset on modern sign' => ['at_50', 'sign', 'entry_definition_ids'],
    'points preset on legacy sign values' => ['over_50', 'legacy sign', 'entry_definition_ids'],
    'custom percent on sign' => ['custom_percent', 'sign', 'entry_definition_ids'],
    'custom points on sign' => ['custom_points', 'sign', 'entry_definition_ids'],
    'two signs with points mode' => ['at_50', 'two signs', 'entry_definition_ids'],
    'sign_grade on points' => ['sign_grade', 'points', 'entry_definition_ids'],
    'sign_adjust on points' => ['sign_adjust', 'points', 'entry_definition_ids'],
    'sign_grade on norm grades' => ['sign_grade', 'norm grade', 'entry_definition_ids'],
    'sign_adjust on norm grades' => ['sign_adjust', 'norm grade', 'entry_definition_ids'],
    'sign_grade on mixed fixed properties that are not pure signs' => ['sign_grade', 'mixed fixed non sign', 'entry_definition_ids'],
    'mixed points and sign with points mode' => ['at_50', 'points and sign', 'entry_definition_ids'],
    'mixed points and sign with sign mode' => ['sign_adjust', 'points and sign', 'entry_definition_ids'],
    'mixed sign and norm grade with sign mode' => ['sign_grade', 'sign and norm grade', 'entry_definition_ids'],
    'sign_points is not a partial note mode' => ['sign_points', 'sign', 'mode'],
    'sign_balance is not a partial note mode' => ['plus_minus', 'sign', 'mode'],
]);

test('partial note drafts keep the original lf type of an existing draft while allowing mode switches within that type', function () {
    $area = teachingEntryAreaFor($this->teacher, $this->schoolyear, 'Typbindung');
    $p1 = partialNotePointsEntryFor($area, null, 20);
    $p2 = partialNotePointsEntryFor($area, null, 30);
    $s1 = partialNoteSignsEntryFor($area, null, 'plus_minus', ['+', '-']);
    $s2 = partialNoteSignsEntryFor($area, null, 'fixed', ['+', '-', '0']);
    $url = "/api/admin/teaching/entry_areas/{$area->id}/partial-note-drafts";
    $this->actingAs($this->teacher, 'sanctum');

    $pointsDraftId = $this->putJson($url, [
        'name' => 'Punktentwurf',
        'entry_definition_ids' => [$p1->id, $p2->id],
        'mode' => 'at_50',
    ])->assertOk()->json('data.partial_note_drafts.0.id');

    $signDraftId = $this->putJson($url, [
        'name' => 'Zeichenentwurf',
        'entry_definition_ids' => [$s1->id],
        'mode' => 'sign_grade',
        'thresholds' => [1 => 4, 2 => 2, 3 => 0, 4 => -2],
    ])->assertOk()->json('data.partial_note_drafts.1.id');

    $draftsBefore = $area->fresh()->partial_note_drafts;

    $this->putJson($url, [
        'id' => $pointsDraftId,
        'name' => 'Punktentwurf auf neue Zeichen umwidmen',
        'entry_definition_ids' => [$s2->id],
        'mode' => 'sign_grade',
        'thresholds' => [1 => 4, 2 => 2, 3 => 0, 4 => -2],
    ])->assertUnprocessable()->assertJsonValidationErrors('entry_definition_ids');

    $this->putJson($url, [
        'id' => $pointsDraftId,
        'name' => 'Punktentwurf mit Zeichenmodus',
        'entry_definition_ids' => [$p1->id, $p2->id],
        'mode' => 'sign_adjust',
        'target_partial_note_id' => $signDraftId,
        'adjustment_method' => 'earned_points_percent',
        'adjustment_percent' => 5,
    ])->assertUnprocessable()->assertJsonValidationErrors('entry_definition_ids');

    $this->putJson($url, [
        'id' => $signDraftId,
        'name' => 'Zeichenentwurf mit Punktemodus',
        'entry_definition_ids' => [$s1->id],
        'mode' => 'over_50',
    ])->assertUnprocessable()->assertJsonValidationErrors('entry_definition_ids');

    $this->putJson($url, [
        'id' => $signDraftId,
        'name' => 'Zeichenentwurf mit eigenen Punkten',
        'entry_definition_ids' => [$s1->id],
        'mode' => 'custom_points',
        'thresholds' => ['1' => 10, '2' => 8, '3' => 6, '4' => 4],
    ])->assertUnprocessable()->assertJsonValidationErrors('entry_definition_ids');

    $this->putJson($url, [
        'id' => $signDraftId,
        'name' => 'Zeichenentwurf mit Punkteinträgen',
        'entry_definition_ids' => [$p1->id, $p2->id],
        'mode' => 'at_50',
    ])->assertUnprocessable()->assertJsonValidationErrors('entry_definition_ids');

    expect($area->fresh()->partial_note_drafts)->toEqual($draftsBefore);

    $this->putJson($url, [
        'id' => $pointsDraftId,
        'name' => 'Punktmodus innerhalb Punkte erlaubt',
        'entry_definition_ids' => [$p2->id, $p1->id],
        'mode' => 'custom_percent',
        'thresholds' => ['1' => 85, '2' => 70, '3' => 55, '4' => 40],
    ])->assertOk()
        ->assertJsonPath('data.partial_note_drafts.0.mode', 'custom_percent')
        ->assertJsonPath('data.partial_note_drafts.0.thresholds.1', 85);

    $this->putJson($url, [
        'id' => $signDraftId,
        'name' => 'Zeichenmodus innerhalb Zeichen erlaubt',
        'entry_definition_ids' => [$s2->id, $s1->id],
        'mode' => 'sign_adjust',
        'target_partial_note_id' => $pointsDraftId,
        'adjustment_method' => 'earned_points_percent',
        'adjustment_percent' => 5,
    ])->assertOk()
        ->assertJsonCount(2, 'data.partial_note_drafts')
        ->assertJsonPath('data.partial_note_drafts.1.id', $signDraftId)
        ->assertJsonPath('data.partial_note_drafts.1.mode', 'sign_adjust')
        ->assertJsonPath('data.partial_note_drafts.1.entry_definition_ids', [$s1->id, $s2->id])
        ->assertJsonMissingPath('data.partial_note_drafts.1.thresholds');

    $storedDrafts = $area->fresh()->partial_note_drafts;
    expect($storedDrafts)->toHaveCount(2)
        ->and($storedDrafts[0]['id'])->toBe($pointsDraftId)
        ->and($storedDrafts[0]['entry_definition_ids'])->toBe([$p1->id, $p2->id])
        ->and($storedDrafts[1]['id'])->toBe($signDraftId)
        ->and($storedDrafts[1])->not->toHaveKey('thresholds')
        ->and($p1->fresh()->teaching_entry_grading_part_id)->toBeNull()
        ->and($p2->fresh()->teaching_entry_grading_part_id)->toBeNull()
        ->and($s1->fresh()->teaching_entry_grading_part_id)->toBeNull()
        ->and($s2->fresh()->teaching_entry_grading_part_id)->toBeNull();
});
