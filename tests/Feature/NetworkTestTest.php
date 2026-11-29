<?php

use App\Models\NetworkTestAttempt;
use App\Models\NetworkTestQuestion;
use App\Models\School;
use App\Models\SchoolTool;
use App\Models\Schoolyear;
use App\Models\TeachingCourse;
use App\Models\User;
use App\Services\NetworkTestService;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Spatie\Permission\Models\Role;

require_once dirname(__DIR__).'/Support/MultipleChoiceTestDatabase.php';
requireMultipleChoiceTestDatabase();
uses(RefreshDatabase::class);

beforeEach(function (): void {
    $this->travelTo(CarbonImmutable::parse('2026-11-30 09:00:00', 'Europe/Vienna'));
    $school = School::factory()->create();
    $year = Schoolyear::factory()->create(['school_id' => $school->id]);
    SchoolTool::factory()->create([
        'school_id' => $school->id, 'active_schoolyear_id' => $year->id,
        'teaching_visible_admin' => true, 'teaching_visible_user' => true,
    ]);
    grantSchoolToolLicenceForTests($school, 'Lehrertool');
    foreach (['teacher', 'student'] as $role) {
        Role::findOrCreate($role, 'web');
    }

    $attributes = ['school_id' => $school->id, 'schoolyear_id' => $year->id, 'is_active' => true];
    $this->teacher = User::factory()->create($attributes)->assignRole('teacher');
    $this->otherTeacher = User::factory()->create($attributes)->assignRole('teacher');
    $this->student = User::factory()->create($attributes)->assignRole('student');
    $this->classmate = User::factory()->create($attributes)->assignRole('student');
    $this->outsider = User::factory()->create($attributes)->assignRole('student');
    $this->course = TeachingCourse::factory()->forSchool($school)->forSchoolyear($year)->forTeacher($this->teacher)->create();
    $this->foreignCourse = TeachingCourse::factory()->forSchool($school)->forSchoolyear($year)->forTeacher($this->otherTeacher)->create();
    $this->course->teachingCourseStudents()->create(['user_id' => $this->student->id]);
    $this->course->teachingCourseStudents()->create(['user_id' => $this->classmate->id]);
    $this->foreignCourse->teachingCourseStudents()->create(['user_id' => $this->student->id]);

    foreach (['Was ist LAN?', 'Was ist WLAN?', 'Was ist ein Standardgateway?'] as $question) {
        NetworkTestQuestion::query()->create(['school_id' => $school->id, 'user_id' => $this->teacher->id,
            'question' => $question, 'answer' => 'Interne Musterlösung']);
    }
    NetworkTestQuestion::query()->create(['school_id' => $school->id, 'user_id' => $this->otherTeacher->id,
        'question' => 'Fremde Frage', 'answer' => 'Fremde Musterlösung']);

    $this->createUrl = route('admin.teaching-tools.network-tests.store');
    $this->testInput = [
        'course_id' => $this->course->id, 'title' => 'Netzwerke im Büro', 'room_plan' => 1,
        'question_counts' => ['device' => 3, 'additional' => 2],
        'points' => ['build' => 12, 'device' => 6.5, 'additional' => 4],
        'start_mode' => 'manual', 'duration_minutes' => 25,
    ];
});

test('teachers see only their courses and can save separate question counts and points', function (): void {
    $this->actingAs($this->teacher, 'web')->getJson(route('admin.teaching-tools.network-tests.index'))
        ->assertOk()->assertJsonCount(1, 'courses')->assertJsonPath('courses.0.id', $this->course->id)
        ->assertJsonPath('room_plans.0.id', 1)->assertJsonPath('pool_sizes', ['device' => 5, 'additional' => 3]);

    $this->postJson($this->createUrl, array_replace($this->testInput, ['course_id' => $this->foreignCourse->id]))
        ->assertNotFound();
    $this->postJson($this->createUrl, array_replace($this->testInput, ['room_plan' => 987]))
        ->assertUnprocessable()->assertJsonValidationErrors('room_plan');
    $this->postJson($this->createUrl, array_replace($this->testInput, ['question_counts' => ['device' => 6, 'additional' => 4]]))
        ->assertUnprocessable()->assertJsonValidationErrors(['question_counts.device', 'question_counts.additional']);
    $response = $this->postJson($this->createUrl, $this->testInput)->assertCreated()
        ->assertJsonPath('status', 'waiting')->assertJsonPath('starts_at', null)->assertJsonMissingPath('question_pools')
        ->assertJsonPath('question_counts', $this->testInput['question_counts'])->assertJsonPath('points', $this->testInput['points']);
    Auth::forgetGuards();
    $this->actingAs($this->otherTeacher, 'web')
        ->postJson(route('admin.teaching-tools.network-tests.start', $response->json('id')))->assertNotFound();
});

