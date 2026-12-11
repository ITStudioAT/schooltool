<?php

use App\Jobs\SendTeachingWorkAssignments;
use App\Models\McCatalog;
use App\Models\McTest;
use App\Models\NetworkTest;
use App\Models\School;
use App\Models\Schoolyear;
use App\Models\TeachingCourse;
use App\Models\TeachingCourseStudent;
use App\Models\TeachingCourseWork;
use App\Models\User;
use App\Services\MultipleChoice\McTestService;
use App\Services\PersonalTeachingBackupService;
use App\Services\TeachingAssessmentQueue;
use App\Services\TeachingAssessmentRedisRelay;
use App\Services\TeachingSimulationMailpit;
use App\Services\TeachingWorkAiExport;
use App\Services\TeachingWorkAssignmentMail;
use App\Services\TeachingWorkStudentDistribution;
use App\Services\TeachingWorkSubmissions;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Queue\Events\JobQueued;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Spatie\Permission\Models\Role;

uses(RefreshDatabase::class);

beforeEach(function () {
    Http::preventStrayRequests();
    $this->realQueue = app('queue');
    Queue::fake();
    Storage::fake('local');
    config(['services.postmark.token' => 'test-fake-token', 'mail.from.address' => 'schule@example.test', 'mail.from.name' => 'Schule']);
    $school = School::factory()->create();
    $year = Schoolyear::factory()->create(['school_id' => $school->id, 'name' => '2026/27', 'concerns' => '2026/27']);
    enableSchoolToolModuleForTests($school, 'teaching');
    grantSchoolToolLicenceForTests($school, 'Lehrertool');
    Role::findOrCreate('teacher', 'web');
    Role::findOrCreate('student', 'web');
    $attributes = ['school_id' => $school->id, 'schoolyear_id' => $year->id, 'email_verified_at' => now()];
    $this->teacher = User::factory()->create([...$attributes, 'email' => 'lehrer@example.test']);
    $this->teacher->assignRole('teacher');
    $this->course = TeachingCourse::factory()->create(['user_id' => $this->teacher->id, 'school_id' => $school->id, 'schoolyear_id' => $year->id, 'title' => 'INF', 'classes' => ['3A']]);
    $students = collect(['links', 'rechts'])->map(function (string $alias) use ($attributes) {
        $student = User::factory()->create([...$attributes, 'email' => $alias.'@example.test', 'first_name' => 'Ada', 'last_name' => ucfirst($alias), 'sex' => 'w']);
        $student->assignRole('student');
        TeachingCourseStudent::query()->create(['user_id' => $student->id, 'teaching_course_id' => $this->course->id, 'canceled_at' => null]);

        return $student;
    });
    $this->students = $students;
    $this->work = TeachingCourseWork::factory()->create(['teaching_course_id' => $this->course->id, 'title' => 'Unsere Übung', 'is_group_work' => false,
        'groups' => [['name' => 'Gruppe', 'date' => '2026-11-20', 'student_ids' => $students->pluck('id')->all()]],
        'date_for_all_groups' => '2026-11-20', 'finish_until_date' => '2026-11-26', 'finish_until_time' => '15:20']);
    $path = 'teaching/work_tasks/'.$school->id.'/'.$this->work->id.'/blatt.pdf';
    $bytes = '%PDF-1.4 test';
    Storage::disk('local')->put($path, $bytes);
    $this->work->update(['status' => ['student_task_files' => [['id' => 'A', 'name' => 'Angaben.pdf', 'file_path' => $path,
        'storage_disk' => 'local', 'sha256' => hash('sha256', $bytes)]],
        'student_distribution' => ['file_ids' => ['A'], 'instructions' => 'Bitte das Blatt lesen.',
            'published_at' => now()->toIso8601String(), 'student_ids' => $students->pluck('id')->all()],
        'submission_method' => ['channel' => 'email', 'email' => 'abgaben@example.test']]]);
    $this->url = '/api/admin/teaching/course_works/'.$this->work->id.'/assignment-mail';
    $this->actingAs($this->teacher, 'sanctum');
});

