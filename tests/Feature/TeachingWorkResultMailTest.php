<?php

use App\Jobs\RefreshTeachingWorkResultPostmark;
use App\Jobs\SendTeachingWorkResultMail;
use App\Models\NetworkTest;
use App\Models\School;
use App\Models\Schoolyear;
use App\Models\TeachingCourse;
use App\Models\TeachingCourseStudent;
use App\Models\TeachingCourseStudentEntry;
use App\Models\TeachingCourseWork;
use App\Models\User;
use App\Services\TeachingSimulationMailpit;
use App\Services\TeachingWorkAssignmentMessage;
use App\Services\TeachingWorkResultMail;
use App\Services\TeachingWorkResultNotification;
use App\Services\TeachingWorkResultPostmark;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Spatie\Permission\Models\Role;
use Symfony\Component\Mime\Address;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    $this->app['env'] = 'production';
    Http::preventStrayRequests();
    Queue::fake();
    Storage::fake('local');
    config(['services.postmark.token' => 'fake', 'services.postmark.work_test_sender' => 'school@example.test',
        'services.postmark.work_test_sender_name' => 'Schooltool', 'mail.from.address' => 'other@example.test', 'mail.from.name' => 'Schooltool',
        'mail.mailers.postmark.message_stream_id' => 'outbound']);

    $school = School::factory()->create();
    $year = Schoolyear::factory()->create(['school_id' => $school->id, 'name' => '2026/27', 'concerns' => '2026/27']);
    enableSchoolToolModuleForTests($school, 'teaching');
    grantSchoolToolLicenceForTests($school, 'Lehrertool');
    Role::findOrCreate('teacher', 'web');
    Role::findOrCreate('student', 'web');
    $attributes = ['school_id' => $school->id, 'schoolyear_id' => $year->id, 'email_verified_at' => now()];
    $this->teacher = User::factory()->create([...$attributes, 'email' => TeachingWorkAssignmentMessage::SCHOOL_REPLY_TO])->assignRole('teacher');
    $course = TeachingCourse::factory()->create(['user_id' => $this->teacher->id, 'school_id' => $school->id, 'schoolyear_id' => $year->id, 'classes' => ['3A']]);
    $this->students = collect(['Alpha', 'Beta', 'Gamma'])->map(function (string $name) use ($attributes, $course): User {
        $student = User::factory()->create([...$attributes, 'first_name' => 'Ada', 'last_name' => $name,
            'email' => strtolower($name).'@example.test', 'sex' => 'w', 'is_active' => true])->assignRole('student');
        TeachingCourseStudent::query()->create(['teaching_course_id' => $course->id, 'user_id' => $student->id]);

        return $student;
    });
    $this->work = TeachingCourseWork::factory()->create(['teaching_course_id' => $course->id, 'title' => 'Wordtest – Fiktiv',
        'groups' => [
            ['date' => '2026-11-20', 'student_ids' => $this->students->take(2)->pluck('id')->all()],
            ['date' => '2026-11-21', 'student_ids' => [$this->students[2]->id]],
        ], 'status' => []]);
    $status = ['grade_visibility' => ['visible' => true, 'changed_at' => '2026-11-22T10:00:00Z']];
    foreach ($this->students as $i => $student) {
        $path = 'fake-result/'.$student->id.'.pdf';
        $bytes = '%PDF-fiktiv-'.$student->id;
        $hash = hash('sha256', $bytes);
        Storage::disk('local')->put($path, $bytes);
        TeachingCourseStudentEntry::query()->create(['teaching_course_id' => $course->id, 'teaching_course_work_id' => $this->work->id,
            'user_id' => $student->id, 'date' => '2026-11-20', 'description' => $this->work->title, 'type' => 'test', 'grade' => 0]);
        $checksum = hash('sha256', 'result-'.$i);
        $participant = 'user:'.$student->id;
        $status['assessment_json_imports'][] = ['student_id' => $student->id, 'exercise_id' => 'fake-wordtest',
            'record_checksum' => $checksum, 'participant_id' => $participant,
            'record' => ['evaluation_state' => $i === 1 ? 'partial' : 'complete', 'pdf' => ['sha256' => $hash],
                'evaluation_completed_at' => '2026-11-22T09:30:00Z', 'score_minor' => 0,
                'record_checksum' => $checksum, 'participant_id' => $participant]];
        $status['evaluation_pdfs'][] = ['student_id' => $student->id, 'file_path' => $path, 'name' => 'Auswertung.pdf',
            'origin' => 'evaluation_import', 'storage_disk' => 'local', 'sha256' => $hash];
    }
    $this->work->update(['status' => $status]);
    $this->base = '/api/admin/teaching/course_works/'.$this->work->id;
    $this->url = $this->base.'/result-notifications';
    $this->date = '2026-11-20';
    $this->actingAs($this->teacher, 'sanctum');
});

