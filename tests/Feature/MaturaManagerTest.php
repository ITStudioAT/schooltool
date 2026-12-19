<?php

use App\Models\Import116;
use App\Models\MaturaAdditionalClass;
use App\Models\MaturaRoomPreset;
use App\Models\MaturaSession;
use App\Models\MaturaVisit;
use App\Models\School;
use App\Models\SchoolTool;
use App\Models\Schoolyear;
use App\Models\TeachingCourse;
use App\Models\User;
use App\Services\Matura\MaturaDeskLayout;
use App\Services\Matura\MaturaReportService;
use App\Services\Matura\MaturaSetupService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Spatie\Permission\Models\Role;

uses(RefreshDatabase::class);

function maturaFixture(int $places = 1, bool $active = true, string $role = 'teaching_admin'): array
{
    $school = School::factory()->create();
    SchoolTool::factory()->create(['school_id' => $school->id, 'version_four_visible' => true]);
    $year = Schoolyear::factory()->create(['school_id' => $school->id]);
    $user = User::factory()->create(['school_id' => $school->id, 'schoolyear_id' => $year->id, 'is_active' => true]);
    Role::findOrCreate('teacher', 'web');
    $user->assignRole(Role::findOrCreate($role, 'web'));
    $session = app(MaturaSetupService::class)->save($user, [
        'name' => 'Deutsch · Haupttermin', 'exam_date' => '2026-10-04', 'schoolyear_id' => $year->id, 'waiting_places' => $places,
        'rooms' => [
            ['name' => 'Raum A', 'student_ids' => [], 'manual_students' => [['name' => 'Müller Änne', 'class_name' => '8A'], ['name' => 'Öztürk Emil', 'class_name' => '8A']]],
            ['name' => 'Raum B', 'student_ids' => [], 'manual_students' => [['name' => 'Groß Zoë', 'class_name' => '8B']]],
        ],
    ]);
    if ($active) {
        $session->update(['status' => 'active']);
    }

    return [$user, $session->fresh(), $year];
}

function maturaAction(object $test, MaturaSession $session, string $action, ?MaturaVisit $visit = null, array $data = []): TestResponse
{
    return $test->postJson(route('admin.matura.action', $session), $data + [
        'action' => $action, 'operation_key' => (string) Str::uuid(),
        'visit_id' => $visit?->id, 'expected_status' => $visit?->fresh()->status,
    ]);
}

function maturaRequest(object $test, MaturaSession $session, int $studentIndex = 0): MaturaVisit
{
    maturaAction($test, $session, 'request', data: ['student_id' => $session->students()->orderBy('id')->get()[$studentIndex]->id])->assertOk();

    return $session->visits()->latest('id')->first();
}

test('prunes old closed visit history and its events while preserving the Matura setup and current visits', function () {
    $this->travelTo(Carbon::parse('2027-01-15 12:00:00'));
    config(['schooltool.matura_visit_history_retention_days' => 90]);

    $visits = [];
    $sessions = [];
    foreach ([
        ['closed', now()->subDays(91), 'completed'],
        ['closed', now()->subDays(89), 'completed'],
        ['active', now()->subDays(91), 'completed'],
        ['closed', now()->subDays(91), 'requested'],
    ] as [$status, $closedAt, $visitStatus]) {
        [$manager, $session] = maturaFixture();
        $this->actingAs($manager);
        $visit = maturaRequest($this, $session);
        $visit->update(['status' => $visitStatus]);
        $session->forceFill(['status' => $status, 'updated_at' => $closedAt])->save();
        $visits[] = $visit;
        $sessions[] = $session;
    }

    $this->artisan('matura:prune-visit-history')->expectsOutput('Eligible Matura sessions: 1')->assertSuccessful();
    expect($visits[0]->fresh())->not->toBeNull();

    $this->artisan('matura:prune-visit-history --apply')->expectsOutput('Removed Matura visit records: 1')->assertSuccessful();
    expect($visits[0]->fresh())->toBeNull()
        ->and($sessions[0]->events()->whereNotNull('matura_visit_id')->exists())->toBeFalse()
        ->and($sessions[0]->latestSetupConfiguration()->exists())->toBeTrue()
        ->and($sessions[0]->assignedStudents()->count())->toBe(3)
        ->and($visits[1]->fresh())->not->toBeNull()
        ->and($visits[2]->fresh())->not->toBeNull()
        ->and($visits[3]->fresh())->not->toBeNull();

    $this->artisan('matura:prune-visit-history --apply')->expectsOutput('Removed Matura visit records: 0')->assertSuccessful();
});

test('accounts outside the exam planning roles cannot retrieve the roster or create a term', function () {
    [$planner, $session, $year] = maturaFixture(active: false);
    $staff = User::factory()->create(['school_id' => $planner->school_id, 'schoolyear_id' => $year->id, 'is_active' => true]);
    $staff->assignRole(Role::findOrCreate('materials_moderator', 'web'));
    $query = ['schoolyear_id' => $year->id];

    $this->actingAs($staff)->getJson(route('admin.matura.index', $query))->assertOk()->assertJsonPath('can_plan', false);
    $this->getJson(route('admin.matura.roster', $query))->assertForbidden();
    $this->getJson(route('admin.matura.room_catalog'))->assertForbidden();
    $this->postJson(route('admin.matura.store'), $query + ['name' => 'Synthetic', 'exam_date' => '2026-10-04'])->assertForbidden();
    $this->actingAs($planner)->getJson(route('admin.matura.roster', $query))->assertOk();
});

test('stores additional classes for the session schoolyear and selects them separately', function () {
    [$owner, $session, $year] = maturaFixture(active: false);
    $priorYear = Schoolyear::factory()->create(['school_id' => $owner->school_id]);
    $otherTerm = app(MaturaSetupService::class)->save($owner, ['name' => 'Zweiter Termin', 'exam_date' => '2027-09-10', 'schoolyear_id' => $year->id]);
    $oldTerm = app(MaturaSetupService::class)->save($owner, ['name' => 'Anderes Schuljahr', 'exam_date' => '2026-10-04', 'schoolyear_id' => $priorYear->id]);
    [$outside, $foreignTerm] = maturaFixture(active: false);
    Import116::factory()->forSchool(School::findOrFail($owner->school_id))->importedBy($owner)
        ->create(['schoolyear_id' => $year->id, 'class' => '8A']);
    $create = route('admin.matura.add_additional_class', $session);
    $this->postJson($create, ['name' => '8Z'])->assertUnauthorized();
    $this->actingAs($outside)->postJson($create, ['name' => '8Z'])->assertNotFound();
    $this->actingAs($owner)->postJson($create, ['name' => '  '])->assertUnprocessable()->assertJsonValidationErrors('name');
    $this->postJson($create, ['name' => '8a'])->assertUnprocessable()->assertJsonValidationErrors('name');

    $this->postJson($create, ['name' => ' 8Z '])->assertCreated()->assertJsonPath('classes', ['8A', '8Z'])
        ->assertJsonPath('selected_classes', []);
    $this->postJson(route('admin.matura.add_additional_class', $otherTerm), ['name' => '8z'])->assertUnprocessable();
    $this->getJson(route('admin.matura.classes', $otherTerm))->assertOk()->assertJsonPath('classes', ['8A', '8Z']);
    $this->getJson(route('admin.matura.classes', $oldTerm))->assertOk()->assertJsonPath('classes', []);
    $this->patchJson(route('admin.matura.update_classes', $oldTerm), ['added_classes' => ['8Z'], 'removed_classes' => []])->assertUnprocessable();
    $this->patchJson(route('admin.matura.update_classes', $session), ['added_classes' => ['8Z'], 'removed_classes' => []])->assertOk();
    $this->getJson(route('admin.matura.classes', $session))->assertJsonPath('selected_classes', ['8Z']);
    $this->getJson(route('admin.matura.students', $session))->assertJsonPath('groups.0.class_name', '8Z')->assertJsonPath('groups.0.students', []);
    $this->getJson(route('admin.matura.classes', $otherTerm))->assertJsonPath('selected_classes', []);
    $this->actingAs($outside)->getJson(route('admin.matura.classes', $foreignTerm))->assertOk()->assertJsonPath('classes', []);
});

test('manages additional roster members and selects them separately without changing imported pupils', function () {
    [$owner, $session, $year] = maturaFixture(active: false);
    $school = School::findOrFail($owner->school_id);
    $other = app(MaturaSetupService::class)->save($owner, ['name' => 'Zweiter Termin', 'exam_date' => '2027-05-04', 'schoolyear_id' => $year->id]);
    $otherYear = Schoolyear::factory()->create(['school_id' => $school->id]);
    $old = app(MaturaSetupService::class)->save($owner, ['name' => 'Anderes Schuljahr', 'exam_date' => '2026-10-04', 'schoolyear_id' => $otherYear->id]);
    [$outsider, $foreign] = maturaFixture(active: false);
    $source = Import116::factory()->forSchool($school)->importedBy($owner)
        ->create(['schoolyear_id' => $year->id, 'first_name' => 'Testperson', 'last_name' => 'Import', 'class' => '8A', 'sex' => 'd']);
    $oldSource = Import116::factory()->forSchool($school)->importedBy($owner)
        ->create(['schoolyear_id' => $otherYear->id, 'first_name' => 'Testperson', 'last_name' => 'Alt']);
    $this->actingAs($owner);
    foreach (['8Y', '8Z'] as $name) {
        $this->postJson(route('admin.matura.add_additional_class', $session), ['name' => $name])->assertCreated();
    }
    foreach ([$session, $other] as $term) {
        $this->patchJson(route('admin.matura.update_classes', $term), ['added_classes' => ['8Y', '8Z'], 'removed_classes' => []])->assertOk();
    }
    $classes = MaturaAdditionalClass::query()->pluck('id', 'name');
    $add = route('admin.matura.store_additional_student', $session);
    $this->postJson($add, ['class_id' => $classes['8Y'], 'first_name' => '', 'last_name' => 'Probe'])->assertUnprocessable();
    $this->postJson($add, ['class_id' => $classes['8Y'], 'import116_id' => $oldSource->id])->assertNotFound();
    $this->postJson(route('admin.matura.store_additional_student', $old), [
        'class_id' => $classes['8Y'], 'first_name' => 'Ada', 'last_name' => 'Probe',
    ])->assertNotFound();
    $this->postJson($add, ['class_id' => $classes['8Y'], 'first_name' => 'Ada', 'last_name' => 'Probe', 'sex' => 'x'])
        ->assertUnprocessable()->assertJsonValidationErrors('sex');
    $manual = $this->postJson($add, ['class_id' => $classes['8Y'], 'first_name' => ' Ada ', 'last_name' => ' Probe ', 'sex' => 'w'])
        ->assertCreated()->assertJsonPath('groups.0.students.0.first_name', 'Ada')->assertJsonPath('groups.0.students.0.sex', 'w')
        ->assertJsonPath('selected_manual_student_ids', [])->json('groups.0.students.0.id');
    $this->getJson(route('admin.matura.additional_student_options', ['matura' => $session, 'query' => 'Testperson']))
        ->assertOk()->assertJsonCount(1)->assertJsonPath('0.id', $source->id);
    $this->getJson(route('admin.matura.additional_student_options', ['matura' => $session, 'query' => 'Testperson Import']))
        ->assertOk()->assertJsonPath('0.id', $source->id);
    $linked = $this->postJson($add, ['class_id' => $classes['8Z'], 'import116_id' => $source->id])
        ->assertCreated()->assertJsonPath('groups.1.students.0.sex', 'd')->json('groups.1.students.0.member_id');
    $this->postJson($add, ['class_id' => $classes['8Y'], 'import116_id' => $source->id])->assertUnprocessable();

    $select = route('admin.matura.update_students', $session);
    $this->patchJson($select, ['added_student_ids' => [$source->id], 'removed_student_ids' => [], 'added_manual_student_ids' => [$manual]])->assertOk();
    $this->getJson(route('admin.matura.students', $other))->assertJsonPath('groups.0.students.0.id', $manual)
        ->assertJsonPath('selected_student_ids', [])->assertJsonPath('selected_manual_student_ids', []);
    $edit = route('admin.matura.update_additional_student', [$session, $manual]);
    $this->patchJson($edit, ['class_id' => $classes['8Z'], 'first_name' => 'Ada', 'last_name' => 'Korrektur', 'sex' => 'm'])
        ->assertOk()->assertJsonPath('groups.0.students', [])->assertJsonPath('groups.1.students.1.last_name', 'Korrektur')
        ->assertJsonPath('groups.1.students.1.sex', 'm')
        ->assertJsonPath('selected_manual_student_ids', [$manual]);
    $this->getJson(route('admin.matura.students', $session))->assertJsonPath('groups.1.students.1.sex', 'm');
    $this->patchJson($edit, ['class_id' => $classes['8Z'], 'first_name' => 'Ada', 'last_name' => 'Korrektur', 'sex' => null])
        ->assertOk()->assertJsonPath('groups.1.students.1.sex', null);
    $this->patchJson(route('admin.matura.update_additional_student', [$session, $linked]), ['class_id' => $classes['8Z'], 'sex' => 'w'])
        ->assertUnprocessable()->assertJsonValidationErrors('sex');

    $this->actingAs($outsider)->deleteJson(route('admin.matura.delete_additional_student', [$foreign, $manual]))->assertNotFound();
    $this->actingAs($owner)->patchJson(route('admin.matura.update_additional_student', [$old, $manual]), [
        'class_id' => $classes['8Y'], 'first_name' => 'Ada', 'last_name' => 'Probe',
    ])->assertNotFound();
    $this->deleteJson(route('admin.matura.delete_additional_student', [$session, $manual]))->assertOk()->assertJsonPath('selected_manual_student_ids', []);
    $this->deleteJson(route('admin.matura.delete_additional_student', [$session, $linked]))->assertOk()->assertJsonPath('selected_student_ids', []);
    $this->assertDatabaseHas('import116', ['id' => $source->id, 'class' => '8A', 'last_name' => 'Import', 'sex' => 'd']);
    expect($session->assignedStudents()->count())->toBe(3);
});