function assignmentMailTest(TeachingCourseWork $work, User $teacher, array $students, array $timing): McTest
{
    $course = $work->teachingCourse;
    $catalog = McCatalog::query()->create(['school_id' => $course->school_id, 'owner_id' => $teacher->id,
        'title' => 'Fiktiver Fragenkatalog', 'questions' => [['id' => 'q1', 'prompt' => 'Frage?', 'type' => 'single', 'options' => [
            ['id' => 'a', 'text' => 'Antwort A'], ['id' => 'b', 'text' => 'Antwort B']], 'correct_option_ids' => ['a'], 'active' => true, 'reviewed' => true]]]);
    $test = McTest::query()->create(['school_id' => $course->school_id, 'schoolyear_id' => $course->schoolyear_id,
        'owner_id' => $teacher->id, 'catalog_id' => $catalog->id, 'title' => 'Fiktiver E-Mail-Test',
        'question_count' => 1, 'total_points' => 2, 'duration_seconds' => 60, 'lead_seconds' => 10, ...$timing]);
    $test = app(McTestService::class)->prepare($test, $students, false);
    $status = $work->status;
    $status['multiple_choice_tests'] = ['2026-11-20' => ['work_id' => $work->id, 'test_id' => $test->id]];
    $work->update(['status' => $status]);

    return $test;
}

test('sends a portal notice without opening a linked MC test or exposing its details', function (): void {
    $this->travelTo(Carbon::parse('2026-11-19 10:00', 'Europe/Vienna'));
    $test = assignmentMailTest($this->work, $this->teacher, $this->students->pluck('id')->all(), [
        'start_mode' => 'individual', 'closes_at' => $this->work->finalDeadlineInstant(),
    ]);
    $draft = $this->postJson($this->url.'/prepare', ['transport' => 'postmark'])->assertOk()->json('preview');
    foreach ($draft['messages'] as $message) {
        expect($message['text'])->not->toContain($test->title, '/student/multiple-choice/', 'Antwort A')
            ->and($message['html'])->not->toContain($test->title, '/student/multiple-choice/', '#access=');
    }
    $this->postJson($this->url.'/action', ['batch_id' => $draft['batch']['id'], 'action' => 'send', 'confirmed' => true,
        'release_mc_test_ids' => [$test->id]])->assertOk();

    expect($test->fresh()->status)->toBe('draft');
    Queue::assertPushed(SendTeachingWorkAssignments::class, 2);
    Http::assertNothingSent();
});

test('rejects notices when portal access is missing, paused or deleted', function (string $problem): void {
    $status = $this->work->status;
    match ($problem) {
        'not released' => $status['student_distribution']['published_at'] = null,
        'paused' => $status['student_distribution']['withdrawn_at'] = now()->toIso8601String(),
        'deleted' => $status['student_distribution']['deleted_at'] = now()->toIso8601String(),
    };
    $this->work->update(['status' => $status]);
    $this->postJson($this->url.'/prepare', ['transport' => 'postmark'])->assertConflict();
    expect($this->work->fresh()->status)->toEqual($status);
    Queue::assertNothingPushed();
    Http::assertNothingSent();
})->with(['not released', 'paused', 'deleted']);