function resultMailPrepareInput($test, array $overrides = []): array
{
    return ['date' => $test->date, 'student_ids' => [$test->students[0]->id], 'subject' => 'Ergebnisse zum Wordtest',
        'body' => 'Ihre Ergebnisse finden Sie in Schooltool.', ...$overrides];
}

function runQueuedResultMail(): void
{
    foreach (Queue::pushed(SendTeachingWorkResultMail::class) as $job) {
        $job->handle(app(TeachingWorkResultMail::class));
    }
}

function resultMailConfirmation(array $preview, ?string $date): array
{
    return ['date' => $date, 'student_ids' => $preview['student_ids'], 'subject' => $preview['subject'], 'body' => $preview['body'],
        'previous_id' => $preview['draft_id'], 'preview_hash' => $preview['preview_hash']];
}

test('network result mail uses the committed test receipt and keeps release and preview separate', function (): void {
    $test = NetworkTest::query()->create([
        'teaching_course_id' => $this->work->teaching_course_id, 'teaching_course_work_id' => $this->work->id,
        'owner_id' => $this->teacher->id, 'title' => 'Fiktiver Netzwerktest', 'room_plan' => 1,
        'question_pools' => [], 'question_counts' => [], 'points' => ['build' => 30, 'device' => 3, 'additional' => 2],
        'start_mode' => 'manual', 'duration_minutes' => 45, 'starts_at' => now()->subHours(2)->timestamp,
        'ends_at' => now()->subHour()->timestamp, 'work_student_ids' => $this->students->take(2)->pluck('id')->all(),
    ]);
    $exercise = "network-test:{$test->id}:{$this->work->id}:{$this->work->teaching_course_id}";
    $status = $this->work->status;
    $status['automation_enabled'] = false;
    $status['grade_visibility']['visible'] = false;
    foreach ($status['assessment_json_imports'] as $index => &$receipt) {
        $receipt['exercise_id'] = $index === 0 ? $exercise : 'network-test:999:999:999';
        $receipt['imported_at'] = '2026-11-22T09:30:00Z';
        unset($receipt['record']['evaluation_completed_at']);
        if ($index === 1) {
            $receipt['record']['evaluation_state'] = 'complete';
        }
    }
    unset($receipt);
    $status['assessment_json_imports'][0]['record']['total_minor'] = 0;
    $status['assessment_json_imports'][0]['record']['submission_state'] = 'not_received';
    $status['assessment_json_imports'][0]['record']['submission_note'] = 'Innerhalb der Frist nicht abgegeben';
    $groups = $this->work->groups;
    $groups[0]['points'] = [['student_id' => $this->students[0]->id, 'points' => 0]];
    $this->work->update(['status' => $status, 'groups' => $groups]);

    $this->getJson($this->url.'/draft?review=1')->assertConflict();
    $status['grade_visibility']['visible'] = true;
    $this->work->update(['status' => $status]);
    $response = $this->getJson($this->url.'/draft?date='.$this->date.'&review=1')->assertOk()
        ->assertJsonPath('data.student_ids', [$this->students[0]->id])
        ->assertJsonPath('data.messages.0.email', 'alpha@example.test')
        ->assertJsonPath('data.rows.0.result_label', '0')
        ->assertJsonMissingPath('data.rows.1.result_label')
        ->assertJsonPath('data.rows.1.eligible', false)
        ->assertJsonCount(2, 'data.rows')
        ->assertJsonCount(1, 'data.messages');
    expect($response->json('data.preview_hash'))->toBeString();
    $this->postJson($this->url.'/preview', resultMailPrepareInput($this, ['student_ids' => [$this->students[1]->id]]))
        ->assertConflict();
    $this->assertDatabaseCount(TeachingWorkResultMail::DRAFTS, 0);

    $draftId = $this->postJson($this->url.'/prepare', resultMailPrepareInput($this))->assertOk()->json('data.draft_id');
    $currentId = (string) Str::uuid();
    $delivery = [
        'work_id' => $this->work->id, 'student_id' => $this->students[0]->id, 'draft_id' => $draftId,
        'transport' => 'postmark', 'updated_at' => '2026-11-22 11:00:00',
    ];
    DB::table(TeachingWorkResultMail::DELIVERIES)->insert([
        [...$delivery, 'id' => $currentId, 'revision' => $status['assessment_json_imports'][0]['record_checksum'], 'state' => 'queued',
            'postmark_status' => null, 'postmark_event_at' => null, 'accepted_at' => null],
        [...$delivery, 'id' => (string) Str::uuid(), 'revision' => str_repeat('c', 64), 'state' => 'accepted',
            'postmark_status' => 'delivered', 'postmark_event_at' => '2026-11-22 10:15:00', 'accepted_at' => '2026-11-22 10:10:00'],
    ]);
    $draftUrl = $this->url.'/draft?date='.$this->date.'&review=1';
    $this->getJson($draftUrl)->assertOk()
        ->assertJsonPath('data.rows.0.delivery.state', 'queued')
        ->assertJsonPath('data.rows.0.eligible', false)
        ->assertJsonPath('data.rows.0.previous_delivery.postmark_status', 'delivered')
        ->assertJsonPath('data.rows.0.previous_delivery.postmark_event_at', '2026-11-22T10:15:00+01:00')
        ->assertJsonPath('data.student_ids', [])
        ->assertJsonPath('data.messages', []);
    DB::table(TeachingWorkResultMail::DELIVERIES)->where('id', $currentId)->update([
        'state' => 'accepted', 'postmark_status' => 'bounced', 'postmark_event_at' => '2026-11-22 11:05:00',
        'accepted_at' => '2026-11-22 11:01:00',
    ]);
    $this->getJson($draftUrl)->assertOk()
        ->assertJsonPath('data.rows.0.delivery.postmark_status', 'bounced')
        ->assertJsonPath('data.rows.0.delivery.postmark_event_at', '2026-11-22T11:05:00+01:00')
        ->assertJsonPath('data.rows.0.eligible', false)
        ->assertJsonPath('data.student_ids', [])
        ->assertJsonPath('data.messages', []);
    Queue::assertNothingPushed();
    Http::assertNothingSent();
});