test('assigns seats per room, counts selected pupils and preserves seating when editing exam dates', function () {
    [$owner, $session, $year] = maturaFixture(active: false);
    [$outsider, $foreign] = maturaFixture(active: false);
    [$first, $second] = $session->rooms()->orderBy('name')->get();
    $first->update(['capacity' => 2]);
    $second->update(['capacity' => 8]);
    $session->rooms()->create(['name' => 'Raum C']);
    [$one, $two] = $first->students()->orderBy('name')->get();
    $three = $second->students()->sole();
    $layout = ['columns' => 4, 'rows' => 4, 'desks' => [
        ['row' => 0, 'column' => 0, 'orientation' => 'horizontal', 'seats' => 2, 'usable_seats' => [1]],
        ['row' => 1, 'column' => 0, 'orientation' => 'vertical', 'seats' => 1, 'usable_seats' => [1]],
    ]];
    $presets = MaturaRoomPreset::query()->where('school_id', $owner->school_id)->get()->keyBy('name');
    foreach ([$first, $second] as $room) {
        $presets[$room->name]->update(['desk_layout' => MaturaDeskLayout::orderedFields($layout)]);
    }
    $read = route('admin.matura.seat_assignments', $session);
    $write = route('admin.matura.update_seat_assignments', $session);
    $metadata = route('admin.matura.update_metadata', $session);
    $index = route('admin.matura.index', ['schoolyear_id' => $year->id]);
    $bases = ['name' => 'Prüfung neu', 'exam_date' => '2026-10-05', 'exam_start_time' => '08:00', 'exam_end_time' => '12:00'];
    $assignment = fn (int $id, string $position): array => ['student_id' => $id, 'position' => $position];
    $change = fn (array $room, array $seats): array => ['room_id' => $room['id'], 'revision' => $room['revision'], 'seats' => $seats];

    $this->actingAs($outsider)->getJson($read)->assertNotFound();
    $this->patchJson($write, [])->assertNotFound();
    $this->patchJson($metadata, $bases)->assertNotFound();
    $rooms = $this->actingAs($owner)->getJson($read)->assertOk()->assertJsonPath('rooms.2.layout', null)->json('rooms');
    $this->getJson($index)->assertJsonPath('sessions.0.seated_students_count', 0)->assertJsonPath('sessions.0.unseated_students_count', 3)
        ->assertJsonPath('sessions.0.room_occupancy', [
            ['name' => 'Raum A', 'free_places' => 0], ['name' => 'Raum B', 'free_places' => 7], ['name' => 'Raum C', 'free_places' => null],
        ]);

    foreach ([[$assignment($one->id, '0:1')], [$assignment($three->id, '0:0')],
        [$assignment($one->id, '0:0'), $assignment($two->id, '0:0')]] as $invalid) {
        $this->patchJson($write, ['changes' => [$change($rooms[0], $invalid)]])->assertUnprocessable();
    }
    $foreignRoom = $foreign->rooms()->firstOrFail();
    $this->patchJson($write, ['changes' => [$change(array_replace($rooms[0], ['id' => $foreignRoom->id]), [])]])->assertUnprocessable();
    $partial = [$assignment($one->id, '0:0')];
    $this->patchJson($write, ['changes' => [$change($rooms[0], $partial)]])->assertNoContent();
    $this->getJson($index)->assertJsonPath('sessions.0.seated_students_count', 1)->assertJsonPath('sessions.0.unseated_students_count', 2);
    $this->patchJson($write, ['changes' => [$change($rooms[0], [$assignment($two->id, '0:0')])]])->assertConflict();

    $rooms = $this->getJson($read)->assertOk()->assertJsonPath('rooms.0.seats', $partial)->json('rooms');
    $full = [$assignment($one->id, '0:0'), $assignment($two->id, '1:0')];
    $this->patchJson($write, ['changes' => [$change($rooms[0], $full), $change($rooms[1], [$assignment($three->id, '0:0')])]])->assertNoContent();
    $this->getJson($index)->assertJsonPath('sessions.0.seated_students_count', 3)->assertJsonPath('sessions.0.unseated_students_count', 0);

    $unassigned = Import116::factory()->forSchool(School::findOrFail($owner->school_id))->importedBy($owner)
        ->create(['schoolyear_id' => $year->id, 'class' => '8Q']);
    $this->patchJson(route('admin.matura.update_classes', $session), ['added_classes' => ['8Q'], 'removed_classes' => []])->assertOk();
    $this->patchJson(route('admin.matura.update_students', $session), ['added_student_ids' => [$unassigned->id], 'removed_student_ids' => []])->assertOk();
    $this->getJson($index)->assertJsonPath('sessions.0.seated_students_count', 3)->assertJsonPath('sessions.0.unseated_students_count', 1);

    $this->patchJson($metadata, array_replace($bases, ['exam_end_time' => '06:00']))->assertUnprocessable();
    $this->patchJson($metadata, $bases + ['rooms' => []])->assertNoContent();
    $this->getJson($index)->assertJsonPath('sessions.0.name', 'Prüfung neu')->assertJsonPath('sessions.0.exam_day', '2026-10-05')
        ->assertJsonPath('sessions.0.exam_start_time', '08:00')->assertJsonPath('sessions.0.exam_end_time', '12:00')
        ->assertJsonPath('sessions.0.selected_classes', ['8Q'])->assertJsonPath('sessions.0.rooms_count', 3)
        ->assertJsonPath('sessions.0.seated_students_count', 3)->assertJsonPath('sessions.0.unseated_students_count', 1);
    $this->assertDatabaseHas('matura_students', ['id' => $two->id, 'matura_room_id' => $first->id]);

    $rooms = $this->getJson($read)->assertOk()->assertJsonCount(2, 'rooms.0.seats')->json('rooms');
    $preset = $presets[$first->name];
    $previous = MaturaDeskLayout::orderedFields($layout);
    unset($layout['desks'][0]['usable_seats']);
    $this->putJson(route('admin.matura.update_catalog_desk_layout', $preset), [
        'layout' => $layout, 'revision' => MaturaDeskLayout::revision($previous),
    ])->assertOk();
    $this->patchJson($write, ['changes' => [$change($rooms[0], $full)]])->assertConflict();
    $this->getJson($read)->assertJsonPath('rooms.0.seats', [$assignment($two->id, '1:0')]);

    $this->patchJson(route('admin.matura.update_room_assignments', $session), ['changes' => [[
        'key' => "manual:{$two->id}", 'previous_room_id' => $first->id, 'room_id' => $second->id,
    ]]])->assertNoContent();
    $this->getJson($read)->assertJsonPath('rooms.0.seats', [])->assertJsonPath('rooms.1.seats', [$assignment($three->id, '0:0')]);
    $this->getJson($index)->assertJsonPath('sessions.0.seated_students_count', 1)->assertJsonPath('sessions.0.unseated_students_count', 3);
});

test('renames and archives an additional class without rewriting old terms or deleting participants', function () {
    [$owner, $session, $year] = maturaFixture(active: false);
    $differentYear = Schoolyear::factory()->create(['school_id' => $owner->school_id]);
    $setup = app(MaturaSetupService::class);
    $older = $setup->save($owner, ['name' => 'Älterer Termin', 'exam_date' => '2026-09-10', 'schoolyear_id' => $year->id]);
    $future = $setup->save($owner, ['name' => 'Späterer Termin', 'exam_date' => '2026-10-10', 'schoolyear_id' => $year->id]);
    $wrongYear = $setup->save($owner, ['name' => 'Anderes Jahr', 'exam_date' => '2026-09-10', 'schoolyear_id' => $differentYear->id]);
    [$outsider, $foreign] = maturaFixture(active: false);
    $this->actingAs($owner)->postJson(route('admin.matura.add_additional_class', $session), ['name' => '8Q'])->assertCreated();
    $class = MaturaAdditionalClass::query()->sole();
    $staff = Import116::factory()->forSchool(School::findOrFail($owner->school_id))->importedBy($owner)
        ->create(['schoolyear_id' => $year->id, 'class' => '8A', 'last_name' => 'Zobel']);
    $this->postJson(route('admin.matura.store_additional_student', $session), [
        'class_id' => $class->id, 'import116_id' => $staff->id,
    ])->assertCreated();
    $memberId = $this->postJson(route('admin.matura.store_additional_student', $session), [
        'class_id' => $class->id, 'first_name' => 'Alex', 'last_name' => 'Beispiel',
    ])->assertCreated()->json('groups.0.students.0.id');
    foreach ([$session, $older] as $term) {
        $this->patchJson(route('admin.matura.update_classes', $term), ['added_classes' => ['8Q'], 'removed_classes' => []])->assertOk();
        $this->patchJson(route('admin.matura.update_students', $term), [
            'added_student_ids' => [$staff->id], 'removed_student_ids' => [], 'added_manual_student_ids' => [$memberId],
        ])->assertOk();
    }
    $older->update(['status' => 'closed']);
    $events = $older->events()->orderBy('id')->get()->toArray();
    $originalRooms = $session->rooms()->pluck('id')->all();
    $rename = route('admin.matura.rename_additional_class', [$session, $class]);
    $archive = route('admin.matura.archive_additional_class', [$session, $class]);
    $this->actingAs($outsider)->patchJson($rename, ['previous_name' => '8Q', 'name' => '8Z'])->assertNotFound();
    $this->deleteJson(route('admin.matura.archive_additional_class', [$foreign, $class]), ['previous_name' => '8Q'])->assertNotFound();
    $this->actingAs($owner)->deleteJson(route('admin.matura.archive_additional_class', [$wrongYear, $class]), ['previous_name' => '8Q'])->assertNotFound();
    $this->patchJson($rename, ['previous_name' => '8Q', 'name' => '8A'])->assertUnprocessable();
    $this->patchJson($rename, ['previous_name' => '8Q', 'name' => ' 8Z '])->assertOk()->assertJsonPath('selected_classes', ['8Z']);
    $this->getJson(route('admin.matura.students', $older))->assertOk()->assertJsonPath('groups.0.class_name', '8Z')
        ->assertJsonPath('selected_student_ids', [$staff->id])->assertJsonPath('selected_manual_student_ids', [$memberId]);
    $this->deleteJson($archive, ['previous_name' => '8Q'])->assertConflict();
    $this->deleteJson($archive, ['previous_name' => '8Z'])->assertOk()->assertJsonPath('selected_classes', [])
        ->assertJsonPath('classes', ['8A']);

    $this->assertSoftDeleted($class);
    expect($session->fresh()->setupConfiguration()['selected_classes'])->toBe(['8Z']);
    expect($older->events()->orderBy('id')->get()->toArray())->toBe($events);
    expect($session->rooms()->pluck('id')->all())->toBe($originalRooms);
    expect($session->assignedStudents()->count())->toBe(3);
    $this->getJson(route('admin.matura.students', $session))->assertOk()->assertJsonPath('groups.0.selection_enabled', false)
        ->assertJsonPath('selected_student_ids', [$staff->id])->assertJsonPath('selected_manual_student_ids', [$memberId]);
    $this->getJson(route('admin.matura.students', $future))->assertOk()->assertJsonPath('groups', []);
    $this->patchJson(route('admin.matura.update_classes', $future), ['added_classes' => ['8Q'], 'removed_classes' => []])->assertConflict();
    $this->postJson(route('admin.matura.add_additional_class', $future), ['name' => '8Q'])->assertUnprocessable();
    $this->assertDatabaseHas('import116', ['id' => $staff->id, 'class' => '8A']);
});