test('a linked network test can notify only its portal participants while it is running', function (): void {
    $start = now()->addMinute()->timestamp;
    $network = NetworkTest::query()->create(['teaching_course_work_id' => $this->work->id,
        'teaching_course_id' => $this->course->id, 'owner_id' => $this->teacher->id, 'title' => 'Fiktiver Netzwerktest',
        'room_plan' => 1, 'question_pools' => [], 'question_counts' => [], 'points' => [], 'start_mode' => 'manual',
        'duration_minutes' => 10, 'starts_at' => $start, 'ends_at' => $start + 600,
        'work_student_ids' => [$this->students[0]->id]]);

    $this->postJson($this->url.'/prepare', ['transport' => 'postmark'])->assertConflict();
    $this->travelTo(Carbon::createFromTimestamp($start + 1));
    $preview = $this->postJson($this->url.'/prepare', ['transport' => 'postmark'])->assertOk()->json('preview');
    expect(array_column($preview['messages'], 'to'))->toBe(['links@example.test'])
        ->and($preview['attachments'])->toBe([]);
    $network->forceFill(['paused_at' => now()->timestamp])->save();
    $this->postJson($this->url.'/action', ['batch_id' => $preview['batch']['id'], 'action' => 'send', 'confirmed' => true])->assertConflict();
    Queue::assertNothingPushed();
    Http::assertNothingSent();
});

test('an ended release rejects mail preparation, sending and restoration while keeping its draft readable', function (): void {
    $draft = $this->postJson($this->url.'/prepare', ['transport' => 'postmark'])->assertOk()->json('preview.batch');
    $url = '/api/admin/teaching/course_works/'.$this->work->id.'/student-distribution';
    $this->postJson($url, ['action' => 'end', 'confirmed' => true,
        'expected_version' => app(TeachingWorkStudentDistribution::class)->version($this->work->fresh())])->assertOk();
    $this->getJson($this->url)->assertOk()->assertJsonPath('preview.batch.id', $draft['id']);
    $this->postJson($this->url.'/prepare', ['transport' => 'postmark'])->assertConflict();
    foreach (['send', 'restore'] as $action) {
        $this->postJson($this->url.'/action', ['action' => $action, 'batch_id' => $draft['id'], 'confirmed' => true])->assertConflict();
    }
    Queue::assertNothingPushed();
    Http::assertNothingSent();
});