test('Postmark status polling binds each receipt and preserves the send reservation through delays and bounces', function (): void {
    $providerIds = $this->students->mapWithKeys(fn (User $student) => [$student->email => (string) Str::uuid()]);
    $details = [];
    Http::fake([
        'https://api.postmarkapp.com/email' => fn (Request $request) => Http::response([
            'ErrorCode' => 0, 'MessageID' => $providerIds[$request['To']], 'To' => $request['To'], 'SubmittedAt' => now()->toIso8601String(),
        ]),
        'https://api.postmarkapp.com/messages/outbound/*/details' => function (Request $request) use (&$details) {
            $detail = $details[basename(dirname($request->url()))] ?? null;

            return Http::response($detail ?? [], $detail === null ? 503 : 200);
        },
    ]);

    $preview = $this->getJson($this->url.'/draft?review=1')->assertOk()->json('data');
    expect($preview['student_ids'])->toBe([$this->students[0]->id, $this->students[2]->id]);
    $confirmation = resultMailConfirmation($preview, null);
    $this->postJson($this->url.'/confirm', $confirmation)->assertOk();
    runQueuedResultMail();
    Http::assertSentCount(2);

    [$alpha, $gamma] = DB::table(TeachingWorkResultMail::DELIVERIES)->orderBy('student_id')->get()->all();
    $path = $this->url.'/delivery-status';
    $this->getJson($path)->assertOk()->assertJsonPath('data.result_mail_deliveries.0.state', 'accepted')
        ->assertJsonPath('data.result_mail_deliveries.0.sent_at', null);
    Http::assertSentCount(2);
    $this->postJson($path, ['date' => $this->date])->assertOk();
    Queue::assertPushed(RefreshTeachingWorkResultPostmark::class, 1);
    Queue::assertPushed(RefreshTeachingWorkResultPostmark::class, fn ($job) => $job->deliveryId === $alpha->id);
    app(TeachingWorkResultPostmark::class)->queueDue();
    Queue::assertPushed(RefreshTeachingWorkResultPostmark::class, fn ($job) => $job->deliveryId === $gamma->id);

    $base = fn ($row, User $student) => ['MessageID' => $row->provider_id, 'Tag' => TeachingWorkResultPostmark::tag($row->id),
        'To' => [['Email' => $student->email]], 'Sandboxed' => false, 'MessageStream' => 'outbound', 'Status' => 'Queued',
        'ReceivedAt' => now()->toIso8601String(), 'MessageEvents' => []];
    $details[$alpha->provider_id] = $base($alpha, $this->students[0]);
    $details[$gamma->provider_id] = $base($gamma, $this->students[2]);
    $checker = app(TeachingWorkResultPostmark::class);
    $checker->refresh($alpha->id);
    $checker->refresh($alpha->id);
    Http::assertSentCount(3);
    $this->getJson($path)->assertJsonPath('data.result_mail_deliveries.0.postmark_status', 'queued')
        ->assertJsonPath('data.result_mail_deliveries.0.sent_at', null);

    $alphaDetail = &$details[$alpha->provider_id];
    $alphaDetail['Status'] = 'Processed';
    foreach (['Tag' => 'wrong', 'MessageID' => $gamma->provider_id, 'MessageStream' => 'another-stream',
        'To' => $details[$gamma->provider_id]['To'], 'Sandboxed' => true, 'ReceivedAt' => '2026-02-30T10:00:00Z'] as $key => $incorrect) {
        $original = $alphaDetail[$key];
        $alphaDetail[$key] = $incorrect;
        $this->travel(35)->seconds();
        $checker->refresh($alpha->id);
        $this->getJson($path)->assertJsonPath('data.result_mail_deliveries.0.postmark_status', 'queued');
        $alphaDetail[$key] = $original;
    }
    $this->travel(35)->seconds();
    $checker->refresh($alpha->id);
    $this->getJson($path)->assertJsonPath('data.result_mail_deliveries.0.postmark_status', 'sent')
        ->assertJsonPath('data.result_mail_deliveries.1.sent_at', null);

    DB::table(TeachingWorkResultMail::DELIVERIES)->where('id', $gamma->id)->update(['postmark_recipient_binding' => null]);
    $details[$gamma->provider_id]['Status'] = 'Sent';
    $checker->refresh($gamma->id);
    $this->getJson($path)->assertJsonPath('data.result_mail_deliveries.1.postmark_status', 'sent');
    $this->getJson($this->url.'/draft?date='.$this->date)->assertOk()->assertJsonCount(1, 'data.postmark_deliveries')
        ->assertJsonPath('data.postmark_deliveries.0.student_id', $this->students[0]->id)
        ->assertJsonPath('data.postmark_deliveries.0.postmark_status', 'sent');
    expect(DB::table(TeachingWorkResultMail::DELIVERIES)->where('id', $gamma->id)->value('postmark_recipient_binding'))->not->toBeNull();

    $event = fn (string $type, ?string $address = null) => ['Type' => $type, 'Recipient' => $address ?? $this->students[0]->email,
        'ReceivedAt' => now()->toIso8601String(), 'Details' => ['Content' => 'Private provider content']];
    foreach (['Transient' => 'deferred', 'Delivered' => 'delivered', 'Bounced' => 'bounced'] as $type => $status) {
        $this->travel(35)->seconds();
        $alphaDetail['MessageEvents'][] = $event($type);
        $alphaDetail['MessageEvents'][] = $event('Bounced', $this->students[2]->email);
        $checker->refresh($alpha->id);
        $state = $this->getJson($path)->assertJsonPath('data.result_mail_deliveries.0.postmark_status', $status);
        expect($state->json('data.result_mail_deliveries.0.sent_at') === null)->toBe($status !== 'delivered');
        $state->assertDontSee('Private provider content');
    }
    unset($details[$alpha->provider_id]);
    $this->travel(35)->seconds();
    $checker->refresh($alpha->id);
    $this->getJson($path)->assertJsonPath('data.result_mail_deliveries.0.postmark_status', 'bounced');
    $this->postJson($this->url.'/confirm', $confirmation)->assertOk();
    Queue::assertPushed(SendTeachingWorkResultMail::class, 2);
    $this->assertDatabaseHas(TeachingWorkResultMail::DELIVERIES, ['id' => $alpha->id, 'state' => 'accepted', 'postmark_status' => 'bounced']);
    expect(Http::recorded(fn (Request $request) => $request->url() === 'https://api.postmarkapp.com/email'))->toHaveCount(2);

    $status = $this->work->fresh()->status;
    $status['grade_visibility']['visible'] = false;
    $this->work->update(['status' => $status]);
    $this->postJson($path, ['date' => $this->date])->assertConflict();
    $this->actingAs($this->students[0], 'sanctum');
    $this->getJson($path)->assertForbidden();
    $this->postJson($path)->assertForbidden();
});