test('manages an unselected class from the student dialog without changing term selection', function () {
    [$owner, $session] = maturaFixture(active: false);
    $students = route('admin.matura.students', $session);
    $add = route('admin.matura.store_additional_student', $session);
    $this->actingAs($owner)->getJson($students)->assertOk()->assertJsonPath('additional_classes', []);
    $this->postJson(route('admin.matura.add_additional_class', $session), ['name' => '8Q'])->assertCreated();
    $class = MaturaAdditionalClass::query()->sole();
    $this->getJson($students)->assertJsonPath('groups.0.class_name', '8Q')->assertJsonPath('groups.0.students', [])
        ->assertJsonPath('groups.0.selected_for_term', false);
    $member = $this->postJson($add, ['class_id' => $class->id, 'first_name' => 'Alex', 'last_name' => 'Beispiel'])->assertCreated()
        ->assertJsonPath('selected_manual_student_ids', [])->json('groups.0.students.0.id');
    $this->patchJson(route('admin.matura.update_students', $session), [
        'added_student_ids' => [], 'removed_student_ids' => [], 'added_manual_student_ids' => [$member],
    ])->assertUnprocessable();
    $this->patchJson(route('admin.matura.update_additional_student', [$session, $member]), [
        'class_id' => $class->id, 'first_name' => 'Alex', 'last_name' => 'Korrektur',
    ])->assertOk()->assertJsonPath('groups.0.students.0.last_name', 'Korrektur');
    $this->deleteJson(route('admin.matura.delete_additional_student', [$session, $member]))->assertOk()->assertJsonPath('groups.0.students', []);
    expect($session->fresh()->setupConfiguration()['selected_classes'])->toBe([]);
    expect($session->assignedStudents()->count())->toBe(3);
});

test('unassigned manual students survive a setup edit and can be assigned to a room', function () {
    [$owner, $session, $year] = maturaFixture(active: false);
    $session->students()->update(['matura_room_id' => null]);
    $student = $session->students()->orderBy('id')->firstOrFail();
    $this->actingAs($owner);

    $this->putJson(route('admin.matura.update', $session), [
        'name' => $session->name, 'exam_date' => $session->exam_date->toDateString(), 'schoolyear_id' => $year->id,
        'waiting_places' => 1, 'rooms' => [
            ['name' => 'Raum A', 'student_ids' => [], 'manual_students' => []],
            ['name' => 'Raum B', 'student_ids' => [], 'manual_students' => []],
        ],
    ])->assertOk();
    $this->getJson(route('admin.matura.index', ['schoolyear_id' => $year->id]))
        ->assertOk()->assertJsonPath('sessions.0.students_count', 0);
    $this->getJson(route('admin.matura.show', $session))->assertOk()->assertJsonCount(0, 'students');
    $this->putJson(route('admin.matura.lifecycle', $session), ['status' => 'active', 'waiting_places' => 1])
        ->assertUnprocessable();
    $this->getJson(route('admin.matura.rooms', $session))->assertOk()->assertJsonCount(3, 'unassigned_manual_students');

    [$firstRoom, $secondRoom] = $session->rooms()->orderBy('id')->get();
    $assign = route('admin.matura.update_room', [$session, $firstRoom]);
    $payload = ['manual_student_id' => $student->id];
    $this->patchJson($assign, $payload)->assertOk()->assertJsonPath('students_count', 1)->assertJsonPath('room.students_count', 1);
    $this->patchJson($assign, $payload)->assertOk()->assertJsonPath('room.students_count', 1);
    $this->patchJson(route('admin.matura.update_room', [$session, $secondRoom]), $payload)->assertConflict();

    $this->assertDatabaseHas('matura_students', ['id' => $student->id, 'matura_room_id' => $firstRoom->id, 'name' => $student->name, 'class_name' => $student->class_name]);
    $this->getJson(route('admin.matura.rooms', $session))->assertOk()->assertJsonCount(2, 'unassigned_manual_students');
});

test('00-manager requires authentication and preserves school and ownership boundaries', function () {
    [$owner, $session, $year] = maturaFixture();
    $this->getJson(route('admin.matura.index'))->assertUnauthorized();
    $this->actingAs($owner)->getJson(route('admin.matura.show', $session))->assertOk()->assertJsonPath('actor.manager', true);
    $outsider = User::factory()->create(['school_id' => $owner->school_id, 'is_active' => true]);
    $outsider->assignRole('teacher');
    $this->actingAs($outsider)->getJson(route('admin.matura.show', $session))->assertForbidden();
    $this->getJson(route('admin.matura.index', ['schoolyear_id' => $year->id]))->assertOk()->assertJsonCount(0, 'sessions');
    [$other] = maturaFixture();
    $this->actingAs($other)->getJson(route('admin.matura.show', $session))->assertNotFound();
    $this->getJson(route('admin.matura.pdf', $session))->assertNotFound();
});

test('matura selection requires an own-school year and only lists accessible sessions in that year', function () {
    [$owner, $session, $year] = maturaFixture();
    $otherYear = Schoolyear::factory()->create(['school_id' => $owner->school_id]);
    $otherSession = app(MaturaSetupService::class)->save($owner, [
        'name' => 'Anderes Schuljahr', 'exam_date' => $session->exam_date->toDateString(),
        'schoolyear_id' => $otherYear->id, 'waiting_places' => 1,
        'rooms' => [['name' => 'A', 'student_ids' => [], 'manual_students' => []]],
    ]);
    [$foreignOwner, $foreignSession, $foreignYear] = maturaFixture();
    $foreignSession->update(['schoolyear_id' => $year->id]);
    $this->actingAs($owner);
    $this->getJson(route('admin.matura.index'))->assertUnprocessable()->assertJsonValidationErrors('schoolyear_id');
    $this->getJson(route('admin.matura.index', ['schoolyear_id' => 'invalid']))->assertUnprocessable();
    $this->getJson(route('admin.matura.index', ['schoolyear_id' => $foreignYear->id]))->assertNotFound();
    $this->getJson(route('admin.matura.index', ['schoolyear_id' => $year->id]))
        ->assertOk()->assertJsonCount(1, 'sessions')->assertJsonPath('sessions.0.id', $session->id);
    $this->getJson(route('admin.matura.index', ['schoolyear_id' => $otherYear->id]))
        ->assertOk()->assertJsonCount(1, 'sessions')->assertJsonPath('sessions.0.id', $otherSession->id);
    Role::findOrCreate('admin', 'web');
    $owner->assignRole('admin');
    $this->getJson(route('admin.matura.index', ['schoolyear_id' => $year->id]))
        ->assertOk()->assertJsonCount(1, 'sessions')->assertJsonPath('sessions.0.id', $session->id);
});

test('setup snapshots current imported students and rejects cross-school and duplicate assignments', function () {
    [$owner, , $year] = maturaFixture();
    $source = Import116::factory()->forSchool(School::findOrFail($owner->school_id))->importedBy($owner)->create(['schoolyear_id' => $year->id, 'last_name' => 'Änderung', 'class' => '8Z']);
    $payload = ['name' => 'Mathematik', 'exam_date' => '2026-10-04', 'waiting_places' => 0, 'schoolyear_id' => $year->id,
        'rooms' => [['name' => 'A', 'student_ids' => [$source->id], 'manual_students' => []]]];
    $this->actingAs($owner)->postJson(route('admin.matura.store'), $payload)->assertCreated();
    $this->assertDatabaseHas('matura_students', ['import116_id' => $source->id, 'class_name' => '8Z']);
    $payload['rooms'][] = ['name' => 'B', 'student_ids' => [$source->id], 'manual_students' => []];
    $this->postJson(route('admin.matura.store'), $payload)->assertUnprocessable();
    $payload['rooms'] = [['name' => 'A', 'student_ids' => [$source->id], 'manual_students' => []]];
    $payload['schoolyear_id'] = Schoolyear::factory()->create()->id;
    $this->postJson(route('admin.matura.store'), $payload)->assertNotFound();
});

test('creates a basic matura draft and keeps its optional times during later preparation', function (array $times) {
    [$owner, , $year] = maturaFixture();
    $basics = ['schoolyear_id' => $year->id, 'name' => 'Englisch', 'exam_date' => '2027-05-04'];
    $this->actingAs($owner);
    $id = $this->postJson(route('admin.matura.store'), $basics + $times)->assertCreated()->json('id');

    $this->getJson(route('admin.matura.show', $id))->assertOk()
        ->assertJsonPath('session.name', 'Englisch')->assertJsonPath('session.exam_date', '2027-05-04')
        ->assertJsonPath('session.status', 'draft')->assertJsonPath('session.exam_start_time', $times['exam_start_time'] ?? null)
        ->assertJsonPath('session.exam_end_time', $times['exam_end_time'] ?? null)->assertJsonCount(0, 'rooms');
    $this->postJson(route('admin.matura.invite', $id), ['name' => 'Aufsicht', 'hours' => 4])->assertUnprocessable();
    $this->putJson(route('admin.matura.update', $id), $basics + ['waiting_places' => 1, 'rooms' => []])->assertOk();
    $this->putJson(route('admin.matura.update', $id), $basics + [
        'waiting_places' => 1,
        'rooms' => [['name' => 'Raum A', 'student_ids' => [], 'manual_students' => [['name' => 'Max Muster']]]],
    ])->assertOk();
    $this->putJson(route('admin.matura.lifecycle', $id), ['status' => 'active', 'waiting_places' => 1])->assertOk()
        ->assertJsonPath('session.exam_start_time', $times['exam_start_time'] ?? null)
        ->assertJsonPath('session.exam_end_time', $times['exam_end_time'] ?? null);
})->with([
    'without times' => [[]],
    'with times' => [['exam_start_time' => '08:30', 'exam_end_time' => '11:45']],
]);

test('rejects incomplete or reversed exam times on a new matura', function () {
    [$owner, , $year] = maturaFixture();
    $basics = ['schoolyear_id' => $year->id, 'name' => 'Englisch', 'exam_date' => '2027-05-04'];

    $this->actingAs($owner)->postJson(route('admin.matura.store'), $basics + ['exam_start_time' => '08:30'])
        ->assertUnprocessable()->assertJsonValidationErrors('exam_end_time');
    $this->postJson(route('admin.matura.store'), $basics + ['exam_start_time' => '08:30', 'exam_end_time' => '08:00'])
        ->assertUnprocessable()->assertJsonValidationErrors('exam_end_time');
    $this->assertDatabaseMissing('matura_sessions', ['name' => 'Englisch']);
});