test('requires a separate send, preserves the reviewed messages, checks each receipt, and retries only rejected recipients', function () {
    config(['app.url' => 'https://school.example.test']);
    $initial = $this->postJson($this->url.'/prepare', ['transport' => 'postmark'])->assertOk()->json('preview');
    expect($initial['attachments'])->toBe([])->and($initial['messages'])->toHaveCount(2);
    $this->get($this->url.'/'.$initial['batch']['id'].'/attachments/0')->assertConflict();
    $message = array_values($initial['messages'])[0];
    $url = 'https://school.example.test/student/overview?panel=tasks&course='.$this->course->id;
    expect($message['html'])->toContain('data-school-email-layout', 'Arbeiten öffnen', e($url), 'keine')
        ->not->toContain('abgaben@example.test', 'Angaben.pdf', 'Bitte das Blatt lesen.')
        ->and($message['text'])->toContain($url, 'Anhänge: keine', 'steht Ihnen in Schooltool')
        ->not->toContain('26.11.2026', '15:20', 'Bitte das Blatt lesen.', 'Angaben.pdf');
    Queue::assertNothingPushed();
    Http::assertNothingSent();
    $payload = ['batch_id' => $initial['batch']['id'], 'action' => 'send', 'confirmed' => true];
    $this->postJson($this->url.'/action', [...$payload, 'confirmed' => false])->assertUnprocessable();
    $this->postJson($this->url.'/action', $payload)->assertOk();
    $this->postJson($this->url.'/action', $payload)->assertOk();
    Queue::assertPushed(SendTeachingWorkAssignments::class, 2);
    $sent = [];
    Http::fake(['api.postmarkapp.com/email' => function ($request) use (&$sent) {
        $to = $request['To'];
        $sent[] = $to;
        expect($request['Attachments'])->toBe([])
            ->and($request['TextBody'])->not->toContain('Bitte das Blatt lesen.', 'Angaben.pdf');
        if (str_starts_with($to, 'rechts') && count($sent) < 3) {
            return Http::response(['ErrorCode' => 300], 422);
        }

        return Http::response(['ErrorCode' => 0, 'MessageID' => (string) Str::uuid(), 'To' => $to, 'SubmittedAt' => now()->toIso8601String()]);
    }]);
    $jobs = Queue::pushed(SendTeachingWorkAssignments::class);
    foreach ($jobs as $job) {
        $job->handle(app(TeachingWorkAssignmentMail::class));
        $job->handle(app(TeachingWorkAssignmentMail::class));
    }
    $preview = $this->getJson($this->url)->assertOk()->json('preview');
    expect($preview['batch']['state'])->toBe('partial')->and($preview['messages'])->toEqual($initial['messages'])->and($sent)->toHaveCount(2);
    $this->postJson($this->url.'/action', $payload)->assertOk();
    $retry = Queue::pushed(SendTeachingWorkAssignments::class)->last();
    $retry->handle(app(TeachingWorkAssignmentMail::class));
    expect($sent)->toBe(['links@example.test', 'rechts@example.test', 'rechts@example.test']);
    $this->postJson($this->url.'/action', [...$payload, 'action' => 'withdraw'])->assertOk()->assertJsonPath('preview.batch.state', 'sent');
    $this->postJson($this->url.'/action', $payload)->assertStatus(409);
    $this->postJson($this->url.'/action', [...$payload, 'action' => 'restore'])->assertOk()->assertJsonPath('preview.batch.withdrawn_at', null);
    $this->postJson($this->url.'/action', [...$payload, 'action' => 'discard'])->assertStatus(409);
    $this->getJson($this->url)->assertOk()->assertJsonPath('preview.batch.state', 'sent');
    $this->postJson($this->url.'/action', [...$payload, 'action' => 'withdraw'])->assertOk();
    $next = $this->postJson($this->url.'/prepare', ['transport' => 'postmark', 'previous' => $payload['batch_id']])->assertOk()->json('preview.batch');
    expect(array_column($next['recipients'], 'state'))->toBe(['already_sent', 'already_sent'])
        ->and(TeachingWorkSubmissions::acceptedMail($this->work->fresh(), $this->students[0]))->toBeFalse();
    $this->postJson($this->url.'/action', [...$payload, 'batch_id' => $next['id']])->assertOk()->assertJsonPath('preview.batch.state', 'sent');
    Queue::assertPushed(SendTeachingWorkAssignments::class, 3);
    expect(TeachingWorkSubmissions::acceptedMail($this->work->fresh(), $this->students[0]))->toBeFalse();
    $collection = app(TeachingWorkAiExport::class)->buildSubmissionCollection($this->work->fresh(), $this->teacher, false, '2026-11-20');
    expect($collection['context']['submission_method']['email'])->toBe('abgaben@example.test')
        ->and($collection['context']['schooltool_assignment_mail'])->toBe([])
        ->and($collection['text'])->toContain('unter submission_method.email gespeicherten Abgabepostfach', 'zuständigen Office-/Outlook-Schulpostfächer');
});

test('the database rolls back both recipients and jobs on an interrupted second enqueue', function () {
    Queue::swap($this->realQueue);
    $mail = app(TeachingWorkAssignmentMail::class);
    $preview = $this->postJson($this->url.'/prepare', ['transport' => 'postmark'])->assertOk()->json('preview.batch');
    $count = 0;
    Event::listen(JobQueued::class, function (JobQueued $event) use (&$count) {
        if ($event->job instanceof SendTeachingWorkAssignments && ++$count === 2) {
            throw new RuntimeException('synthetic queue interruption');
        }
    });
    $send = fn () => $mail->queue($this->work->fresh(), $this->teacher, '2026-11-20', $preview['id']);
    expect($send)->toThrow(RuntimeException::class, 'synthetic queue interruption');
    expect(DB::table('jobs')->count())->toBe(0)
        ->and($mail->preview($this->work->fresh(), '2026-11-20', $this->teacher)['batch']['state'])->toBe('draft');
    $send();
    $send();
    expect(DB::table('jobs')->where('queue', 'teaching-assessments')->count())->toBe(2);
    Http::assertNothingSent();
});