test('opening is read-only and preparation stores a reproducible personal draft for the authorized slot', function (): void {
    $empty = $this->getJson($this->url.'/draft?date='.$this->date)->assertOk()->assertJsonPath('data.draft_id', null)
        ->assertJsonPath('data.ready', false)->assertJsonCount(2, 'data.rows')->json('data');
    expect($empty['student_ids'])->toBe([$this->students[0]->id])->and($empty['messages'])->toHaveCount(1);
    $this->assertDatabaseCount(TeachingWorkResultMail::DRAFTS, 0);
    $this->postJson($this->url.'/send', ['draft_id' => (string) Str::uuid(), 'date' => $this->date])->assertConflict();
    foreach ([1, 2] as $index) {
        $this->postJson($this->url.'/prepare', resultMailPrepareInput($this, ['student_ids' => [$this->students[$index]->id]]))->assertConflict();
    }
    $draft = $this->postJson($this->url.'/prepare', resultMailPrepareInput($this))->assertOk()->assertJsonPath('data.ready', true)->json('data');
    expect($draft['reply_to'])->toBe(TeachingWorkAssignmentMessage::SCHOOL_REPLY_TO)->and($draft['sender'])->toBe('school@example.test');
    expect($draft['messages'][0]['text'])->toContain('Sehr geehrte Frau Alpha,', 'Wordtest – Fiktiv', 'ist abgeschlossen',
        TeachingWorkResultNotification::AI_NOTE, 'Ergebnisse auf Schooltool ansehen: https://schooltool.at/', 'Professor für Informatik')
        ->toEndWith('Anhänge: keine')->not->toContain('Gamma', 'Beta', '0 Punkte');
    expect($draft['messages'][0]['html'])->toContain('data-school-email-layout="v2"', 'data-email-palette="energie"', 'Dipl.-Ing. Günther Kron',
        'Christian-Doppler-Gymnasium Salzburg', 'Abendgymnasium Salzburg', 'text-decoration:underline">Anhänge</span>: keine');
    expect(DB::table(TeachingWorkResultMail::DRAFTS)->value('content'))->not->toContain('Alpha', 'Ihre Ergebnisse');
    $this->getJson($this->url.'/draft?date='.$this->date)->assertOk()->assertJsonPath('data.draft_id', $draft['draft_id'])
        ->assertJsonPath('data.messages', $draft['messages']);
    $this->postJson($this->url.'/prepare', resultMailPrepareInput($this))->assertConflict();
    $next = $this->postJson($this->url.'/prepare', resultMailPrepareInput($this, ['previous_id' => $draft['draft_id'], 'body' => 'Ergänzung <b>als Klartext</b>']))
        ->assertOk()->assertJsonPath('data.ready', true)->json('data');
    expect($next['draft_id'])->not->toBe($draft['draft_id']);
    expect($next['messages'][0]['html'])->toContain('&lt;b&gt;als Klartext&lt;/b&gt;');
    $this->postJson($this->url.'/send', ['draft_id' => $draft['draft_id'], 'date' => $this->date])->assertConflict();
    Queue::assertNothingPushed();
    Http::assertNothingSent();
});