test('a common manual start is idempotent and each enrolled student keeps one private selection', function (): void {
    $test = $this->actingAs($this->teacher, 'web')->postJson($this->createUrl, $this->testInput)->assertCreated()->json('id');
    $startUrl = route('admin.teaching-tools.network-tests.start', $test);
    $parameters = ['courseId' => $this->course->id, 'networkTest' => $test];
    $openUrl = route('student.network-tests.open', $parameters);
    $this->actingAs($this->student, 'web')->postJson($openUrl)->assertConflict();
    $this->assertDatabaseCount('network_test_attempts', 0);

    $this->actingAs($this->teacher, 'web')->postJson($startUrl)->assertOk()
        ->assertJsonPath('starts_at', '2026-11-30T09:00:00+01:00')->assertJsonPath('ends_at', '2026-11-30T09:25:00+01:00');
    $this->travel(7)->minutes();
    $this->postJson($startUrl)->assertOk()
        ->assertJsonPath('starts_at', '2026-11-30T09:00:00+01:00')->assertJsonPath('ends_at', '2026-11-30T09:25:00+01:00');

    $this->actingAs($this->outsider, 'web')->postJson($openUrl)->assertForbidden();
    $this->actingAs($this->student, 'web')->postJson(route('student.network-tests.open', ['courseId' => $this->foreignCourse->id, 'networkTest' => $test]))
        ->assertNotFound();
    $this->getJson(route('student.network-tests.index', $this->course->id))->assertOk()
        ->assertJsonPath('tests.0.status', 'running')->assertJsonMissingPath('tests.0.questions');
    $first = $this->postJson($openUrl)->assertOk()->assertJsonCount(3, 'questions.device')->assertJsonCount(2, 'questions.additional')
        ->assertJsonMissingPath('questions.device.0.answer')->assertJsonMissingPath('questions.additional.0.answer')->json();
    $ids = array_merge(array_column($first['questions']['device'], 'id'), array_column($first['questions']['additional'], 'id'));
    expect(array_unique($ids))->toHaveCount(5);
    $answer = ['question_id' => $ids[0], 'answer' => 'Erste Antwort ohne Raumplan'];
    $this->putJson(route('student.network-tests.update', $parameters), [
        'revision' => 0, 'answers' => [$answer], 'room_plan_state' => null,
    ])->assertOk()->assertJsonPath('room_plan_state', null);
    NetworkTestQuestion::query()->whereIn('id', $ids)->delete();
    $this->postJson($openUrl)->assertOk()->assertJsonPath('questions', $first['questions'])
        ->assertJsonPath('answers.0.answer', $answer['answer']);
    $this->actingAs($this->classmate, 'web')->postJson($openUrl)->assertOk()
        ->assertJsonCount(3, 'questions.device')->assertJsonCount(2, 'questions.additional')
        ->assertJsonPath('ends_at', $first['ends_at']);
    $this->assertDatabaseCount('network_test_attempts', 2);
});