test('relays only new durable assignment mail jobs to Redis and preserves them through an outage', function (): void {
    $this->freezeTime();
    config(['queue.default' => 'redis']);
    Queue::swap($this->realQueue);
    $database = Queue::connection('database');
    $queue = 'teaching-assessments';
    $outbox = 'teaching-assignment-mail';
    $database->push((new SendTeachingWorkAssignments(99, 'all', 'old-batch', 'other'))->beforeCommit(), queue: $queue);
    $redis = $this->mock(TeachingAssessmentRedisRelay::class);
    $deliveryAttempts = [];
    $redis->shouldReceive('publish')->twice()->andReturnUsing(function (SendTeachingWorkAssignments $job, string $deliveryId) use (&$deliveryAttempts): void {
        $deliveryAttempts[] = $deliveryId;

        throw new RuntimeException('Synthetic Redis outage');
    });

    $preview = $this->postJson($this->url.'/prepare', ['transport' => 'postmark'])->assertOk()->json('preview');
    $params = ['batch_id' => $preview['batch']['id'], 'action' => 'send', 'confirmed' => true];
    $this->postJson($this->url.'/action', $params)->assertOk();
    expect($database->size($outbox))->toBe(2)->and($database->size($queue))->toBe(1);
    Http::assertNothingSent();

    $relayed = [];
    $redis->shouldReceive('publish')->twice()->andReturnUsing(function (SendTeachingWorkAssignments $job, string $deliveryId) use (&$relayed, &$deliveryAttempts, $params): void {
        expect($deliveryId)->toBe($deliveryAttempts[count($relayed)])
            ->and($job->workId)->toBe($this->work->id)
            ->and($job->batchId)->toBe($params['batch_id']);
        $relayed[] = $job;
    });
    $relay = app(TeachingAssessmentQueue::class);
    $relay->publishPending();
    expect($database->size($outbox))->toBe(2)->and($relayed)->toBeEmpty();

    $this->travel(61)->seconds();
    $relay->publishPending();
    $relay->publishPending();
    expect($database->size($outbox))->toBe(0)->and($database->size($queue))->toBe(1)->and($relayed)->toHaveCount(2);
    $this->postJson($this->url.'/action', $params)->assertOk();
    Http::fake(['*/email' => fn ($request) => str_starts_with($request['To'], 'links')
        ? Http::response(['ErrorCode' => 0, 'MessageID' => (string) Str::uuid(), 'To' => $request['To'], 'SubmittedAt' => now()->toIso8601String()])
        : Http::response(['ErrorCode' => 300], 422)]);
    foreach ($relayed as $job) {
        $job->handle(app(TeachingWorkAssignmentMail::class));
        $job->handle(app(TeachingWorkAssignmentMail::class));
    }
    Http::assertSentCount(2);
    $states = $this->getJson($this->url)->assertOk()->json('preview.batch.recipients');
    expect(array_count_values(array_column($states, 'state')))->toMatchArray(['accepted' => 1, 'rejected' => 1]);

    $redis->shouldReceive('hasActiveDelivery')->twice()->andReturn(false);
    $redis->shouldReceive('forgetAcknowledgement')->twice();
    $this->travel(301)->seconds();
    $relay->publishPending();
    expect($database->size('teaching-relay-awaiting-worker'))->toBe(0);
    Http::assertSentCount(2);
});