test('an explicit send uses the reviewed signature, Postmark account and recipient once across requests and date scopes', function (
    string $account, string $sender, string $school, bool $personalSignature,
): void {
    $this->teacher->update(['email' => $account, 'first_name' => 'Günther', 'last_name' => 'Kron', 'email_verified_at' => now()]);
    $this->work->teachingCourse->school->update(['long_name' => $school]);
    $id = (string) Str::uuid();
    $email = $this->students[0]->email;
    Http::fake(['https://api.postmarkapp.com/email' => Http::response(['ErrorCode' => 0, 'MessageID' => $id, 'To' => $email,
        'SubmittedAt' => '2026-11-22T10:15:00Z'])]);
    $preview = $this->getJson($this->url.'/draft?review=1&date='.$this->date)->assertOk()->assertJsonPath('data.draft_id', null)
        ->assertJsonPath('data.reply_to', $account)->assertJsonPath('data.sender', $sender)->json('data');
    $this->assertDatabaseCount(TeachingWorkResultMail::DRAFTS, 0);
    Queue::assertNothingPushed();
    $message = $preview['messages'][0];
    $signature = $personalSignature
        ? "Freundliche Grüße\nDipl.-Ing. Günther Kron\nProfessor für Informatik\nChristian-Doppler-Gymnasium Salzburg\nAbendgymnasium Salzburg"
        : "Mit freundlichen Grüßen\nGünther Kron\nAbendgymnasium Salzburg";
    expect($message['text'])->toEndWith($signature."\n\nAnhänge: keine");
    $document = new DOMDocument;
    $document->loadHTML($message['html'], LIBXML_NOERROR | LIBXML_NOWARNING);
    $xpath = new DOMXPath($document);
    $signatureNodes = $xpath->query('//*[@data-signature-greeting or @data-signature-name or @data-signature-detail]');
    expect(collect(iterator_to_array($signatureNodes))->map(fn (DOMNode $node): string => trim($node->textContent))->all())
        ->toBe(explode("\n", $signature));
    expect($xpath->query('//*[@data-signature-name]/strong')->length)->toBe(1)
        ->and($xpath->query('//*[@data-signature-detail]/strong')->length)->toBe(0)
        ->and($xpath->evaluate('string(//*[@data-email-attachments]/span)'))->toBe('Anhänge')
        ->and($xpath->evaluate('string(//*[@data-email-attachments])'))->toBe('Anhänge: keine');
    $payload = resultMailConfirmation($preview, $this->date);
    $this->postJson($this->url.'/confirm', $payload)->assertOk()->assertJsonPath('data.deliveries.0.state', 'queued')
        ->assertJsonPath('data.messages', $preview['messages']);
    $this->postJson($this->url.'/confirm', $payload)->assertOk();
    Queue::assertPushed(SendTeachingWorkResultMail::class, 1);
    Http::assertNothingSent();
    runQueuedResultMail();
    runQueuedResultMail();
    $this->postJson($this->url.'/confirm', $payload)->assertOk()->assertJsonPath('data.deliveries.0.state', 'accepted')
        ->assertJsonPath('work.result_mail_deliveries.0.origin', 'schooltool_postmark');
    $this->postJson($this->url.'/prepare', resultMailPrepareInput($this, ['date' => null]))->assertConflict();
    Http::assertSentCount(1);
    Http::assertSent(fn (Request $request): bool => $request['To'] === $message['email'] && $request['Subject'] === $message['subject']
        && $request['HtmlBody'] === $message['html'] && $request['TextBody'] === $message['text']
        && $request['ReplyTo'] === $account
        && $request['From'] === (new Address($sender, 'Schooltool'))->toString()
        && $request['MessageStream'] === 'outbound' && ! isset($request['Attachments']));
    $this->assertDatabaseHas(TeachingWorkResultMail::DELIVERIES, ['provider_id' => $id, 'state' => 'accepted']);
})->with([
    'CDGym' => ['guenther.kron@cdgym.at', 'school@example.test', 'Christian-Doppler-Gymnasium Salzburg', true],
    'Abendgymnasium' => ['guenther.kron@bildung.gv.at', 'other@example.test', 'Abendgymnasium Salzburg', true],
    'another account with the same name and school' => ['other-teacher@example.test', 'other@example.test', 'Abendgymnasium Salzburg', false],
]);

