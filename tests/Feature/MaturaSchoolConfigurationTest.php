<?php

use App\Models\MaturaRoomPreset;
use App\Models\School;
use App\Models\SchoolTool;
use App\Models\Schoolyear;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Spatie\Permission\Models\Role;

uses(RefreshDatabase::class);

function maturaConfigurationUser(string $role = 'teaching_admin', ?int $schoolId = null): User
{
    if ($schoolId === null) {
        $schoolId = School::factory()->create()->id;
        SchoolTool::factory()->create(['school_id' => $schoolId, 'version_four_visible' => true]);
    }
    $year = Schoolyear::factory()->create(['school_id' => $schoolId]);
    $user = User::factory()->create(['school_id' => $schoolId, 'schoolyear_id' => $year->id, 'is_active' => true]);
    $user->assignRole(Role::findOrCreate($role, 'web'));

    return $user;
}

function maturaConfigurationRoom(int $schoolId, string $name): MaturaRoomPreset
{
    return MaturaRoomPreset::query()->create(['school_id' => $schoolId, 'name' => $name, 'name_key' => MaturaRoomPreset::nameKey($name)]);
}

test('persists exclusive rooms and reusable toilets within the school area catalog', function (): void {
    $manager = maturaConfigurationUser();
    $outside = maturaConfigurationUser();
    $teacher = maturaConfigurationUser('teacher', $manager->school_id);
    $east = maturaConfigurationRoom($manager->school_id, 'Ost');
    $west = maturaConfigurationRoom($manager->school_id, 'West');
    $foreign = maturaConfigurationRoom($outside->school_id, 'Fremder Raum');
    $list = route('admin.matura.areas.index');
    $create = route('admin.matura.areas.store');

    $first = $this->actingAs($manager)->postJson($create, [
        'name' => 'Bereich A', 'room_ids' => [$east->id], 'toilets' => [['name' => 'WC gemeinsam'], ['name' => 'WC zweites']],
    ])->assertCreated()->assertJsonPath('areas.0.room_ids', [$east->id]);
    $areaA = $first->json('areas.0.id');
    [$shared, $second] = $first->json('areas.0.toilet_ids');
    $this->postJson($create, ['name' => 'Bereich B', 'room_ids' => [$east->id], 'toilets' => [['id' => $shared]]])
        ->assertUnprocessable()->assertJsonValidationErrors('room_ids');
    $this->postJson($create, ['name' => 'Bereich B', 'room_ids' => [$foreign->id], 'toilets' => []])
        ->assertUnprocessable()->assertJsonValidationErrors('room_ids');
    $areaB = $this->postJson($create, ['name' => 'Bereich B', 'room_ids' => [$west->id], 'toilets' => [['id' => $shared]]])
        ->assertCreated()->assertJsonPath('areas.1.toilet_ids', [$shared])->json('areas.1.id');

    $update = route('admin.matura.areas.update', $areaA);
    $this->patchJson($update, ['name' => 'Bereich A', 'room_ids' => [$west->id], 'toilets' => [['id' => $second]]])
        ->assertUnprocessable()->assertJsonValidationErrors('room_ids');
    $this->patchJson($update, ['name' => 'Bereich A', 'room_ids' => [$east->id], 'toilets' => [['id' => $shared, 'name' => 'WC zentral']]])
        ->assertOk()->assertJsonPath('areas.0.toilet_ids', [$shared]);
    $this->getJson($list)->assertOk()->assertJsonPath('areas.1.toilet_ids', [$shared])
        ->assertJsonFragment(['id' => $shared, 'name' => 'WC zentral'])->assertJsonCount(2, 'toilets');
    $this->patchJson($update, ['name' => 'Bereich A', 'room_ids' => [], 'toilets' => []])->assertOk()
        ->assertJsonPath('areas.1.toilet_ids', [$shared])->assertJsonPath('areas.0.room_ids', []);
    $this->patchJson(route('admin.matura.areas.update', $areaB), ['name' => 'Bereich B', 'room_ids' => [$east->id], 'toilets' => [['id' => $shared]]])
        ->assertOk()->assertJsonPath('areas.1.room_ids', [$east->id]);

    $this->actingAs($outside)->getJson($list)->assertOk()->assertJsonCount(0, 'areas')->assertJsonCount(0, 'toilets');
    $this->patchJson($update, ['name' => 'Fremd', 'room_ids' => [], 'toilets' => []])->assertNotFound();
    $this->postJson($create, ['name' => 'Fremd', 'room_ids' => [], 'toilets' => [['id' => $shared]]])
        ->assertUnprocessable()->assertJsonValidationErrors('toilets');
    $this->getJson($list)->assertOk()->assertJsonCount(0, 'areas');
    $this->actingAs($teacher)->getJson($list)->assertOk()->assertJsonPath('can_manage', false);
    $this->patchJson($update, ['name' => 'Bereich A', 'room_ids' => [], 'toilets' => []])->assertForbidden();
});