test('prepares only recipients already released in the selected group and rechecks access before delivery', function (): void {
    $status = $this->work->status;
    $this->work->update(['groups' => [
        ['name' => 'Links', 'date' => '2026-11-20', 'student_ids' => [$this->students[0]->id]],
        ['name' => 'Rechts', 'date' => '2026-11-21', 'student_ids' => [$this->students[1]->id]],
    ], 'date_for_all_groups' => null, 'status' => $status]);
    $this->postJson($this->url.'/prepare', ['transport' => 'postmark'])->assertUnprocessable();
    $this->postJson($this->url.'/prepare', ['transport' => 'postmark', 'date' => '2026-11-22'])->assertUnprocessable();

    $draft = $this->postJson($this->url.'/prepare', ['transport' => 'postmark', 'date' => '2026-11-20'])->assertOk()->json('preview');
    expect(array_column($draft['messages'], 'to'))->toBe(['links@example.test']);
    $params = ['batch_id' => $draft['batch']['id'], 'action' => 'send', 'confirmed' => true, 'date' => '2026-11-20'];
    $this->postJson($this->url.'/action', $params)->assertOk();
    $status = $this->work->fresh()->status;
    $status['student_distribution']['withdrawn_at'] = now()->toIso8601String();
    $this->work->update(['status' => $status]);
    Queue::pushed(SendTeachingWorkAssignments::class)->sole()->handle(app(TeachingWorkAssignmentMail::class));
    $this->getJson($this->url.'?date=2026-11-20')->assertOk()->assertJsonPath('preview.batch.recipients.0.state', 'rejected');
    Http::assertNothingSent();
});

test('queued assignment notifications are blocked when the responsible teacher is suspended', function (): void {
    $batch = $this->postJson($this->url.'/prepare', ['transport' => 'postmark'])->assertOk()->json('preview.batch');
    $this->postJson($this->url.'/action', ['batch_id' => $batch['id'], 'action' => 'send', 'confirmed' => true])->assertOk();
    $this->teacher->forceFill(['is_active' => false])->save();

    foreach (Queue::pushed(SendTeachingWorkAssignments::class) as $job) {
        $job->handle(app(TeachingWorkAssignmentMail::class));
    }

    $this->teacher->forceFill(['is_active' => true])->save();
    $this->getJson($this->url)->assertOk()->assertJsonPath('preview.batch.recipients.0.state', 'rejected');
    Http::assertNothingSent();
});

test('a portal notice preserves imported live task receipts', function () {
    $status = $this->work->status;
    $hash = hash('sha256', 'Versandprotokoll');
    $status['dispatch_logs'] = [['sha256' => $hash, 'purpose' => 'tasks', 'origin' => 'dispatch_import']];
    $status['dispatch_notifications'] = [['student_id' => $this->students[0]->id, 'provider_id' => (string) Str::uuid(),
        'sent_at' => now()->toIso8601String(), 'purpose' => 'tasks', 'origin' => 'dispatch_import', 'log_sha256' => $hash]];
    $this->work->update(['status' => $status]);
    $draft = $this->postJson($this->url.'/prepare', ['transport' => 'postmark'])->assertOk()->json('preview.batch');
    $params = ['batch_id' => $draft['id'], 'action' => 'send', 'confirmed' => true];
    $this->postJson($this->url.'/action', $params)->assertOk();
    Queue::assertPushed(SendTeachingWorkAssignments::class, 2);
    $saved = $this->work->fresh()->status;
    expect($saved['dispatch_logs'])->toEqual($status['dispatch_logs'])
        ->and($saved['dispatch_notifications'])->toEqual($status['dispatch_notifications']);
    Http::assertNothingSent();
});