test('an existing evening-school draft stays unchanged until the corrected preview is confirmed', function (): void {
    $account = 'guenther.kron@bildung.gv.at';
    $this->teacher->update(['email' => 'other-teacher@example.test', 'first_name' => 'Günther', 'last_name' => 'Kron', 'email_verified_at' => now()]);
    $this->work->teachingCourse->school->update(['long_name' => 'Abendgymnasium Salzburg']);
    $old = $this->postJson($this->url.'/prepare', resultMailPrepareInput($this))->assertOk()->json('data');
    $drafts = DB::table(TeachingWorkResultMail::DRAFTS)->where('id', $old['draft_id']);
    $content = json_decode(Crypt::decryptString($drafts->value('content')), true, flags: JSON_THROW_ON_ERROR);
    $content['reply_to'] = $account;
    $oldContent = Crypt::encryptString(json_encode($content, JSON_THROW_ON_ERROR));
    $drafts->update(['content' => $oldContent]);
    $this->teacher->update(['email' => $account, 'email_verified_at' => now()]);

    $this->getJson($this->url.'/draft?date='.$this->date)->assertOk()->assertJsonPath('data.ready', false)
        ->assertJsonPath('data.draft_id', $old['draft_id'])->assertJsonPath('data.messages', $old['messages']);
    $this->postJson($this->url.'/send', ['draft_id' => $old['draft_id'], 'date' => $this->date])->assertConflict();
    $next = $this->getJson($this->url.'/draft?review=1&date='.$this->date)
        ->assertOk()->assertJsonPath('data.draft_id', $old['draft_id'])->assertJsonPath('data.reply_to', $account)->json('data');
    expect($next['messages'][0]['text'])->toContain(implode("\n", TeachingWorkAssignmentMessage::SCHOOL_SIGNATURE));
    expect($drafts->value('content'))->toBe($oldContent);
    Queue::assertNothingPushed();

    $sent = $this->postJson($this->url.'/confirm', resultMailConfirmation($next, $this->date))->assertOk()
        ->assertJsonPath('data.messages', $next['messages'])->assertJsonPath('data.deliveries.0.state', 'queued')->json('data');
    expect($sent['draft_id'])->not->toBe($old['draft_id']);
    Queue::assertPushed(SendTeachingWorkResultMail::class, 1);
    Http::assertNothingSent();
});