test('lists the matura schoolyear classes and applies class changes without replacing rooms or manual students', function () {
    [$owner, , $year] = maturaFixture(active: false);
    $school = School::findOrFail($owner->school_id);
    $otherYear = Schoolyear::factory()->create(['school_id' => $school->id]);
    $import = Import116::factory()->forSchool($school)->importedBy($owner);
    $assigned = $import->create(['schoolyear_id' => $year->id, 'class' => '8A']);
    $import->create(['schoolyear_id' => $year->id, 'class' => '8B']);
    $import->create(['schoolyear_id' => $year->id, 'class' => '8C']);
    $import->create(['schoolyear_id' => $otherYear->id, 'class' => '8X']);
    $import->deleted()->create(['schoolyear_id' => $year->id, 'class' => '8Y']);
    $session = app(MaturaSetupService::class)->save($owner, [
        'name' => 'Französisch', 'exam_date' => '2027-05-04', 'schoolyear_id' => $year->id,
        'exam_start_time' => '08:00', 'exam_end_time' => '10:00', 'toilet_places' => 2,
        'rooms' => [['name' => 'Raum A', 'student_ids' => [$assigned->id], 'manual_students' => [['name' => 'Manuell', 'class_name' => '8A']]]],
    ]);
    $room = $session->rooms()->sole();
    $read = route('admin.matura.classes', $session);
    $write = route('admin.matura.update_classes', $session);
    $this->actingAs($owner)->getJson($read)->assertOk()->assertExactJson([
        'classes' => ['8A', '8B', '8C'], 'selected_classes' => ['8A'], 'additional_classes' => [], 'can_manage_additional_roster' => true, 'editable' => true,
    ]);

    $this->patchJson($write, ['added_classes' => ['8C'], 'removed_classes' => []])->assertOk()->assertJsonPath('students_count', 2);
    $this->patchJson($write, ['added_classes' => ['8B'], 'removed_classes' => ['8A']])->assertOk()
        ->assertJsonPath('students_count', 1)->assertJsonPath('selected_classes', ['8C', '8B']);

    $this->getJson($read)->assertOk()->assertJsonPath('selected_classes', ['8C', '8B']);
    $this->getJson(route('admin.matura.index', ['schoolyear_id' => $year->id]))->assertOk()
        ->assertJsonPath('sessions.0.selected_classes', ['8C', '8B'])->assertJsonMissingPath('sessions.0.latest_setup_configuration');
    $this->assertDatabaseMissing('matura_students', ['matura_session_id' => $session->id, 'import116_id' => $assigned->id]);
    $this->assertDatabaseHas('matura_students', ['matura_session_id' => $session->id, 'matura_room_id' => $room->id, 'name' => 'Manuell']);
    $this->getJson(route('admin.matura.show', $session))->assertOk()->assertJsonPath('rooms.0.id', $room->id)
        ->assertJsonPath('session.exam_start_time', '08:00')->assertJsonPath('session.toilet_places', 2);

    $previousEvents = $session->events()->count();
    $this->patchJson($write, ['added_classes' => ['8B'], 'removed_classes' => ['8A']])->assertOk()->assertJsonPath('students_count', 1);
    expect($session->events()->count())->toBe($previousEvents);
});

test('validates class changes before removing saved assignments', function (array $added, string $message) {
    [$owner, $session] = maturaFixture(active: false);
    $this->actingAs($owner)->patchJson(route('admin.matura.update_classes', $session), ['added_classes' => $added, 'removed_classes' => ['8A']])
        ->assertUnprocessable()->assertJsonPath('message', $message);
    expect($session->students()->count())->toBe(3);
    expect($session->events()->count())->toBe(1);
})->with([
    'class outside the schoolyear' => [['8X'], 'Bitte Klassen aus dem gewählten Schuljahr auswählen.'],
    'contradictory changes' => [['8A'], 'Eine Klasse kann nur hinzugefügt oder entfernt werden.'],
]);

test('protects class reads and writes with the existing matura permissions', function () {
    [$owner, $session] = maturaFixture(active: false);
    $read = route('admin.matura.classes', $session);
    $write = route('admin.matura.update_classes', $session);
    $changes = ['added_classes' => [], 'removed_classes' => []];
    $this->getJson($read)->assertUnauthorized();
    $this->patchJson($write, $changes)->assertUnauthorized();

    $colleague = User::factory()->create(['school_id' => $owner->school_id, 'is_active' => true]);
    $colleague->assignRole('teacher');
    $this->actingAs($colleague)->getJson($read)->assertForbidden();
    $this->patchJson($write, $changes)->assertForbidden();

    [$outsider] = maturaFixture();
    $this->actingAs($outsider)->getJson($read)->assertNotFound();
    $this->patchJson($write, $changes)->assertNotFound();
});

test('returns a read-only class selection and rejects writes when the matura is locked', function (string $lock) {
    [$owner, $session] = maturaFixture(active: false);
    $this->actingAs($owner);
    if ($lock === 'access') {
        $this->postJson(route('admin.matura.invite', $session), ['name' => 'Aufsicht', 'hours' => 4])->assertCreated();
    } else {
        $session->update(['status' => $lock]);
    }

    $this->getJson(route('admin.matura.classes', $session))->assertOk()->assertJsonPath('editable', false);
    $this->patchJson(route('admin.matura.update_classes', $session), ['added_classes' => [], 'removed_classes' => ['8A']])->assertConflict();
    $this->getJson(route('admin.matura.students', $session))->assertOk()->assertJsonPath('editable', false);
    $this->patchJson(route('admin.matura.update_students', $session), ['added_student_ids' => [], 'removed_student_ids' => []])->assertConflict();
    $room = $session->rooms()->firstOrFail();
    $this->getJson(route('admin.matura.rooms', $session))->assertOk()->assertJsonPath('editable', false);
    $this->postJson(route('admin.matura.store_room', $session), ['name' => 'Raum C'])->assertConflict();
    $this->patchJson(route('admin.matura.update_room', [$session, $room]), ['name' => 'Raum X'])->assertConflict();
    expect($session->students()->count())->toBe(3);
})->with(['active', 'closed', 'access']);

test('groups individually selected students by assigned class and keeps their selection independent of rooms', function () {
    [$owner, , $year] = maturaFixture(active: false);
    $import = Import116::factory()->forSchool(School::findOrFail($owner->school_id))->importedBy($owner);
    $roomStudent = $import->create(['schoolyear_id' => $year->id, 'class' => '8A', 'last_name' => 'Albert']);
    $otherStudent = $import->create(['schoolyear_id' => $year->id, 'class' => '8A', 'last_name' => 'Zeiler']);
    $secondClassStudent = $import->create(['schoolyear_id' => $year->id, 'class' => '8B']);
    $session = app(MaturaSetupService::class)->save($owner, [
        'name' => 'Englisch', 'exam_date' => '2027-05-04', 'schoolyear_id' => $year->id, 'selected_classes' => ['8B', '8A'],
        'rooms' => [['name' => 'Raum A', 'student_ids' => [$roomStudent->id], 'manual_students' => []]],
    ]);
    $read = route('admin.matura.students', $session);
    $write = route('admin.matura.update_students', $session);
    $overview = route('admin.matura.index', ['schoolyear_id' => $year->id]);
    $this->actingAs($owner)->getJson($read)->assertOk()->assertJsonPath('groups.0.class_name', '8A')
        ->assertJsonPath('groups.0.students.0.id', $roomStudent->id)->assertJsonPath('groups.0.students.1.id', $otherStudent->id)
        ->assertJsonPath('groups.1.class_name', '8B')->assertJsonPath('groups.1.students.0.id', $secondClassStudent->id)
        ->assertJsonPath('selected_student_ids', [$roomStudent->id]);
    $this->getJson($overview)->assertOk()->assertJsonPath('sessions.0.selected_students_count', 1)
        ->assertJsonPath('sessions.0.available_students_count', 3);

    $this->patchJson($write, ['added_student_ids' => [$secondClassStudent->id], 'removed_student_ids' => []])->assertOk();
    $this->patchJson($write, ['added_student_ids' => [$otherStudent->id], 'removed_student_ids' => [$roomStudent->id]])
        ->assertOk()->assertJsonPath('id', $session->id);
    $this->getJson($read)->assertOk()->assertJsonPath('selected_student_ids', [$secondClassStudent->id, $otherStudent->id]);
    $this->getJson($overview)->assertOk()->assertJsonPath('sessions.0.selected_students_count', 2)
        ->assertJsonPath('sessions.0.students_count', 1);
    expect($session->students()->pluck('import116_id')->all())->toBe([$roomStudent->id]);

    $this->patchJson(route('admin.matura.update_classes', $session), ['added_classes' => [], 'removed_classes' => ['8B']])->assertOk();
    $this->getJson($overview)->assertOk()->assertJsonPath('sessions.0.selected_students_count', 1)
        ->assertJsonPath('sessions.0.available_students_count', 2);
    $this->patchJson(route('admin.matura.update_classes', $session), ['added_classes' => ['8B'], 'removed_classes' => []])->assertOk();
    $this->getJson($read)->assertOk()->assertJsonPath('selected_student_ids', [$otherStudent->id]);
    $this->patchJson($write, ['added_student_ids' => [], 'removed_student_ids' => [$otherStudent->id]])->assertOk();
    $this->getJson($read)->assertOk()->assertJsonPath('selected_student_ids', []);
    expect($session->students()->pluck('import116_id')->all())->toBe([$roomStudent->id]);
});

test('assigns selected students to existing rooms as one save and preserves their records when moving or unassigning', function () {
    [$owner, $session, $year] = maturaFixture(active: false);
    $import = Import116::factory()->forSchool(School::findOrFail($owner->school_id))->importedBy($owner);
    $selected = $import->create(['schoolyear_id' => $year->id, 'class' => '8A']);
    $unselected = $import->create(['schoolyear_id' => $year->id, 'class' => '8A']);
    $roomA = $session->rooms()->where('name', 'Raum A')->sole();
    $roomB = $session->rooms()->where('name', 'Raum B')->sole();
    $roomA->update(['capacity' => 3]);
    $roomB->update(['capacity' => 1]);
    $this->actingAs($owner)->postJson(route('admin.matura.add_additional_class', $session), ['name' => '8Z'])->assertCreated();
    $class = MaturaAdditionalClass::query()->where('school_id', $owner->school_id)->where('name', '8Z')->sole();
    $this->patchJson(route('admin.matura.update_classes', $session), ['added_classes' => ['8A', '8Z'], 'removed_classes' => []])->assertOk();
    $manual = $this->postJson(route('admin.matura.store_additional_student', $session), [
        'class_id' => $class->id, 'first_name' => 'Alex', 'last_name' => 'Muster',
    ])->assertCreated()->json('groups.1.students.0.id');
    $this->patchJson(route('admin.matura.update_students', $session), [
        'added_student_ids' => [$selected->id], 'removed_student_ids' => [], 'added_manual_student_ids' => [$manual],
    ])->assertOk();

    $read = route('admin.matura.room_assignments', $session);
    $write = route('admin.matura.update_room_assignments', $session);
    $overview = route('admin.matura.index', ['schoolyear_id' => $year->id]);
    $importKey = "import:{$selected->id}";
    $manualKey = "additional:{$manual}";
    $this->getJson($read)->assertOk()->assertHeader('Cache-Control', 'no-store, private')->assertJsonCount(5, 'students')
        ->assertJsonFragment(['key' => $importKey])->assertJsonFragment(['key' => $manualKey])
        ->assertJsonMissing(['key' => "import:{$unselected->id}"]);
    $this->getJson($overview)->assertOk()->assertJsonPath('sessions.0.students_count', 3)
        ->assertJsonPath('sessions.0.unassigned_students_count', 2)->assertJsonPath('sessions.0.needs_rooms', true);
    $roomB->update(['capacity' => 2]);
    $this->getJson($overview)->assertOk()->assertJsonPath('sessions.0.needs_rooms', false);
    $move = fn (string $key, ?int $before, ?int $target): array => ['key' => $key, 'previous_room_id' => $before, 'room_id' => $target];
    $this->patchJson($write, ['changes' => [$move($importKey, null, $roomA->id), $move($manualKey, null, $roomA->id)]])
        ->assertUnprocessable();
    expect($session->students()->count())->toBe(3);

    $batch = ['changes' => [$move($importKey, null, $roomA->id), $move($manualKey, null, $roomB->id)]];
    $this->patchJson($write, $batch)->assertNoContent();
    $this->patchJson($write, $batch)->assertNoContent();
    $this->getJson($overview)->assertOk()->assertJsonPath('sessions.0.unassigned_students_count', 0);
    $added = $session->students()->where('matura_additional_student_id', $manual)->sole();
    expect($added->name)->toBe('Muster Alex');
    expect($added->matura_room_id)->toBe($roomB->id);
    expect($session->events()->where('action', 'room_assignments_changed')->count())->toBe(1);
    $this->patchJson($write, ['changes' => [$move($manualKey, null, $roomA->id)]])->assertConflict();
    $this->patchJson($write, ['changes' => [$move($manualKey, $roomB->id, null)]])->assertNoContent();
    expect($added->refresh()->matura_room_id)->toBeNull();
    $this->patchJson($write, ['changes' => [$move($manualKey, null, $roomB->id)]])->assertNoContent();
    expect($added->refresh()->matura_room_id)->toBe($roomB->id);
    expect($roomA->students()->count())->toBe(3);
    expect($session->students()->count())->toBe(5);

    [$otherOwner, $otherTerm] = maturaFixture(active: false);
    $foreignRoom = $otherTerm->rooms()->firstOrFail();
    $this->patchJson($write, ['changes' => [$move($manualKey, $roomB->id, $foreignRoom->id)]])->assertUnprocessable();
    $this->actingAs($otherOwner)->getJson($read)->assertNotFound();

    $rooms = $session->rooms()->with('students')->get()->map(fn ($room): array => [
        'room_id' => $room->id, 'name' => $room->name,
        'student_ids' => $room->students->pluck('import116_id')->filter()->values()->all(),
        'manual_students' => $room->students->whereNull('import116_id')->whereNull('matura_additional_student_id')
            ->map(fn ($student): array => $student->only(['name', 'class_name']))->values()->all(),
    ])->all();
    $this->actingAs($owner)->putJson(route('admin.matura.update', $session), [
        'name' => $session->name, 'schoolyear_id' => $year->id, 'exam_date' => $session->exam_date->toDateString(),
        'waiting_places' => 1, 'selected_classes' => ['8A', '8Z'], 'rooms' => $rooms,
    ])->assertOk();
    expect($added->refresh()->room->name)->toBe('Raum B');

    $session->update(['status' => 'active']);
    $this->getJson($read)->assertOk()->assertJsonPath('editable', false);
    $this->patchJson($write, ['changes' => [$move($manualKey, $added->matura_room_id, null)]])->assertConflict();
});