test('keeps a matching local Mailpit message separate from actual student delivery and notices roster changes', function () {
    $mailpit = $this->mock(TeachingSimulationMailpit::class);
    $mailpit->shouldReceive('assertSafe')->andReturnNull();
    $mailpit->shouldReceive('send')->once()->andReturnUsing(function ($payload) {
        expect($payload['Headers']['Message-ID'])->toMatch('/^<work-[a-f0-9]{64}@schooltool\.test>$/')
            ->and($payload['To'][0]['Email'])->toBe('links@example.test');

        return 'local-mail-id';
    });
    $mailpit->shouldReceive('message')->once()->with('local-mail-id')->andReturn(['To' => [['Address' => 'links@example.test']], 'Subject' => 'Neue Arbeit im Schülerportal · Unsere Übung']);
    $batch = $this->postJson($this->url.'/prepare', ['transport' => 'mailpit'])->assertOk()->json('preview.batch');
    $this->postJson($this->url.'/action', ['batch_id' => $batch['id'], 'action' => 'send', 'confirmed' => true])->assertOk();
    $jobs = Queue::pushed(SendTeachingWorkAssignments::class);
    $jobs->first()->handle(app(TeachingWorkAssignmentMail::class));
    $this->students[1]->update(['email' => 'neueadresse@example.test']);
    $jobs->last()->handle(app(TeachingWorkAssignmentMail::class));
    $rows = $this->getJson($this->url)->assertOk()->json('preview.batch.recipients');
    expect(array_column($rows, 'state'))->toBe(['accepted', 'rejected'])
        ->and(TeachingWorkSubmissions::acceptedMail($this->work->fresh(), $this->students[0]))->toBeFalse();
    Http::assertNothingSent();
});

test('backs up the exact private notices and restores an interrupted queue without sending', function () {
    config([
        'personal_teaching_backups.active_key' => 'assignment-mail-test-key',
        'personal_teaching_backups.keys' => json_encode(['assignment-mail-test-key' => base64_encode(random_bytes(32))], JSON_THROW_ON_ERROR),
    ]);
    $draft = $this->postJson($this->url.'/prepare', ['transport' => 'postmark'])->assertOk()->json('preview');
    $this->postJson($this->url.'/action', ['batch_id' => $draft['batch']['id'], 'action' => 'send', 'confirmed' => true])->assertOk();
    $backups = app(PersonalTeachingBackupService::class);
    $backup = $backups->create($this->teacher);
    $files = collect($backup->payload['files'])->filter(fn ($file) => str_starts_with($file['column'], 'status.assignment_mail.'));
    expect($files)->toHaveCount(1);
    foreach ($files as $file) {
        expect(base64_decode($file['content']))->not->toContain('links@example.test');
    }
    $backups->restore($this->teacher, $backup);
    $restored = $this->getJson($this->url)->assertOk()->json('preview');
    expect($restored['messages'])->toBe($draft['messages'])->and(array_column($restored['batch']['recipients'], 'state'))->toBe(['rejected', 'rejected'])
        ->and($restored['batch']['artifacts']['draft']['file_path'])->toStartWith('teaching/personal_restores/');
    $old = Queue::pushed(SendTeachingWorkAssignments::class)->first();
    $old->handle(app(TeachingWorkAssignmentMail::class));
    Http::assertNothingSent();
});

test('rejects stale previews, permits discarding a draft, and isolates the teacher', function () {
    $draft = $this->postJson($this->url.'/prepare', ['transport' => 'postmark'])->assertOk()->json('preview.batch');
    $this->work->update(['title' => 'Geänderter Titel']);
    $input = ['batch_id' => $draft['id'], 'action' => 'send', 'confirmed' => true];
    $this->postJson($this->url.'/action', $input)->assertStatus(409);
    $this->postJson($this->url.'/action', [...$input, 'action' => 'discard'])->assertOk()->assertJsonPath('preview', null);
    Queue::assertNothingPushed();
    Http::assertNothingSent();
    $other = User::factory()->create(['school_id' => $this->teacher->school_id, 'schoolyear_id' => $this->teacher->schoolyear_id]);
    $other->assignRole('teacher');
    $this->actingAs($other, 'sanctum')->getJson($this->url)->assertForbidden();
});