test('editing is read-only and a modified or withdrawn preview cannot be confirmed', function (): void {
    $edited = resultMailPrepareInput($this, ['subject' => 'Geänderter Betreff', 'body' => 'Geänderter Text']);
    $preview = $this->postJson($this->url.'/preview', $edited)->assertOk()->assertJsonPath('data.draft_id', null)->json('data');
    expect($preview['messages'][0]['html'])->toContain('Geänderter Text');
    $this->postJson($this->url.'/preview', [...$edited, 'student_ids' => []])->assertOk()->assertJsonPath('data.preview_hash', null)
        ->assertJsonCount(0, 'data.messages');
    $this->postJson($this->url.'/preview', [...$edited, 'student_ids' => [$this->students[1]->id]])->assertConflict();
    $payload = resultMailConfirmation($preview, $this->date);
    $this->postJson($this->url.'/confirm', [...$payload, 'body' => 'Nicht geprüfter Text'])->assertConflict();
    $this->patchJson($this->base.'/grade-visibility', ['visible' => false, 'expected_changed_at' => '2026-11-22T10:00:00Z'])->assertOk();
    $this->postJson($this->url.'/confirm', $payload)->assertConflict();
    $this->assertDatabaseCount(TeachingWorkResultMail::DRAFTS, 0);
    $this->assertDatabaseCount(TeachingWorkResultMail::DELIVERIES, 0);
    Queue::assertNothingPushed();
    Http::assertNothingSent();
});

test('retraction prevents a queued delivery and re-release requires a newly prepared draft', function (): void {
    $draft = $this->postJson($this->url.'/prepare', resultMailPrepareInput($this))->assertOk()->json('data.draft_id');
    $payload = ['draft_id' => $draft, 'date' => $this->date];
    $this->postJson($this->url.'/send', $payload)->assertOk();
    $this->patchJson($this->base.'/grade-visibility', ['visible' => false, 'expected_changed_at' => '2026-11-22T10:00:00Z'])->assertOk();
    $this->postJson($this->url.'/send', $payload)->assertConflict();
    $this->getJson($this->url.'/draft')->assertConflict();
    runQueuedResultMail();
    $this->assertDatabaseHas(TeachingWorkResultMail::DELIVERIES, ['state' => 'blocked']);
    $this->patchJson($this->base.'/grade-visibility', ['visible' => true,
        'expected_changed_at' => $this->work->fresh()->status['grade_visibility']['changed_at']])->assertOk();
    $this->getJson($this->url.'/draft?date='.$this->date)->assertOk()->assertJsonPath('data.ready', false);
    $this->postJson($this->url.'/prepare', resultMailPrepareInput($this, ['previous_id' => $draft]))->assertOk()->assertJsonPath('data.ready', true);
    Http::assertNothingSent();
});

test('a queued result is blocked when the responsible teacher is suspended', function (): void {
    $draft = $this->postJson($this->url.'/prepare', resultMailPrepareInput($this))->assertOk()->json('data.draft_id');
    $this->postJson($this->url.'/send', ['draft_id' => $draft, 'date' => $this->date])->assertOk();
    $this->teacher->forceFill(['is_active' => false])->save();

    runQueuedResultMail();

    $this->assertDatabaseHas(TeachingWorkResultMail::DELIVERIES, ['state' => 'blocked']);
    Http::assertNothingSent();
});

test('an address or account change invalidates preparation and a foreign user cannot access the draft', function (): void {
    $draft = $this->postJson($this->url.'/prepare', resultMailPrepareInput($this))->assertOk()->json('data.draft_id');
    $this->students[0]->update(['email' => 'new-address@example.test']);
    $this->getJson($this->url.'/draft?date='.$this->date)->assertOk()->assertJsonPath('data.ready', false);
    $this->postJson($this->url.'/send', ['draft_id' => $draft, 'date' => $this->date])->assertConflict();
    $this->teacher->update(['email' => 'another-teacher@example.test', 'email_verified_at' => now()]);
    $this->postJson($this->url.'/prepare', resultMailPrepareInput($this, ['previous_id' => $draft]))->assertOk()
        ->assertJsonPath('data.reply_to', 'another-teacher@example.test')->assertJsonPath('data.sender', 'other@example.test');
    $this->actingAs($this->students[0], 'sanctum')->getJson($this->url.'/draft?date='.$this->date)->assertForbidden();
    Queue::assertNothingPushed();
    Http::assertNothingSent();
});