test('scheduled tests persist the last accepted draft and reject changes at and after the deadline', function (): void {
    $test = $this->actingAs($this->teacher, 'web')->postJson($this->createUrl, array_replace($this->testInput, [
        'start_mode' => 'scheduled', 'scheduled_start' => '2026-11-30T09:10', 'duration_minutes' => 15,
    ]))->assertCreated()->assertJsonPath('status', 'scheduled')
        ->assertJsonPath('starts_at', '2026-11-30T09:10:00+01:00')->assertJsonPath('ends_at', '2026-11-30T09:25:00+01:00')->json('id');
    $this->postJson(route('admin.teaching-tools.network-tests.start', $test))->assertConflict();
    $params = ['courseId' => $this->course->id, 'networkTest' => $test];
    $open = route('student.network-tests.open', $params);
    $draftUrl = route('student.network-tests.update', $params);
    $submit = route('student.network-tests.submit', $params);
    $this->actingAs($this->student, 'web')->postJson($open)->assertConflict();
    $this->travelTo(CarbonImmutable::parse('2026-11-30T09:10:00+01:00'));
    $attempt = $this->postJson($open)->assertOk()->json();
    $draft = [
        'revision' => 0,
        'answers' => [
            ['question_id' => $attempt['questions']['device'][0]['id'], 'answer' => 'Verbindet Netzwerkgeräte.'],
            ['question_id' => $attempt['questions']['additional'][0]['id'], 'answer' => 'Ein lokales Netz.'],
        ],
        'room_plan_state' => [
            'floorLayoutVersion' => 2, 'zoom' => 110, 'connections' => [],
            'placements' => [
                ['id' => 1, 'deviceId' => 'server-rack', 'rotation' => 0, 'x' => 0.75, 'y' => 0.5,
                    'rackModules' => ['patch-panel', null, 'switch'],
                    'rackPatchConnections' => [['start' => ['slot' => 0, 'port' => 0], 'end' => ['slot' => 2, 'port' => 0]]]],
            ],
        ],
    ];
    $this->putJson($draftUrl, array_replace($draft, ['answers' => [['question_id' => 99999, 'answer' => 'Nicht zugeteilt']]]))
        ->assertUnprocessable()->assertJsonValidationErrors('answers');
    $this->travelTo(CarbonImmutable::parse('2026-11-30T09:24:59.999999+01:00'));
    $this->putJson($draftUrl, $draft)->assertOk()->assertJsonPath('revision', 1)
        ->assertJsonPath('room_plan_state.placements.0.rackModules.2', 'switch');
    $this->putJson($draftUrl, $draft)->assertConflict();
    $reopened = $this->postJson($open)->assertOk()
        ->assertJsonPath('room_plan_state.zoom', 110)->assertJsonPath('questions', $attempt['questions']);
    expect($reopened->json('answers'))->toEqual($draft['answers']);

    $lateDraft = ['revision' => 1, 'answers' => [], 'room_plan_state' => null];
    $this->travelTo(CarbonImmutable::parse('2026-11-30T09:25:00+01:00'));
    $this->putJson($draftUrl, $lateDraft)->assertConflict();
    $this->postJson($submit, $lateDraft)->assertConflict();
    $closed = $this->postJson($open)->assertOk()->assertJsonPath('completion_reason', 'timeout')
        ->assertJsonPath('completed_at', '2026-11-30T09:25:00+01:00')
        ->assertJsonPath('room_plan_state.zoom', 110);
    expect($closed->json('answers'))->toEqual($draft['answers']);
    $this->travel(2)->seconds();
    $this->postJson($submit, $lateDraft)->assertConflict();
    $this->putJson($draftUrl, $lateDraft)->assertConflict();
    $this->actingAs($this->classmate, 'web')->postJson($open)->assertConflict();
    $this->assertDatabaseCount('network_test_attempts', 1);
});

test('explicit submission and scheduled finalization keep the saved state and appear in the teacher review', function (): void {
    $test = $this->actingAs($this->teacher, 'web')->postJson($this->createUrl, array_replace($this->testInput, [
        'question_counts' => ['device' => 0, 'additional' => 0],
        'points' => ['build' => 12, 'device' => 0, 'additional' => 0],
    ]))->assertCreated()->json('id');
    $this->postJson(route('admin.teaching-tools.network-tests.start', $test))->assertOk();
    $params = ['courseId' => $this->course->id, 'networkTest' => $test];
    $open = route('student.network-tests.open', $params);
    $draft = ['revision' => 0, 'answers' => [], 'room_plan_state' => ['floorLayoutVersion' => 2, 'zoom' => 100, 'placements' => [], 'connections' => []]];
    $this->actingAs($this->student, 'web')->postJson($open)->assertOk()
        ->assertJsonPath('questions', ['device' => [], 'additional' => []]);
    $this->postJson(route('student.network-tests.submit', $params), $draft)->assertOk()->assertJsonPath('completion_reason', 'submitted');
    $this->putJson(route('student.network-tests.update', $params), array_replace($draft, ['revision' => 1]))->assertConflict();
    $this->actingAs($this->classmate, 'web')->postJson($open)->assertOk();
    $this->putJson(route('student.network-tests.update', $params), $draft)->assertOk();

    $this->travel(25)->minutes();
    app(NetworkTestService::class)->finalizeExpired();
    $this->assertDatabaseHas('network_test_attempts', ['student_id' => $this->classmate->id, 'completion_reason' => 'timeout', 'completed_at' => now()->timestamp]);
    $this->assertDatabaseHas('network_test_attempts', ['student_id' => $this->student->id, 'completion_reason' => 'submitted']);

    $this->actingAs($this->teacher, 'web')->getJson(route('admin.teaching-tools.network-tests.attempts', $test))
        ->assertOk()->assertJsonCount(2);
    $attempt = NetworkTestAttempt::query()->where('student_id', $this->classmate->id)->firstOrFail();
    $this->getJson(route('admin.teaching-tools.network-tests.attempt', ['networkTest' => $test, 'attempt' => $attempt->id]))
        ->assertOk()->assertJsonPath('room_plan_state.zoom', 100)->assertJsonPath('completion_reason', 'timeout');
});