test('flags a matura without rooms and treats an uncapped assigned room as having no fixed limit', function (): void {
    [$owner, , $year] = maturaFixture(active: false);
    $session = app(MaturaSetupService::class)->save($owner, [
        'name' => 'Englisch', 'exam_date' => '2027-05-04', 'schoolyear_id' => $year->id,
    ]);
    $overview = route('admin.matura.index', ['schoolyear_id' => $year->id]);
    $this->actingAs($owner)->getJson($overview)->assertOk()->assertJsonPath('sessions.0.id', $session->id)
        ->assertJsonPath('sessions.0.needs_rooms', true);
    $session->rooms()->create(['name' => 'Raum ohne feste Kapazität']);
    $this->getJson($overview)->assertOk()->assertJsonPath('sessions.0.needs_rooms', false);
});

test('scopes student selection to the matura, its school, schoolyear and classes', function () {
    [$owner, $session, $year] = maturaFixture(active: false);
    [$foreignOwner, , $foreignYear] = maturaFixture();
    $school = School::findOrFail($owner->school_id);
    $otherYear = Schoolyear::factory()->create(['school_id' => $school->id]);
    $import = Import116::factory()->forSchool($school)->importedBy($owner);
    $eligible = $import->create(['schoolyear_id' => $year->id, 'class' => '8A']);
    $otherClass = $import->create(['schoolyear_id' => $year->id, 'class' => '8B']);
    $old = $import->create(['schoolyear_id' => $otherYear->id, 'class' => '8A']);
    $inactive = $import->deleted()->create(['schoolyear_id' => $year->id, 'class' => '8A']);
    $foreign = Import116::factory()->forSchool(School::findOrFail($foreignOwner->school_id))->importedBy($foreignOwner)
        ->create(['schoolyear_id' => $foreignYear->id, 'class' => '8A']);
    $otherMatura = app(MaturaSetupService::class)->save($owner, [
        'name' => 'Mathematik', 'exam_date' => '2027-05-05', 'schoolyear_id' => $year->id, 'selected_classes' => ['8B'],
    ]);
    $read = route('admin.matura.students', $session);
    $write = route('admin.matura.update_students', $session);
    $this->getJson($read)->assertUnauthorized();
    $this->patchJson($write, ['added_student_ids' => [], 'removed_student_ids' => []])->assertUnauthorized();
    $this->actingAs($foreignOwner)->getJson($read)->assertNotFound();
    $this->patchJson($write, ['added_student_ids' => [], 'removed_student_ids' => []])->assertNotFound();

    $this->actingAs($owner)->patchJson(route('admin.matura.update_classes', $session), ['added_classes' => ['8A'], 'removed_classes' => []])->assertOk();
    $this->getJson($read)->assertOk()->assertJsonCount(1, 'groups.0.students')->assertJsonPath('groups.0.students.0.id', $eligible->id);
    foreach ([$foreign, $old, $otherClass, $inactive] as $unavailable) {
        $this->patchJson($write, ['added_student_ids' => [$eligible->id, $unavailable->id], 'removed_student_ids' => []])
            ->assertUnprocessable()->assertJsonPath('message', 'Bitte Schüler aus den zugeordneten Klassen dieser Matura auswählen.');
    }
    $this->getJson($read)->assertOk()->assertJsonPath('selected_student_ids', []);
    $this->patchJson($write, ['added_student_ids' => [$eligible->id], 'removed_student_ids' => []])->assertOk();
    $this->getJson(route('admin.matura.students', $otherMatura))->assertOk()->assertJsonPath('selected_student_ids', [])
        ->assertJsonPath('groups.0.students.0.id', $otherClass->id);
});

test('lists and adds rooms and renames a room in place with all student assignments intact', function () {
    [$owner, $session] = maturaFixture(active: false);
    $room = $session->rooms()->where('name', 'Raum A')->sole();
    $assignedStudents = $room->students()->orderBy('id')->pluck('id')->all();
    $this->actingAs($owner)->getJson(route('admin.matura.rooms', $session))->assertOk()
        ->assertJsonPath('editable', true)->assertJsonCount(2, 'rooms')
        ->assertJsonPath('rooms.0.id', $room->id)->assertJsonPath('rooms.0.students_count', 2);

    $new = $this->postJson(route('admin.matura.store_room', $session), ['name' => 'Raum C'])->assertCreated()
        ->assertJsonPath('room.students_count', 0)->assertJsonPath('rooms_count', 3)->json('room.id');
    $this->patchJson(route('admin.matura.update_room', [$session, $room]), ['name' => 'Prüfungsraum'])->assertOk()
        ->assertJsonPath('room.id', $room->id)->assertJsonPath('room.students_count', 2)->assertJsonPath('rooms_count', 3);

    $this->getJson(route('admin.matura.rooms', $session))->assertOk()->assertJsonPath('rooms.0.name', 'Prüfungsraum')
        ->assertJsonPath('rooms.2.id', $new)->assertJsonPath('rooms.2.name', 'Raum C');
    expect($room->students()->orderBy('id')->pluck('id')->all())->toBe($assignedStudents);
});

test('stores and rereads a V4 room capacity while preserving rooms without capacity', function (): void {
    [$owner, $session] = maturaFixture(active: false);
    $tool = SchoolTool::query()->where('school_id', $owner->school_id)->firstOrFail();
    $tool->update(['version_four_features' => ['admin_design' => true]]);
    $list = route('admin.matura.rooms', $session);
    $create = route('admin.matura.store_room', $session);

    $this->actingAs($owner)->getJson($list)->assertOk()
        ->assertJsonPath('max_room_capacity', 700)
        ->assertJsonStructure(['rooms' => [['capacity']]])
        ->assertJsonPath('rooms.0.capacity', null);

    foreach ([0, -1, 23.5, '24', 701] as $invalid) {
        $this->postJson($create, ['name' => 'Raum C', 'capacity' => $invalid])
            ->assertUnprocessable()->assertJsonValidationErrors(['capacity']);
    }

    $room = $this->postJson($create, ['name' => 'Raum C', 'capacity' => 24])->assertCreated()
        ->assertJsonPath('room.capacity', 24)->json('room.id');
    $this->getJson($list)->assertOk()->assertJsonPath('rooms.2.capacity', 24);
    $this->patchJson(route('admin.matura.update_room', [$session, $room]), ['name' => 'Raum C', 'capacity' => 30])
        ->assertOk()->assertJsonPath('room.capacity', 30);

    $tool->update(['version_four_features' => ['admin_design' => false]]);
    $this->getJson($list)->assertOk()->assertJsonMissingPath('rooms.2.capacity');
    $this->patchJson(route('admin.matura.update_room', [$session, $room]), ['name' => 'Raum C neu'])->assertOk();
    $this->patchJson(route('admin.matura.update_room', [$session, $room]), ['name' => 'Raum C neu', 'capacity' => 31])
        ->assertUnprocessable()->assertJsonValidationErrors(['capacity']);
    $this->assertDatabaseHas('matura_rooms', ['id' => $room, 'name' => 'Raum C neu', 'capacity' => 30]);

    $rooms = $session->rooms()->with('students')->orderBy('id')->get()->map(fn ($existing): array => [
        'room_id' => $existing->id,
        'name' => $existing->id === $room ? 'Raum C umbenannt' : $existing->name,
        'student_ids' => [],
        'manual_students' => $existing->students->map(fn ($student): array => $student->only(['name', 'class_name']))->all(),
    ])->all();
    $this->putJson(route('admin.matura.update', $session), [
        'name' => $session->name,
        'schoolyear_id' => $session->schoolyear_id,
        'exam_date' => $session->exam_date->toDateString(),
        'waiting_places' => $session->waiting_places,
        'rooms' => $rooms,
    ])->assertOk();
    $this->assertDatabaseHas('matura_rooms', [
        'matura_session_id' => $session->id, 'name' => 'Raum C umbenannt', 'capacity' => 30,
    ]);
});

test('renames the selected room and its catalog entry in place without losing the term assignment', function (): void {
    [$owner, $session, $year] = maturaFixture(active: false);
    SchoolTool::query()->where('school_id', $owner->school_id)->firstOrFail()
        ->update(['version_four_features' => ['admin_design' => true]]);
    $room = $session->rooms()->where('name', 'Raum A')->sole();
    $read = route('admin.matura.rooms', $session);
    $edit = route('admin.matura.update_room', [$session, $room]);
    $create = route('admin.matura.store_room', $session);
    $studentIds = $room->students()->orderBy('id')->pluck('id')->all();
    $preset = collect($this->actingAs($owner)->getJson($read)->assertOk()->json('room_catalog'))
        ->firstWhere('name', 'Raum A');
    $other = app(MaturaSetupService::class)->save($owner, [
        'name' => 'Nachtermin', 'exam_date' => '2027-05-04', 'schoolyear_id' => $year->id,
    ]);
    $otherRoom = $this->patchJson(route('admin.matura.update_room_selection', $other), [
        'added_preset_ids' => [$preset['id']], 'removed_room_ids' => [],
    ])->assertOk()->json('rooms.0.id');

    $this->patchJson($edit, ['name' => 'EDV 1', 'capacity' => 14])->assertOk()
        ->assertJsonPath('room.id', $room->id)
        ->assertJsonFragment(['id' => $preset['id'], 'name' => 'EDV 1', 'capacity' => 14]);
    $this->patchJson($edit, ['name' => 'EDV1'])->assertOk()
        ->assertJsonPath('room.id', $room->id)->assertJsonPath('room.capacity', 14);
    $this->postJson($create, ['name' => 'edv  1'])->assertUnprocessable();
    $this->postJson($create, ['name' => 'EDV 2', 'capacity' => 24])->assertCreated();
    $this->patchJson($edit, ['name' => 'edv2', 'capacity' => 40])->assertUnprocessable();

    $this->getJson($read)->assertOk()->assertJsonCount(3, 'rooms')->assertJsonCount(3, 'room_catalog')
        ->assertJsonPath('rooms.0.id', $room->id)->assertJsonPath('rooms.0.name', 'EDV1')
        ->assertJsonPath('rooms.0.capacity', 14)->assertJsonPath('rooms.0.students_count', 2)
        ->assertJsonFragment(['id' => $preset['id'], 'name' => 'EDV1', 'capacity' => 14]);
    expect($room->students()->orderBy('id')->pluck('id')->all())->toBe($studentIds);
    $this->assertDatabaseHas('matura_rooms', ['id' => $otherRoom, 'matura_session_id' => $other->id, 'name' => 'Raum A']);
});