test('stores school lesson times with independently editable start and end times in numeric order', function (): void {
    $manager = maturaConfigurationUser();
    $outside = maturaConfigurationUser();
    $teacher = maturaConfigurationUser('teacher', $manager->school_id);
    $list = route('admin.matura.lesson_times.index');
    $create = route('admin.matura.lesson_times.store');

    $this->actingAs($manager)->postJson($create, ['number' => 3, 'starts_at' => '10:10', 'ends_at' => '11:23'])->assertCreated();
    $first = $this->postJson($create, ['number' => 1, 'starts_at' => '08:05', 'ends_at' => '08:42'])->assertCreated()
        ->assertJsonPath('times.0.starts_at', '08:05')->assertJsonPath('times.0.ends_at', '08:42')->json('times.0.id');
    $update = route('admin.matura.lesson_times.update', $first);
    $this->postJson($create, ['number' => 1, 'starts_at' => '08:05', 'ends_at' => '08:42'])->assertUnprocessable()->assertJsonValidationErrors('number');
    $this->patchJson($update, ['number' => 1, 'starts_at' => '25:01', 'ends_at' => '08:42'])->assertUnprocessable()->assertJsonValidationErrors('starts_at');
    foreach (['08:05', '07:59'] as $end) {
        $this->patchJson($update, ['number' => 1, 'starts_at' => '08:05', 'ends_at' => $end])->assertUnprocessable()->assertJsonValidationErrors('ends_at');
    }
    $this->patchJson($update, ['number' => 2, 'starts_at' => '08:25', 'ends_at' => '09:18'])->assertOk();
    $this->getJson($list)->assertOk()->assertJsonPath('times.0', ['id' => $first, 'number' => 2, 'starts_at' => '08:25', 'ends_at' => '09:18'])
        ->assertJsonPath('times.1.number', 3)->assertJsonPath('times.1.ends_at', '11:23');
    $this->actingAs($outside)->getJson($list)->assertOk()->assertJsonCount(0, 'times');
    $this->patchJson($update, ['number' => 2, 'starts_at' => '08:25', 'ends_at' => '09:18'])->assertNotFound();
    $this->actingAs($teacher)->getJson($list)->assertOk()->assertJsonPath('can_manage', false);
    $this->postJson($create, ['number' => 4, 'starts_at' => '08:25', 'ends_at' => '09:18'])->assertForbidden();
});

test('saves lesson time edits as an atomic batch without deleting omitted hours', function (): void {
    $manager = maturaConfigurationUser();
    $teacher = maturaConfigurationUser('teacher', $manager->school_id);
    $list = route('admin.matura.lesson_times.index');
    $batch = route('admin.matura.lesson_times.batch');
    $first = ['number' => 1, 'starts_at' => '08:00', 'ends_at' => '08:50'];
    $higher = ['number' => 21, 'starts_at' => '17:00', 'ends_at' => '17:41'];
    $this->actingAs($manager)->postJson($batch, ['times' => [$first, $higher]])->assertOk();

    $updatedFirst = ['number' => 1, 'starts_at' => '08:00', 'ends_at' => '08:45'];
    $second = ['number' => 2, 'starts_at' => '08:50', 'ends_at' => '09:23'];
    $third = ['number' => 3, 'starts_at' => '09:30', 'ends_at' => '10:34'];
    $invalid = ['number' => 3, 'starts_at' => '09:30', 'ends_at' => '09:29'];
    $this->postJson($batch, ['times' => [$updatedFirst, $second, $invalid]])
        ->assertUnprocessable()->assertJsonValidationErrors('times.2.ends_at');
    $this->postJson($batch, ['times' => [$updatedFirst, ['number' => 2, 'starts_at' => '08:50']]])
        ->assertUnprocessable()->assertJsonValidationErrors('times.1.ends_at');
    $this->postJson($batch, ['times' => [$updatedFirst, $first]])
        ->assertUnprocessable()->assertJsonValidationErrors('times.0.number');
    $this->getJson($list)->assertOk()->assertJsonCount(2, 'times')->assertJsonPath('times.0.ends_at', '08:50');

    $updates = ['times' => [$third, $updatedFirst, $second]];
    $this->postJson($batch, $updates)->assertOk()->assertJsonCount(4, 'times');
    $this->postJson($batch, $updates)->assertOk()->assertJsonCount(4, 'times');
    $loaded = $this->getJson($list)->assertOk()->json('times');
    expect(array_column($loaded, 'number'))->toBe([1, 2, 3, 21])
        ->and(array_column($loaded, 'ends_at'))->toBe(['08:45', '09:23', '10:34', '17:41']);
    $this->actingAs($teacher)->postJson($batch, $updates)->assertForbidden();
});