test('retains an ambiguous delivery and only an exact provider receipt resolves it', function () {
    $draft = $this->postJson($this->url.'/prepare', ['transport' => 'postmark'])->assertOk()->json('preview.batch');
    $input = ['batch_id' => $draft['id'], 'action' => 'send', 'confirmed' => true];
    $this->postJson($this->url.'/action', $input)->assertOk();
    Http::fake(['*/email' => Http::response([], 503), '*/messages/outbound*' => function ($request) {
        $data = $request->data();

        return Http::response(['Messages' => [['Tag' => $data['tag'], 'To' => [['Email' => $data['recipient']]], 'Subject' => 'Neue Arbeit im Schülerportal · Unsere Übung',
            'MessageID' => (string) Str::uuid(), 'ReceivedAt' => now()->toIso8601String()]]]);
    }]);
    foreach (Queue::pushed(SendTeachingWorkAssignments::class) as $job) {
        $job->handle(app(TeachingWorkAssignmentMail::class));
    }
    $this->postJson($this->url.'/action', $input)->assertOk()->assertJsonPath('preview.batch.state', 'uncertain');
    Queue::assertPushed(SendTeachingWorkAssignments::class, 2);
    $this->postJson($this->url.'/action', [...$input, 'action' => 'reconcile'])->assertOk()->assertJsonPath('preview.batch.state', 'sent');
});

test('historical task mail and its files remain readable, while old queued jobs cannot send them', function (): void {
    $status = $this->work->status;
    $id = (string) Str::uuid();
    $accepted = now()->subDay()->toIso8601String();
    $directory = 'teaching/assignment-mail/'.$this->work->id.'/'.$id;
    $pdf = '%PDF-1.4 historisch';
    $draft = Crypt::encryptString(json_encode(['from' => 'schule@example.test', 'reply_to' => 'lehrer@example.test',
        'messages' => ['user:'.$this->students[0]->id => ['subject' => 'Historische Aufgabe']],
        'files' => [['name' => 'Historische-Angaben.pdf', 'sha256' => hash('sha256', $pdf)]]], JSON_THROW_ON_ERROR));
    Storage::disk('local')->put($directory.'/draft.json', $draft);
    Storage::disk('local')->put($directory.'/0.pdf', $pdf);
    $status['assignment_mail']['batches']['all'] = ['id' => $id, 'state' => 'sending', 'transport' => 'postmark',
        'withdrawn_at' => null, 'draft_hash' => hash('sha256', $draft), 'artifacts' => [
            'draft' => ['file_path' => $directory.'/draft.json', 'storage_disk' => 'local'],
            ['file_path' => $directory.'/0.pdf', 'storage_disk' => 'local'],
        ], 'recipients' => [
            ['key' => 'user:'.$this->students[0]->id, 'student_id' => $this->students[0]->id,
                'state' => 'accepted', 'provider_id' => (string) Str::uuid(), 'accepted_at' => $accepted],
            ['key' => 'user:'.$this->students[1]->id, 'student_id' => $this->students[1]->id, 'state' => 'queued'],
        ],
    ];
    $this->work->update(['status' => $status]);
    $this->getJson($this->url.'?historical=1')->assertOk()->assertJsonPath('preview.batch.recipients.0.accepted_at', $accepted);
    expect($this->get($this->url.'/'.$id.'/attachments/0')->assertDownload('Historische-Angaben.pdf')->streamedContent())->toBe($pdf);
    $this->postJson($this->url.'/action', ['action' => 'send', 'batch_id' => $id, 'confirmed' => true])->assertConflict();
    (new SendTeachingWorkAssignments($this->work->id, 'all', $id, 'user:'.$this->students[1]->id))
        ->handle(app(TeachingWorkAssignmentMail::class));
    $this->getJson($this->url.'?historical=1')->assertOk()->assertJsonPath('preview.batch.recipients.1.state', 'rejected');
    $this->postJson($this->url.'/prepare', ['transport' => 'postmark'])->assertOk()->assertJsonPath('preview.attachments', []);
    $historical = $this->work->fresh()->status['assignment_mail']['batches']['all'];
    expect($historical['recipients'][0])->toEqual($status['assignment_mail']['batches']['all']['recipients'][0]);
    Queue::assertNothingPushed();
    Http::assertNothingSent();
});