test('reuses saved rooms across terms and school years with term-specific assignments', function () {
    [$owner, $source, $year] = maturaFixture(active: false);
    SchoolTool::query()->where('school_id', $owner->school_id)->firstOrFail()
        ->update(['version_four_features' => ['admin_design' => true]]);
    $nextYear = Schoolyear::factory()->create(['school_id' => $owner->school_id]);
    $sameYearTerm = app(MaturaSetupService::class)->save($owner, [
        'name' => 'Nachtermin', 'schoolyear_id' => $year->id, 'exam_date' => '2027-02-20',
    ]);
    $nextYearTerm = app(MaturaSetupService::class)->save($owner, [
        'name' => 'Haupttermin', 'schoolyear_id' => $nextYear->id, 'exam_date' => '2027-10-04',
    ]);
    $this->actingAs($owner)->postJson(route('admin.matura.store_room', $source), ['name' => 'Computerraum', 'capacity' => 24])
        ->assertCreated()->assertJsonPath('room.capacity', 24);
    $catalog = $this->getJson(route('admin.matura.rooms', $nextYearTerm))->assertOk()->assertJsonCount(0, 'rooms')
        ->json('room_catalog');
    $preset = collect($catalog)->firstWhere('name', 'Computerraum');
    expect($preset['capacity'])->toBe(24);
    $this->getJson(route('admin.matura.room_catalog'))->assertOk()
        ->assertJsonPath('rooms.0', $preset + ['desk_layout_preview' => null]);

    $copy = ['added_preset_ids' => [$preset['id']], 'removed_room_ids' => []];
    $this->patchJson(route('admin.matura.update_room_selection', $sameYearTerm), $copy)->assertOk()
        ->assertJsonPath('rooms.0.name', 'Computerraum')->assertJsonPath('rooms.0.students_count', 0);
    $selection = route('admin.matura.update_room_selection', $nextYearTerm);
    $roomId = $this->patchJson($selection, $copy)->assertOk()->assertJsonPath('rooms.0.name', 'Computerraum')
        ->assertJsonPath('rooms.0.capacity', 24)->assertJsonPath('rooms.0.students_count', 0)->json('rooms.0.id');
    $this->patchJson($selection, $copy)->assertOk()->assertJsonPath('rooms.0.id', $roomId)->assertJsonCount(1, 'rooms');

    $otherPreset = collect($catalog)->firstWhere('name', 'Raum A');
    $this->patchJson($selection, ['added_preset_ids' => [$otherPreset['id']], 'removed_room_ids' => [$roomId]])
        ->assertOk()->assertJsonPath('rooms.0.name', 'Raum A')->assertJsonCount(1, 'rooms');
    $this->getJson(route('admin.matura.rooms', $nextYearTerm))->assertOk()->assertJsonCount(1, 'rooms')
        ->assertJsonFragment($preset);
    $this->patchJson($selection, $copy)->assertOk()->assertJsonCount(2, 'rooms');
    $this->getJson(route('admin.matura.index', ['schoolyear_id' => $nextYear->id]))->assertOk()
        ->assertJsonPath('sessions.0.room_names', ['Computerraum', 'Raum A']);
    $this->assertDatabaseHas('matura_rooms', ['matura_session_id' => $source->id, 'name' => 'Computerraum', 'capacity' => 24]);

    $occupied = $source->rooms()->where('name', 'Raum A')->sole();
    $this->patchJson(route('admin.matura.update_room_selection', $source), ['added_preset_ids' => [], 'removed_room_ids' => [$occupied->id]])
        ->assertConflict();
    expect($occupied->students()->count())->toBe(2);
    $this->deleteJson(route('admin.matura.delete_room_preset', [$source, $otherPreset['id']]))->assertConflict();
    $this->assertModelExists($occupied);

    [$otherOwner, $otherTerm] = maturaFixture(active: false);
    $this->actingAs($otherOwner)->getJson(route('admin.matura.rooms', $otherTerm))->assertOk()
        ->assertJsonMissing(['name' => 'Computerraum']);
    $this->getJson(route('admin.matura.room_catalog', ['school_id' => $owner->school_id]))->assertOk()
        ->assertJsonCount(2, 'rooms')->assertJsonMissing(['name' => 'Computerraum']);
    $this->patchJson(route('admin.matura.update_room_selection', $otherTerm), $copy)->assertUnprocessable();
    $this->deleteJson(route('admin.matura.delete_room_preset', [$otherTerm, $preset['id']]))->assertNotFound();

    $this->actingAs($owner)->deleteJson(route('admin.matura.delete_room_preset', [$source, $preset['id']]))
        ->assertOk()->assertJsonMissing(['name' => 'Computerraum']);
    $this->assertDatabaseMissing('matura_room_presets', ['id' => $preset['id']]);
    $this->assertDatabaseMissing('matura_rooms', ['matura_session_id' => $sameYearTerm->id, 'name' => 'Computerraum']);
    $this->assertDatabaseMissing('matura_rooms', ['matura_session_id' => $nextYearTerm->id, 'name' => 'Computerraum']);
});

test('manages the school room catalog separately from term selections', function () {
    [$owner, $term, $year] = maturaFixture(active: false);
    SchoolTool::query()->where('school_id', $owner->school_id)->firstOrFail()
        ->update(['version_four_features' => ['admin_design' => true]]);
    $currentRoom = $term->rooms()->where('name', 'Raum A')->sole();
    $create = route('admin.matura.store_catalog_room');
    $reader = route('admin.matura.room_catalog');
    $this->actingAs($owner)->getJson($reader)->assertOk()->assertJsonPath('can_manage', true);
    $preset = $this->postJson($create, ['name' => 'EDV 12', 'capacity' => 14])->assertCreated()
        ->assertJsonPath('room.capacity', 14)->json('room.id');
    $this->assertDatabaseMissing('matura_rooms', ['matura_session_id' => $term->id, 'name' => 'EDV 12']);
    $this->postJson($create, ['name' => 'edv12'])->assertUnprocessable();
    $change = route('admin.matura.update_catalog_room', $preset);
    $delete = route('admin.matura.delete_catalog_room', $preset);

    $otherTerm = app(MaturaSetupService::class)->save($owner, [
        'name' => 'Vorjahrestermin', 'schoolyear_id' => $year->id, 'exam_date' => '2025-11-14',
    ]);
    $selection = ['added_preset_ids' => [$preset], 'removed_room_ids' => []];
    $this->patchJson(route('admin.matura.update_room_selection', $term), $selection)->assertOk();
    $this->patchJson(route('admin.matura.update_room_selection', $otherTerm), $selection)->assertOk();
    $selected = $term->rooms()->where('name', 'EDV 12')->sole();
    $currentRoom->students()->update(['matura_room_id' => $selected->id]);
    $otherTerm->update(['status' => 'active']);

    $this->patchJson($change, ['name' => 'EDV 13', 'capacity' => 1])->assertUnprocessable();
    expect($selected->refresh()->name)->toBe('EDV 12');
    $this->patchJson($change, ['name' => 'EDV 13', 'capacity' => 20])->assertOk()
        ->assertJsonPath('room.id', $preset)->assertJsonPath('room.name', 'EDV 13')->assertJsonPath('room.capacity', 20);
    expect($selected->refresh()->name)->toBe('EDV 13');
    expect($selected->capacity)->toBe(20);
    expect($selected->students()->count())->toBe(2);
    $this->assertDatabaseHas('matura_rooms', ['matura_session_id' => $otherTerm->id, 'name' => 'EDV 12', 'capacity' => 14]);
    $this->deleteJson($delete)->assertConflict();

    $teacher = User::factory()->create(['school_id' => $owner->school_id, 'schoolyear_id' => $year->id, 'is_active' => true]);
    $teacher->assignRole('teacher');
    $this->actingAs($teacher)->getJson($reader)->assertOk()->assertJsonPath('can_manage', false);
    $this->postJson($create, ['name' => 'EDV 14'])->assertForbidden();
    $this->patchJson($change, ['name' => 'EDV 14'])->assertForbidden();
    $this->deleteJson($delete)->assertForbidden();
    [$outsider] = maturaFixture(active: false);
    $this->actingAs($outsider)->patchJson($change, ['name' => 'EDV 14'])->assertNotFound();

    $selected->students()->update(['matura_room_id' => $currentRoom->id]);
    $this->actingAs($owner)->deleteJson($delete)->assertNoContent();
    $this->assertDatabaseMissing('matura_room_presets', ['id' => $preset]);
    $this->assertModelMissing($selected);
    $this->assertDatabaseHas('matura_rooms', ['matura_session_id' => $otherTerm->id, 'name' => 'EDV 12']);
});

test('stores a room desk layout and usable seats within the official capacity', function () {
    [$owner, $term, $year] = maturaFixture(active: false);
    SchoolTool::query()->where('school_id', $owner->school_id)->firstOrFail()
        ->update(['version_four_features' => ['admin_design' => true]]);
    $room = $this->actingAs($owner)->postJson(route('admin.matura.store_catalog_room'), ['name' => 'Tischplanraum', 'capacity' => 2])
        ->assertCreated()->json('room');
    $url = route('admin.matura.catalog_desk_layout', $room['id']);
    $read = $this->getJson($url)->assertOk()->assertJsonPath('capacity', 2)
        ->assertJsonPath('layout', ['columns' => 10, 'rows' => 8, 'desks' => []]);
    $version = $read->json('revision');
    $layout = ['columns' => 10, 'rows' => 8, 'desks' => [
        ['column' => 0, 'row' => 0, 'seats' => 2, 'orientation' => 'horizontal', 'usable_seats' => [2]],
        ['column' => 3, 'row' => 0, 'seats' => 1, 'orientation' => 'horizontal', 'usable_seats' => [1]],
        ['column' => 3, 'row' => 2, 'seats' => 2, 'orientation' => 'vertical'],
    ]];
    $saved = $this->putJson($url, ['revision' => $version, 'layout' => $layout])->assertOk()->assertJsonPath('layout', $layout);
    $this->getJson($url)->assertOk()->assertJsonPath('layout', $layout);
    $this->putJson($url, ['revision' => $version, 'layout' => $layout])->assertOk()->assertJsonPath('revision', $saved->json('revision'));
    $this->patchJson(route('admin.matura.update_catalog_room', $room['id']), ['name' => 'Tischplanraum', 'capacity' => 1])
        ->assertUnprocessable()->assertJsonValidationErrors('capacity');
    $this->assertDatabaseHas('matura_room_presets', ['id' => $room['id'], 'name' => 'Tischplanraum', 'capacity' => 2]);

    $tooMany = $layout;
    $tooMany['desks'][2]['usable_seats'] = [1];
    $this->putJson($url, ['revision' => $saved->json('revision'), 'layout' => $tooMany])
        ->assertUnprocessable()->assertJsonValidationErrors('capacity');
    $notOnDesk = $layout;
    $notOnDesk['desks'][1]['usable_seats'] = [2];
    $this->putJson($url, ['revision' => $saved->json('revision'), 'layout' => $notOnDesk])
        ->assertUnprocessable()->assertJsonValidationErrors('layout.desks');

    $overlap = $layout;
    $overlap['desks'][1]['column'] = 1;
    $this->putJson($url, ['revision' => $saved->json('revision'), 'layout' => $overlap])
        ->assertUnprocessable()->assertJsonValidationErrors('layout.desks');
    $outside = $layout;
    $outside['desks'][2]['row'] = 7;
    $this->putJson($url, ['revision' => $saved->json('revision'), 'layout' => $outside])
        ->assertUnprocessable()->assertJsonValidationErrors('layout.desks');
    $empty = ['columns' => 10, 'rows' => 8, 'desks' => []];
    $this->putJson($url, ['revision' => $version, 'layout' => $empty])->assertConflict();
    $this->getJson($url)->assertOk()->assertJsonPath('layout', $layout);
    $this->putJson($url, ['revision' => $saved->json('revision'), 'layout' => $empty])->assertOk()->assertJsonPath('layout', $empty);

    $teacher = User::factory()->create(['school_id' => $owner->school_id, 'schoolyear_id' => $year->id, 'is_active' => true]);
    $teacher->assignRole('teacher');
    $this->actingAs($teacher)->getJson($url)->assertForbidden();
    $this->putJson($url, ['revision' => $version, 'layout' => $empty])->assertForbidden();
    [$outsider] = maturaFixture(active: false);
    $this->actingAs($outsider)->getJson($url)->assertNotFound();
    $this->putJson($url, ['revision' => $version, 'layout' => $empty])->assertNotFound();
});