test('unknown provider responses reserve the delivery until an exact receipt can be obtained', function (): void {
    $messages = [];
    $submitted = null;
    Http::fake(['https://api.postmarkapp.com/*' => function (Request $request) use (&$messages, &$submitted) {
        if ($request->method() === 'POST') {
            $submitted = $request->data();

            return Http::response([], 503);
        }

        return Http::response(['Messages' => $messages]);
    }]);
    $preview = $this->getJson($this->url.'/draft?review=1&date='.$this->date)->assertOk()->json('data');
    $confirmed = resultMailConfirmation($preview, $this->date);
    $id = $this->postJson($this->url.'/confirm', $confirmed)->assertOk()->json('data.draft_id');
    $payload = ['draft_id' => $id, 'date' => $this->date];
    runQueuedResultMail();
    $this->postJson($this->url.'/confirm', $confirmed)->assertOk()->assertJsonPath('data.deliveries.0.state', 'uncertain');
    $this->getJson($this->url.'/draft?review=1&date='.$this->date)->assertOk()->assertJsonPath('data.preview_hash', null);
    $this->postJson($this->url.'/prepare', resultMailPrepareInput($this, ['previous_id' => $id]))->assertConflict();
    $receipt = ['MessageID' => (string) Str::uuid(), 'Tag' => $submitted['Tag'], 'Subject' => $submitted['Subject'],
        'To' => [['Email' => 'wrong@example.test']], 'ReceivedAt' => '2026-11-22T10:15:00Z'];
    $messages = [$receipt];
    $this->postJson($this->url.'/reconcile', $payload)->assertOk()->assertJsonPath('data.deliveries.0.state', 'uncertain');
    $messages[0]['To'][0]['Email'] = $this->students[0]->email;
    $this->postJson($this->url.'/reconcile', $payload)->assertOk()->assertJsonPath('data.deliveries.0.state', 'accepted');
    Queue::assertPushed(SendTeachingWorkResultMail::class, 1);
    Http::assertSentCount(3);
    $this->assertDatabaseHas(TeachingWorkResultMail::DELIVERIES, ['provider_id' => $receipt['MessageID']]);
});

test('only a definite provider rejection permits preparing another attempt for the same result', function (): void {
    Http::fake(['https://api.postmarkapp.com/email' => Http::sequence()->push(['ErrorCode' => 406], 422)
        ->push(['ErrorCode' => 0, 'MessageID' => (string) Str::uuid(), 'To' => $this->students[0]->email, 'SubmittedAt' => now()->toISOString()])]);
    $draft = $this->postJson($this->url.'/prepare', resultMailPrepareInput($this))->assertOk()->json('data.draft_id');
    $this->postJson($this->url.'/send', ['draft_id' => $draft, 'date' => $this->date])->assertOk();
    runQueuedResultMail();
    $this->getJson($this->url.'/draft?date='.$this->date)->assertOk()->assertJsonPath('data.deliveries.0.state', 'rejected');
    $next = $this->postJson($this->url.'/prepare', resultMailPrepareInput($this, ['previous_id' => $draft]))->assertOk()->json('data.draft_id');
    $this->postJson($this->url.'/send', ['draft_id' => $next, 'date' => $this->date])->assertOk();
    runQueuedResultMail();
    $this->getJson($this->url.'/draft?date='.$this->date)->assertOk()->assertJsonPath('data.deliveries.0.state', 'accepted');
    Http::assertSentCount(2);
});

test('local preparation and explicit dispatch keep the same approved message in isolated Mailpit', function (): void {
    $this->app['env'] = 'local';
    $mailpit = Mockery::mock(TeachingSimulationMailpit::class);
    $this->app->instance(TeachingSimulationMailpit::class, $mailpit);
    $draft = $this->postJson($this->url.'/prepare', resultMailPrepareInput($this))->assertOk()->assertJsonPath('data.transport', 'mailpit')->json('data');
    $message = $draft['messages'][0];
    $mailpit->shouldReceive('assertSafe')->once();
    $mailpit->shouldReceive('send')->once()->with(Mockery::on(fn (array $payload): bool => $payload['HTML'] === $message['html']
        && $payload['Text'] === $message['text'] && $payload['ReplyTo'] === [['Email' => TeachingWorkAssignmentMessage::SCHOOL_REPLY_TO]]
        && $payload['To'] === [['Email' => $message['email']]]))->andReturn('SyntheticMailpitId');
    $mailpit->shouldReceive('message')->once()->with('SyntheticMailpitId')->andReturn(['Subject' => $message['subject'],
        'From' => ['Address' => $draft['sender']], 'To' => [['Address' => $message['email']]], 'HTML' => $message['html'], 'Text' => $message['text']]);
    $this->postJson($this->url.'/send', ['draft_id' => $draft['draft_id'], 'date' => $this->date])->assertOk();
    runQueuedResultMail();
    $this->getJson($this->url.'/draft?date='.$this->date)->assertOk()->assertJsonPath('data.deliveries.0.state', 'accepted')
        ->assertJsonPath('work.result_mail_deliveries.0.origin', 'schooltool_mailpit');
    $this->postJson($this->url.'/delivery-status', ['date' => $this->date])->assertOk()
        ->assertJsonPath('data.result_mail_deliveries.0.origin', 'schooltool_mailpit');
    Queue::assertNotPushed(RefreshTeachingWorkResultPostmark::class);
    Http::assertNothingSent();
});