test('exposes only the saved desk layout preview to authorized V4 room catalog managers', function (): void {
    [$owner, $term, $year] = maturaFixture(active: false);
    $module = SchoolTool::query()->where('school_id', $owner->school_id)->firstOrFail();
    $module->update(['version_four_features' => ['admin_design' => true]]);
    $catalog = route('admin.matura.room_catalog');
    $create = route('admin.matura.store_catalog_room');
    $room = $this->actingAs($owner)->postJson($create, ['name' => 'A Test', 'capacity' => 3])
        ->assertCreated()->assertJsonPath('room.desk_layout_preview', null)->json('room');
    $layoutUrl = route('admin.matura.catalog_desk_layout', $room['id']);
    $edit = route('admin.matura.update_catalog_room', $room['id']);
    $this->getJson($catalog)->assertOk()->assertJsonPath('rooms.0.desk_layout_preview', null);
    $revision = $this->getJson($layoutUrl)->assertOk()->json('revision');
    $layout = ['columns' => 8, 'rows' => 5, 'desks' => [
        ['column' => 2, 'row' => 1, 'seats' => 2, 'orientation' => 'vertical', 'usable_seats' => [2]],
        ['column' => 4, 'row' => 0, 'seats' => 2, 'orientation' => 'horizontal', 'usable_seats' => [1]],
    ]];
    $preview = ['columns' => 8, 'rows' => 5, 'tables' => [
        ['column' => 2, 'row' => 1, 'width' => 1, 'height' => 2, 'usable_seats' => [2]],
        ['column' => 4, 'row' => 0, 'width' => 2, 'height' => 1, 'usable_seats' => [1]],
    ], 'status' => 'started'];
    $saved = $this->putJson($layoutUrl, ['revision' => $revision, 'layout' => $layout])->assertOk()
        ->assertJsonPath('desk_layout_preview', $preview);
    $this->getJson($catalog)->assertOk()->assertJsonPath('rooms.0.desk_layout_preview', $preview)
        ->assertJsonMissingPath('rooms.0.desk_layout');

    $this->patchJson($edit, ['name' => 'A Test', 'capacity' => 2])->assertOk()
        ->assertJsonPath('room.desk_layout_preview.status', 'complete');
    $this->getJson($catalog)->assertOk()->assertJsonPath('rooms.0.desk_layout_preview.status', 'complete');
    $this->patchJson($edit, ['name' => 'A Test', 'capacity' => 4])->assertOk()
        ->assertJsonPath('room.desk_layout_preview.status', 'started');
    $this->patchJson($edit, ['name' => 'A Test', 'capacity' => null])->assertOk()
        ->assertJsonPath('room.desk_layout_preview.status', 'started');

    $otherLayout = ['columns' => 4, 'rows' => 6, 'desks' => [
        ['column' => 0, 'row' => 4, 'seats' => 1, 'orientation' => 'horizontal'],
        ['column' => 1, 'row' => 4, 'seats' => 1, 'orientation' => 'horizontal'],
        ['column' => 2, 'row' => 4, 'seats' => 2, 'orientation' => 'horizontal'],
    ]];
    $this->putJson($layoutUrl, ['revision' => $saved->json('revision'), 'layout' => $otherLayout])->assertOk();
    $this->getJson($catalog)->assertOk()->assertJsonPath('rooms.0.desk_layout_preview', [
        'columns' => 4, 'rows' => 6, 'tables' => [
            ['column' => 0, 'row' => 4, 'width' => 1, 'height' => 1, 'usable_seats' => []],
            ['column' => 1, 'row' => 4, 'width' => 1, 'height' => 1, 'usable_seats' => []],
            ['column' => 2, 'row' => 4, 'width' => 2, 'height' => 1, 'usable_seats' => []],
        ], 'status' => 'started',
    ]);
    $this->getJson(route('admin.matura.rooms', $term))->assertOk()->assertJsonMissingPath('room_catalog.0.desk_layout_preview');

    $teacher = User::factory()->create(['school_id' => $owner->school_id, 'schoolyear_id' => $year->id, 'is_active' => true]);
    $teacher->assignRole('teacher');
    $this->actingAs($teacher)->getJson($catalog)->assertOk()->assertJsonPath('can_manage', false)
        ->assertJsonMissingPath('rooms.0.desk_layout_preview');

    $module->update(['version_four_features' => ['admin_design' => false]]);
    $this->actingAs($owner)->getJson($catalog)->assertOk()->assertJsonPath('can_manage', true)
        ->assertJsonMissingPath('rooms.0.capacity')->assertJsonMissingPath('rooms.0.desk_layout_preview');
});

test('rejects duplicate room names and room edits outside the authorized matura', function () {
    [$owner, $session, $year] = maturaFixture(active: false);
    [$foreignOwner] = maturaFixture();
    $other = app(MaturaSetupService::class)->save($owner, [
        'name' => 'Mathematik', 'exam_date' => '2027-05-04', 'schoolyear_id' => $year->id,
        'rooms' => [['name' => 'Raum A', 'student_ids' => [], 'manual_students' => []]],
    ]);
    $room = $session->rooms()->where('name', 'Raum A')->sole();
    $otherRoom = $other->rooms()->sole();
    $read = route('admin.matura.rooms', $session);
    $add = route('admin.matura.store_room', $session);
    $rename = route('admin.matura.update_room', [$session, $room]);
    $this->actingAs($foreignOwner)->getJson($read)->assertNotFound();
    $this->postJson($add, ['name' => 'Raum X'])->assertNotFound();
    $this->patchJson($rename, ['name' => 'Raum X'])->assertNotFound();

    $colleague = User::factory()->create(['school_id' => $owner->school_id, 'is_active' => true]);
    $colleague->assignRole('teacher');
    $this->actingAs($colleague)->getJson($read)->assertForbidden();
    $this->postJson($add, ['name' => 'Raum X'])->assertForbidden();
    $this->patchJson($rename, ['name' => 'Raum X'])->assertForbidden();

    $this->actingAs($owner)->patchJson(route('admin.matura.update_room', [$session, $otherRoom]), ['name' => 'Raum X'])->assertNotFound();
    $this->postJson($add, ['name' => 'raum a'])->assertUnprocessable()
        ->assertJsonPath('message', 'Dieser Raumname ist in dieser Matura bereits vergeben.');
    $this->patchJson($rename, ['name' => 'Raum B'])->assertUnprocessable();
    $this->assertDatabaseHas('matura_rooms', ['id' => $room->id, 'name' => 'Raum A']);
    $this->assertDatabaseHas('matura_rooms', ['id' => $otherRoom->id, 'name' => 'Raum A']);
    expect($session->rooms()->count())->toBe(2);
});

test('capacity reserves every released place including zero waiting places', function (int $places) {
    [$owner, $session] = maturaFixture($places);
    $this->actingAs($owner);
    $visits = [];
    for ($index = 0; $index < 3; $index++) {
        $visits[] = maturaRequest($this, $session, $index);
    }
    for ($index = 0; $index <= $places; $index++) {
        maturaAction($this, $session, 'approve', $visits[$index])->assertOk();
    }
    maturaAction($this, $session, 'approve', $visits[$places + 1])->assertConflict();
    expect($session->visits()->where('status', 'approved')->count())->toBe($places + 1);
})->with([0, 1]);

test('selected classes survive saving and reopening without requiring room assignments', function () {
    [$owner, , $year] = maturaFixture(active: false);
    Import116::factory()->forSchool(School::findOrFail($owner->school_id))->importedBy($owner)
        ->create(['schoolyear_id' => $year->id, 'class' => '8A']);
    Import116::factory()->forSchool(School::findOrFail($owner->school_id))->importedBy($owner)
        ->create(['schoolyear_id' => $year->id, 'class' => '8B']);
    $payload = ['name' => 'Deutsch', 'exam_date' => '2027-05-04', 'schoolyear_id' => $year->id,
        'waiting_places' => 1, 'toilet_places' => 2, 'selected_classes' => ['8A', '8B'],
        'rooms' => [['name' => 'A', 'student_ids' => [], 'manual_students' => [['name' => 'Gast Eins']]]]];

    $id = $this->actingAs($owner)->postJson(route('admin.matura.store'), $payload)->assertCreated()->json('id');
    $this->getJson(route('admin.matura.show', $id))->assertJsonPath('session.selected_classes', ['8A', '8B'])
        ->assertJsonPath('session.toilet_places', 2)->assertJsonPath('capacity', 3);
    unset($payload['selected_classes'], $payload['toilet_places']);
    $payload['name'] = 'Deutsch geändert';
    $this->putJson(route('admin.matura.update', $id), $payload)->assertOk();
    $this->putJson(route('admin.matura.lifecycle', $id), ['status' => 'active', 'waiting_places' => 1])->assertOk()
        ->assertJsonPath('session.selected_classes', ['8A', '8B'])->assertJsonPath('session.toilet_places', 2);
    $payload['selected_classes'] = ['Fremde Klasse'];
    $this->postJson(route('admin.matura.store'), $payload)->assertUnprocessable();
    $this->assertDatabaseHas('matura_sessions', ['id' => $id, 'name' => 'Deutsch geändert']);
});

test('multiple toilet places enforce the configured limit and preserve arrival order', function () {
    [$owner, $session] = maturaFixture(1);
    $this->actingAs($owner)->putJson(route('admin.matura.lifecycle', $session), [
        'status' => 'active', 'waiting_places' => 1, 'toilet_places' => 2,
    ])->assertOk()->assertJsonPath('capacity', 3);
    $visits = [];
    foreach ([0, 1, 2] as $index) {
        $visit = maturaRequest($this, $session, $index);
        maturaAction($this, $session, 'approve', $visit)->assertOk();
        maturaAction($this, $session, 'depart', $visit)->assertOk();
        maturaAction($this, $session, 'arrive', $visit)->assertOk();
        $visits[] = $visit;
    }

    maturaAction($this, $session, 'enter', $visits[1])->assertConflict();
    maturaAction($this, $session, 'enter', $visits[0])->assertOk();
    maturaAction($this, $session, 'enter', $visits[1])->assertOk();
    maturaAction($this, $session, 'enter', $visits[2])->assertConflict();
    $this->putJson(route('admin.matura.lifecycle', $session), [
        'status' => 'active', 'waiting_places' => 3, 'toilet_places' => 1,
    ])->assertConflict();
    expect($session->setupConfiguration()['toilet_places'])->toBe(2);
    maturaAction($this, $session, 'exit', $visits[0])->assertOk();
    maturaAction($this, $session, 'enter', $visits[2])->assertOk();
    expect($session->visits()->where('status', 'toilet')->count())->toBe(2);
});

test('requests and transitions are idempotent and reject duplicate or stale actions', function () {
    [$owner, $session] = maturaFixture();
    $this->actingAs($owner);
    $payload = ['action' => 'request', 'operation_key' => (string) Str::uuid(), 'student_id' => $session->students()->first()->id];
    $this->postJson(route('admin.matura.action', $session), $payload)->assertOk();
    $this->postJson(route('admin.matura.action', $session), $payload)->assertOk();
    expect($session->visits()->count())->toBe(1);
    $payload['operation_key'] = (string) Str::uuid();
    $this->postJson(route('admin.matura.action', $session), $payload)->assertConflict();
    $visit = $session->visits()->first();
    maturaAction($this, $session, 'enter', $visit)->assertConflict();
    $transition = ['action' => 'approve', 'operation_key' => (string) Str::uuid(), 'visit_id' => $visit->id, 'expected_status' => 'requested'];
    $this->postJson(route('admin.matura.action', $session), $transition)->assertOk();
    $this->postJson(route('admin.matura.action', $session), $transition)->assertOk();
    maturaAction($this, $session, 'depart', $visit, ['expected_status' => 'requested'])->assertConflict();
    expect($session->events()->where('action', 'approve')->count())->toBe(1);
});

test('actual toilet entry and exit remain separate from requests and return durations', function () {
    [$owner, $session] = maturaFixture();
    $this->actingAs($owner);
    $this->travelTo(now()->setDate(2026, 10, 4)->setTime(9, 0));
    $visit = maturaRequest($this, $session);
    $this->travel(1)->minutes();
    maturaAction($this, $session, 'approve', $visit)->assertOk();
    $this->travel(1)->minutes();
    maturaAction($this, $session, 'depart', $visit)->assertOk();
    $this->travel(1)->minutes();
    maturaAction($this, $session, 'arrive', $visit)->assertOk();
    $this->travel(1)->minutes();
    maturaAction($this, $session, 'enter', $visit)->assertOk();
    $this->getJson(route('admin.matura.report', $session))->assertJsonPath('summary.actual_visits', 1)->assertJsonPath('rows.0.toilet_seconds', null)->assertJsonPath('rows.0.absence_seconds', null);
    $this->travel(3)->minutes();
    maturaAction($this, $session, 'exit', $visit)->assertOk();
    $this->travel(1)->minutes();
    maturaAction($this, $session, 'return', $visit)->assertOk();
    $this->getJson(route('admin.matura.report', $session))
        ->assertJsonPath('rows.0.toilet_seconds', 180)->assertJsonPath('rows.0.absence_seconds', 360)
        ->assertJsonPath('rows.0.room_wait_seconds', 120)->assertJsonPath('rows.0.station_wait_seconds', 60)
        ->assertJsonPath('summary.open', 0);
    $this->travelBack();
});

test('toilet remains single occupancy and returning students no longer reserve a place', function () {
    [$owner, $session] = maturaFixture(1);
    $this->actingAs($owner);
    $first = maturaRequest($this, $session);
    $second = maturaRequest($this, $session, 1);
    foreach ([$first, $second] as $visit) {
        foreach (['approve', 'depart', 'arrive'] as $action) {
            maturaAction($this, $session, $action, $visit)->assertOk();
        }
    }
    maturaAction($this, $session, 'enter', $first)->assertOk();
    maturaAction($this, $session, 'enter', $second)->assertConflict();
    maturaAction($this, $session, 'exit', $first)->assertOk()->assertJsonPath('reserved', 1);
    maturaAction($this, $session, 'enter', $second)->assertOk();
});

test('cancellation and corrections retain an audit trail without inventing toilet times', function () {
    [$owner, $session] = maturaFixture();
    $this->actingAs($owner);
    $visit = maturaRequest($this, $session);
    maturaAction($this, $session, 'cancel', $visit)->assertUnprocessable();
    maturaAction($this, $session, 'cancel', $visit, ['reason' => 'Versehentlich angemeldet'])->assertOk();
    $visit = maturaRequest($this, $session);
    foreach (['approve', 'depart'] as $action) {
        maturaAction($this, $session, $action, $visit)->assertOk();
    }
    maturaAction($this, $session, 'cancel', $visit, ['reason' => 'Falscher Schritt'])->assertConflict();
    maturaAction($this, $session, 'return_without_toilet', $visit, ['reason' => 'Nicht mehr notwendig'])->assertOk();
    $this->getJson(route('admin.matura.report', $session))->assertJsonPath('summary.actual_visits', 0)->assertJsonPath('rows.1.entered_at', null);
    maturaAction($this, $session, 'void', $visit, ['reason' => 'Falscher Schüler erfasst'])->assertOk();
    $this->assertDatabaseHas('matura_events', ['action' => 'void', 'matura_visit_id' => $visit->id]);
    $this->getJson(route('admin.matura.report', $session))->assertJsonPath('rows.1.absence_seconds', null);
});

test('guest access is limited to its station, must be claimed and is revoked immediately', function () {
    [$owner, $session] = maturaFixture();
    $room = $session->rooms()->first();
    $foreignVisit = maturaRequest($this->actingAs($owner), $session, 2);
    $result = $this->actingAs($owner)->postJson(route('admin.matura.invite', $session), ['room_id' => $room->id, 'name' => 'Gast Aufsicht', 'hours' => 4])->assertCreated();
    $token = explode('#', $result->json('url'))[1];
    expect($session->accesses()->first()->token_hash)->not->toBe($token);
    auth()->forgetGuards();
    $this->postJson(route('matura.login'), ['token' => $token])->assertOk()
        ->assertJsonCount(0, 'students')->assertJsonPath('actor.manager', false)
        ->assertJsonPath('visits', [])->assertJsonPath('requested_count', 1)
        ->assertJsonPath('next_request_room_id', $foreignVisit->matura_room_id);
    $payload = ['action' => 'request', 'operation_key' => (string) Str::uuid(), 'student_id' => $session->students()->first()->id];
    $this->postJson(route('matura.action'), $payload)->assertConflict();
    $this->postJson(route('matura.action'), ['action' => 'claim', 'operation_key' => (string) Str::uuid()])->assertOk()
        ->assertJsonCount(2, 'students')->assertJsonMissingPath('students.0.import116_id');
    $this->postJson(route('matura.action'), $payload)->assertOk();
    $payload['student_id'] = $session->students()->latest('id')->first()->id;
    $payload['operation_key'] = (string) Str::uuid();
    $this->postJson(route('matura.action'), $payload)->assertForbidden();
    $this->getJson(route('admin.matura.index'))->assertUnauthorized();
    $this->actingAs($owner)->deleteJson(route('admin.matura.revoke', [$session, $result->json('access.id')]))->assertOk();
    auth()->forgetGuards();
    $this->getJson(route('matura.state'))->assertForbidden();
});

test('assigned teachers can claim their station but cannot manage or view reports', function () {
    [$owner, $session] = maturaFixture();
    $teacher = User::factory()->create(['school_id' => $owner->school_id, 'is_active' => true]);
    $teacher->assignRole('teacher');
    $this->actingAs($owner)->postJson(route('admin.matura.invite', $session), ['user_id' => $teacher->id, 'room_id' => null, 'hours' => 4])->assertCreated()->assertJsonPath('url', null);
    $this->actingAs($teacher)->getJson(route('admin.matura.show', $session))->assertOk()->assertJsonPath('actor.manager', false);
    maturaAction($this, $session, 'claim')->assertOk()->assertJsonPath('actor.owns_station', true);
    $this->getJson(route('admin.matura.report', $session))->assertForbidden();
    $this->putJson(route('admin.matura.lifecycle', $session), ['status' => 'closed', 'waiting_places' => 1])->assertForbidden();
});

test('supervisor handover invalidates the prior operator and rejects stale takeover', function () {
    [$owner, $session] = maturaFixture();
    $room = $session->rooms()->first();
    $first = app(MaturaSetupService::class)->invite($session, $owner, ['name' => 'Erste Aufsicht', 'room_id' => $room->id, 'hours' => 4]);
    $second = app(MaturaSetupService::class)->invite($session, $owner, ['name' => 'Zweite Aufsicht', 'room_id' => $room->id, 'hours' => 4]);
    $this->postJson(route('matura.login'), ['token' => $first['token']])->assertOk();
    $claimed = $this->postJson(route('matura.action'), ['action' => 'claim', 'operation_key' => (string) Str::uuid()])->assertOk();
    $this->postJson(route('matura.login'), ['token' => $second['token']])->assertOk();
    $this->postJson(route('matura.action'), ['action' => 'claim', 'operation_key' => (string) Str::uuid()])->assertConflict();
    $this->postJson(route('matura.action'), ['action' => 'claim', 'operation_key' => (string) Str::uuid(), 'previous_access_id' => $first['access']->id])->assertOk();
    $this->postJson(route('matura.login'), ['token' => $first['token']])->assertUnprocessable();
    carryAdminSessionCookie($this, $claimed);
    $this->getJson(route('matura.state'))->assertOk()->assertJsonPath('actor.owns_station', false);
    $this->postJson(route('matura.action'), ['action' => 'request', 'operation_key' => (string) Str::uuid(), 'student_id' => $session->students()->first()->id])->assertConflict();
});

test('expired tokens, foreign visits and unsafe capacity reduction are rejected', function () {
    [$owner, $session] = maturaFixture();
    $guest = app(MaturaSetupService::class)->invite($session, $owner, ['name' => 'Expired', 'hours' => 1]);
    $this->travel(2)->hours();
    $this->postJson(route('matura.login'), ['token' => $guest['token']])->assertUnprocessable();
    $this->travelBack();
    $this->actingAs($owner);
    foreach ([0, 1] as $index) {
        $visit = maturaRequest($this, $session, $index);
        maturaAction($this, $session, 'approve', $visit)->assertOk();
    }
    $this->putJson(route('admin.matura.lifecycle', $session), ['status' => 'active', 'waiting_places' => 0])->assertConflict();
    $this->putJson(route('admin.matura.lifecycle', $session), ['status' => 'closed', 'waiting_places' => 1])->assertConflict();
    [, $other] = maturaFixture();
    $foreign = $other->visits()->create(['matura_student_id' => $other->students()->first()->id, 'matura_room_id' => $other->rooms()->first()->id, 'request_key' => Str::uuid(), 'status' => 'requested', 'requested_at' => now()]);
    maturaAction($this, $session, 'approve', $foreign)->assertNotFound();
});

test('PDF renders real unicode pages and respects room and student filters', function () {
    [$owner, $session] = maturaFixture();
    $this->actingAs($owner);
    $first = maturaRequest($this, $session);
    maturaRequest($this, $session, 2);
    $url = route('admin.matura.report', $session).'?room_id='.$first->matura_room_id.'&student_id='.$first->matura_student_id;
    $this->getJson($url)->assertJsonCount(1, 'rows')->assertJsonPath('rows.0.student_name', 'Müller Änne');
    $report = app(MaturaReportService::class)->report($session, []);
    $html = view('pdfs.matura-report', $report)->render();
    expect($html)->toContain('Müller Änne', 'Europe/Vienna', 'Toilettengang');
    $response = $this->get(route('admin.matura.pdf', $session))->assertOk()->assertHeader('content-type', 'application/pdf');
    expect($response->getContent())->toStartWith('%PDF-');
});

test('a schoolyear with a matura cannot be removed through the schoolyear endpoint', function () {
    [$owner, $session, $year] = maturaFixture();
    Role::findOrCreate('admin', 'web');
    $owner->assignRole('admin');
    $year->update(['is_active' => false]);
    $owner->update(['schoolyear_id' => Schoolyear::factory()->create(['school_id' => $owner->school_id])->id]);
    $this->actingAs($owner);
    $preview = $this->postJson('/api/admin/schoolyears/delete-preview', [
        'school_id' => $owner->school_id, 'ids' => [$year->id],
    ])->assertOk()->assertJsonPath('years.0.blocked', 'Für dieses Schuljahr sind noch Daten gespeichert.');
    $this->deleteJson('/api/admin/schoolyears/'.$year->id, [
        'school_id' => $owner->school_id, 'preview' => $preview->json('preview'),
    ])->assertConflict();
    $this->assertModelExists($session);
    $this->assertModelExists($year);
});

test('teachers can retrieve only current course enrolments in the matura roster', function (): void {
    [$teacher, $session, $year] = maturaFixture(active: false, role: 'teacher');
    $attrs = ['school_id' => $teacher->school_id, 'schoolyear_id' => $year->id, 'class' => '8A'];
    $own = Import116::factory()->create(['first_name' => 'Eigene', 'last_name' => 'Zuordnung'] + $attrs);
    $other = Import116::factory()->create(['first_name' => 'Andere', 'last_name' => 'Zuordnung'] + $attrs);
    $course = TeachingCourse::factory()->create(['user_id' => $teacher->id, 'classes' => ['8A']] + array_diff_key($attrs, ['class' => true]));
    $course->teachingCourseStudents()->create(['import116_id' => $own->id]);
    $course->teachingCourseStudents()->create(['import116_id' => $other->id, 'canceled_at' => now()]);

    $this->actingAs($teacher)->getJson(route('admin.matura.roster', ['schoolyear_id' => $year->id]))
        ->assertOk()->assertJsonCount(1, 'students')->assertJsonPath('students.0.id', $own->id);

    $url = route('admin.matura.additional_student_options', ['matura' => $session, 'query' => 'Zuordnung']);
    $this->getJson($url)->assertOk()->assertJsonCount(1)->assertJsonPath('0.id', $own->id);
    $this->getJson(route('admin.matura.classes', $session))->assertOk()
        ->assertJsonPath('can_manage_additional_roster', false)->assertJsonPath('additional_classes', []);
    $this->postJson(route('admin.matura.add_additional_class', $session), ['name' => 'Neue Klasse'])->assertForbidden();
});
