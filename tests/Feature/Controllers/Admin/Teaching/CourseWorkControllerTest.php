<?php

use App\Models\Import116;
use App\Models\Licence;
use App\Models\School;
use App\Models\SchoolTool;
use App\Models\Schoolyear;
use App\Models\TeachingCourse;
use App\Models\TeachingCourseStudentEntry;
use App\Models\TeachingCourseWork;
use App\Models\TeachingEntryArea;
use App\Models\TeachingEntryDefinition;
use App\Models\TeachingSchema;
use App\Models\User;
use App\Services\TeachingCourseWorkEntrySyncService;
use App\Services\TeachingWorkDeletion;
use App\Services\TeachingWorkFolderImport;
use App\Support\SchooltoolAssessmentJson;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as OutgoingRequest;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Spatie\Permission\Models\Role;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\Support\TeachingWorkDispatchFixture;
use Tests\Support\TeachingWorkEvaluationFixture;
use Tests\Support\TeachingWorkJsonFixture;

uses(RefreshDatabase::class);

test('the local Postmark test requires a dedicated sender and only sends on confirmation', function (string $outcome): void {
    $this->app->instance('env', 'local');
    $sender = 'guenther.kron@cdgym.info';
    expect(config('services.postmark.work_test_sender'))->toBe($sender);
    expect(config('services.postmark.work_test_sender_name'))->toBe('DI Günther Kron');
    config(['services.postmark.token' => $outcome === 'unavailable' ? null : 'synthetic-postmark-token',
        'services.postmark.work_test_sender' => $outcome === 'sender_pending' ? null : $sender,
        'mail.from.address' => 'hallo@itstudio.at', 'mail.mailers.postmark.message_stream_id' => 'test-transactional']);
    $this->course->update(['user_id' => $this->teacher->id]);
    $work = TeachingCourseWork::factory()->create(['teaching_course_id' => $this->course->id]);
    $preview = route('teaching.course-works.postmark-test.preview', $work);
    $send = route('teaching.course-works.postmark-test.send', $work);
    Storage::fake('local');
    $oldReceipts = [
        'schooltool-postmark-test-naturwelt.json' => '{"status":"accepted"}',
        'schooltool-postmark-test-guenther-kron-cdgym-info-naturwelt.json' => '{"status":"accepted"}',
        'schooltool-postmark-test-guenther-kron-cdgym-info-naturwelt-ai-2027-standard-v1.json' => '{"status":"rejected","layout_version":"ai-2027-standard-v1"}',
    ];
    foreach ($oldReceipts as $oldReceipt => $contents) {
        Storage::disk('local')->put($oldReceipt, $contents);
    }
    Mail::fake();
    Http::preventStrayRequests();
    Http::fake([
        'https://api.postmarkapp.com/server' => Http::response(['ID' => 1, 'DeliveryType' => $outcome === 'unverified' ? 'Sandbox' : 'Live']),
        'https://api.postmarkapp.com/email' => match ($outcome) {
            'uncertain' => Http::response(['ErrorCode' => 0]),
            'invalid_payload' => Http::response(['ErrorCode' => 300, 'Message' => 'Invalid metadata field.'], 422),
            'sender_signature_missing' => Http::response(['ErrorCode' => 400, 'Message' => 'Sender Signature not found.'], 422),
            'sender_signature_unconfirmed' => Http::response(['ErrorCode' => 401, 'Message' => 'Sender Signature not confirmed.'], 422),
            default => Http::response(['ErrorCode' => 0, 'MessageID' => 'aaaaaaaa-aaaa-4aaa-8aaa-aaaaaaaaaaaa']),
        },
    ]);
    $this->actingAs($this->teacher, 'sanctum')->postJson($preview)->assertForbidden();
    $this->teacher->update(['email' => 'guenther.kron@cdgym.at', 'email_verified_at' => now()]);
    $this->actingAs($this->teacher, 'sanctum');

    $draft = $this->postJson($preview, ['sender' => 'other@example.test', 'recipient' => 'other@example.test'])->assertOk();
    Http::assertNotSent(fn (OutgoingRequest $request): bool => $request->method() === 'POST');
    if (in_array($outcome, ['unavailable', 'unverified', 'sender_pending'], true)) {
        $draft->assertJsonPath('status', $outcome)->assertJsonMissingPath('draft_id');
        if ($outcome === 'sender_pending') {
            $this->postJson($send, ['draft_id' => str_repeat('0', 64), 'sender' => 'guenther.kron@cdgym.at'])->assertOk()->assertJsonPath('status', 'sender_pending');
            Http::assertNothingSent();
        }
    } else {
        $draft->assertJsonPath('status', 'ready')->assertJsonPath('sender', 'DI Günther Kron <guenther.kron@cdgym.info>')
            ->assertJsonPath('reply_to', 'guenther.kron@cdgym.at')
            ->assertJsonPath('recipient', 'kron@naturwelt.at')->assertJsonPath('subject', 'Schooltool · Postmark-Versandtest');
        $draftId = $draft->json('draft_id');
        $sessionKey = 'teaching_postmark_test_current';
        $this->postJson($send, ['draft_id' => str_repeat('0', 64)])->assertConflict();
        if ($outcome === 'accepted') {
            $staleDraft = session($sessionKey);
            unset($staleDraft['payload']['ReplyTo']);
            $this->withSession([$sessionKey => $staleDraft])->postJson($send, ['draft_id' => $draftId])->assertConflict();
            $staleDraft['payload']['ReplyTo'] = 'old@example.test';
            $this->withSession([$sessionKey => $staleDraft])->postJson($send, ['draft_id' => $draftId])->assertConflict();
            $this->travel(61)->seconds();
            $staleDraft['payload']['ReplyTo'] = $draft->json('reply_to');
            $staleDraft['payload']['HtmlBody'] = '<p>Alte Vorschau</p>';
            $this->withSession([$sessionKey => $staleDraft])->postJson($send, ['draft_id' => $draftId])->assertConflict()
                ->assertJsonPath('message', 'Die Testmail wurde inzwischen geändert. Bitte mit „Test“ eine neue Vorschau öffnen.');
            Http::assertNotSent(fn (OutgoingRequest $request): bool => $request->method() === 'POST');
            $draft = $this->postJson($preview)->assertOk()->assertJsonPath('reply_to', 'guenther.kron@cdgym.at');
            expect($draft->json('draft_id'))->not->toBe($draftId);
            expect($draft->json('html'))->toContain('data-email-palette="energie"', 'Freundliche Grüße',
                '<strong style="font-weight:700">Dipl.-Ing. Günther Kron</strong>', 'Professor für Informatik',
                'Christian-Doppler-Gymnasium Salzburg', 'Abendgymnasium Salzburg', '<span style="text-decoration:underline">Anhänge</span>: keine');
            $draftId = $draft->json('draft_id');
        }
        $confirmedDraft = session($sessionKey);
        $result = $this->postJson($send, ['draft_id' => $draftId, 'sender' => 'guenther.kron@cdgym.at', 'reply_to' => 'wrong@example.test', 'recipient' => 'wrong@example.test'])
            ->assertOk()->assertJsonPath('status', $outcome);
        if (str_starts_with($outcome, 'sender_signature_')) {
            expect($result->json('message'))->toContain('Absendersignatur')
                ->toContain($outcome === 'sender_signature_missing' ? 'nicht gefunden' : 'noch nicht bestätigt');
        }
        if ($outcome === 'invalid_payload') {
            $result->assertJsonPath('http_status', 422)->assertJsonPath('provider_error_code', 300);
            expect($result->json('message'))->toContain('Versanddaten', '422', '300')->not->toContain('Invalid metadata field');
        }
        $this->postJson($send, ['draft_id' => $draftId])->assertConflict();
        $this->travel(61)->seconds();
        $this->withSession([$sessionKey => $confirmedDraft])->postJson($send, ['draft_id' => $draftId])->assertOk()->assertJsonPath('status', 'uncertain');
        $afterwards = $this->postJson($preview)->assertOk()->assertJsonPath('status', $outcome)->assertJsonMissingPath('draft_id')
            ->assertJsonPath('html', $draft->json('html'));
        if ($outcome === 'invalid_payload') {
            $afterwards->assertJsonPath('http_status', 422)->assertJsonPath('provider_error_code', 300);
        }
        Http::assertSentCount($outcome === 'accepted' ? 3 : 2);
        Http::assertSent(fn (OutgoingRequest $request): bool => $request->url() === 'https://api.postmarkapp.com/email'
            && $request->hasHeader('X-Postmark-Server-Token', 'synthetic-postmark-token')
            && $request['From'] === '"DI Günther Kron" <guenther.kron@cdgym.info>'
            && $request['ReplyTo'] === 'guenther.kron@cdgym.at'
            && $request['To'] === 'kron@naturwelt.at' && $request['MessageStream'] === 'test-transactional'
            && $request['Metadata'] === ['test_layout' => 'ai-2027-standard-v2']
            && $request['HtmlBody'] === $draft->json('html')
            && str_ends_with($request['TextBody'], "Freundliche Grüße\nDipl.-Ing. Günther Kron\nProfessor für Informatik\nChristian-Doppler-Gymnasium Salzburg\nAbendgymnasium Salzburg\n\nAnhänge: keine"));
        $receipt = json_decode(Storage::disk('local')->get('schooltool-postmark-test-guenther-kron-cdgym-info-naturwelt-ai-2027-standard-v2.json'), true, 512, JSON_THROW_ON_ERROR);
        expect($receipt['status'])->toBe($outcome)
            ->and($receipt['layout_version'])->toBe('ai-2027-standard-v2')
            ->and($receipt['message_id'])->toBe($outcome === 'accepted' ? 'aaaaaaaa-aaaa-4aaa-8aaa-aaaaaaaaaaaa' : null);
    }
    $this->app->instance('env', 'production');
    $this->postJson($preview)->assertNotFound();
    foreach ($oldReceipts as $oldReceipt => $contents) {
        expect(Storage::disk('local')->get($oldReceipt))->toBe($contents);
    }
    Mail::assertNothingOutgoing();
})->with(['sender_pending', 'accepted', 'uncertain', 'invalid_payload', 'sender_signature_missing', 'sender_signature_unconfirmed', 'unverified', 'unavailable']);

test('the work progress check reads fresh historical evidence without importing or modifying a work', function (): void {
    $work = prepareWorkDispatchImport($this);
    $before = $work->fresh()->getAttributes();
    Http::preventStrayRequests();
    $url = "/api/admin/teaching/course_works/{$work->id}";
    $this->getJson($url)->assertOk()->assertJsonPath('data.id', $work->id);
    expect($work->fresh()->getAttributes())->toBe($before);
    $foreign = User::factory()->create(['school_id' => School::factory()->create()->id]);
    $foreign->assignRole('teacher');
    $this->actingAs($foreign, 'sanctum')->getJson($url)->assertForbidden();
    expect($work->fresh()->getAttributes())->toBe($before);
    Http::assertNothingSent();
});

function jsonAssessmentForWork(object $context, TeachingCourseWork $work): array
{
    $package = TeachingWorkJsonFixture::package();
    $package['records'][0]['identity']['class_name'] = '1A';
    $groups = $work->groups;
    $groups[0]['name'] = 'Gruppe 1';
    $groups[1]['name'] = 'Gruppe 1';
    $groups[0]['use_individual_grades'] = true;
    $groups[1]['use_individual_grades'] = true;
    $work->update(['groups' => $groups, 'is_group_work' => true]);
    app(TeachingCourseWorkEntrySyncService::class)->syncWork($work);

    return $package;
}

test('JSON final download previews absence zeros preserves unfinished points and retains an open server checkpoint', function (string $state) {
    $this->travelTo('2026-10-07T11:00:00Z');
    $work = prepareWorkDispatchImport($this);
    $package = TeachingWorkJsonFixture::withFinalDownload(TeachingWorkJsonFixture::withSubmissionCheck(jsonAssessmentForWork($this, $work), 'open'));
    $package['submission_check']['deadline_at'] = $package['final_download']['deadline_at'];
    $package['submission_check']['checked_at'] = $package['final_download']['download_completed_at'];
    $package['submission_check']['participants'][0]['email_result'] = 'unresolved';
    unset($package['submission_check']['check_checksum']);
    $package['submission_check']['check_checksum'] = SchooltoolAssessmentJson::digest($package['submission_check']);
    if ($state === 'partial') {
        $package['rubric'][0]['maximum_minor'] = 300;
        $package['rubric'][] = ['criterion' => 'Weitere Prüfung', 'maximum_minor' => 200];
        foreach ($package['records'] as $index => &$record) {
            $record['criteria'][0]['maximum_minor'] = 300;
            $record['criteria'][] = ['criterion' => 'Weitere Prüfung', 'maximum_minor' => 200, 'earned_minor' => $index === 0 ? 0 : 100,
                'checkability' => $index === 0 ? 'uncheckable' : 'checkable', 'reason' => $index === 0 ? 'Innerhalb der Frist nicht abgegeben' : 'Vorläufig'];
        }
        unset($record);
        $package['records'][1]['evaluation_state'] = 'partial';
    }
    $work->update(['finish_until_date' => '2026-10-07', 'finish_until_time' => '12:00']);
    $before = $work->fresh()->getAttributes();
    $previousGroup = $work->groups[1];
    $url = "/api/admin/teaching/course_works/{$work->id}/import-json";
    $payload = ['package' => TeachingWorkJsonFixture::upload($package)];

    $preview = $this->postJson($url, $payload)->assertOk()->json('preview');

    expect($preview['can_import'])->toBeTrue()
        ->and($preview['final_download'])->toBe($package['final_download'])
        ->and($preview['rows'][0]['total_minor'])->toBe(0)
        ->and($preview['rows'][1]['will_replace'])->toBeFalse()
        ->and($preview['submission_check']['state'])->toBe('open')
        ->and($work->fresh()->getAttributes())->toBe($before);
    $this->postJson($url, $payload + ['apply' => true, 'hash' => $preview['hash']])->assertOk();

    $work->refresh();
    expect($work->groups[0]['points'][0]['points'])->toBe('0.00')
        ->and($work->groups[0]['comments'][0]['comment'])->toBe('Innerhalb der Frist nicht abgegeben')
        ->and($work->groups[1])->toEqual($previousGroup)
        ->and($work->status['assessment_json_packages'][0]['final_download'])->toEqual($package['final_download']);
    $this->getJson("/api/admin/teaching/course_works/{$work->id}")->assertOk()
        ->assertJsonPath('data.submission_check_status.complete', false)
        ->assertJsonPath('data.submission_check_status.checked_at', $package['submission_check']['checked_at']);
})->with(['open', 'partial']);

test('JSON final download rejects target deadline roster changes and stale apply before any writes', function (string $case) {
    $this->travelTo('2026-10-07T11:00:00Z');
    $work = prepareWorkDispatchImport($this);
    $package = TeachingWorkJsonFixture::withFinalDownload(TeachingWorkJsonFixture::withSubmissionCheck(jsonAssessmentForWork($this, $work), 'open'));
    unset($package['submission_check']);
    $work->update(['finish_until_date' => '2026-10-07', 'finish_until_time' => '12:00']);
    $url = "/api/admin/teaching/course_works/{$work->id}/import-json";
    $payload = ['package' => TeachingWorkJsonFixture::upload($package)];
    $hash = $this->postJson($url, $payload)->assertOk()->json('preview.hash');
    if ($case === 'deadline') {
        $work->update(['finish_until_time' => '12:01']);
    } elseif ($case === 'roster') {
        $this->course->teachingCourseStudents()->where('user_id', $this->openStudent->id)->update(['canceled_at' => now()]);
    } else {
        $work->update(['title' => 'Changed']);
    }
    $before = $work->fresh()->getAttributes();

    $this->postJson($url, $payload + ['apply' => true, 'hash' => $hash])->assertStatus($case === 'stale' ? 409 : 422);

    expect($work->fresh()->getAttributes())->toBe($before);
})->with(['deadline', 'roster', 'stale']);

test('JSON final download rejects older or contradictory local inventories and keeps repeats idempotent', function (string $case) {
    $this->travelTo('2026-10-07T11:00:00Z');
    $work = prepareWorkDispatchImport($this);
    $package = TeachingWorkJsonFixture::withFinalDownload(TeachingWorkJsonFixture::withSubmissionCheck(jsonAssessmentForWork($this, $work), 'open'));
    unset($package['submission_check']);
    $work->update(['finish_until_date' => '2026-10-07', 'finish_until_time' => '12:00']);
    $url = "/api/admin/teaching/course_works/{$work->id}/import-json";
    $payload = ['package' => TeachingWorkJsonFixture::upload($package)];
    $hash = $this->postJson($url, $payload)->assertOk()->json('preview.hash');
    $this->postJson($url, $payload + ['apply' => true, 'hash' => $hash])->assertOk();
    $before = $work->fresh()->getAttributes();
    $hash = $this->postJson($url, $payload)->assertOk()->json('preview.hash');
    $this->postJson($url, $payload + ['apply' => true, 'hash' => $hash])->assertOk();
    expect($work->fresh()->getAttributes())->toBe($before);
    if ($case === 'older') {
        $package['final_download']['download_completed_at'] = '2026-10-07T10:00:59Z';
    } else {
        $package['final_download']['download_evidence_sha256'] = [str_repeat('f', 64)];
    }
    unset($package['final_download']['download_checksum']);
    $package['final_download']['download_checksum'] = SchooltoolAssessmentJson::digest($package['final_download']);

    $this->postJson($url, ['package' => TeachingWorkJsonFixture::upload($package)])->assertUnprocessable();

    expect($work->fresh()->getAttributes())->toBe($before);
})->with(['older', 'contradictory']);

test('JSON teacher absence zero assessment previews without writes and applies only after fresh confirmation', function () {
    $this->travelTo('2026-10-07T11:00:00Z');
    $work = prepareWorkDispatchImport($this);
    $package = TeachingWorkJsonFixture::withTeacherAbsenceDecision(jsonAssessmentForWork($this, $work));
    $work->update(['finish_until_date' => '2026-10-07', 'finish_until_time' => '12:00']);
    $before = $work->fresh()->getAttributes();
    $url = "/api/admin/teaching/course_works/{$work->id}/import-json";
    $payload = ['package' => TeachingWorkJsonFixture::upload($package)];

    $preview = $this->postJson($url, $payload)->assertOk()->json('preview');

    expect($preview['can_import'])->toBeTrue()
        ->and($preview['rows'][0]['total_minor'])->toBe(0)
        ->and($preview['rows'][0]['will_replace'])->toBeTrue()
        ->and($preview['submission_check'])->toBeNull()
        ->and($preview['teacher_absence_decision'])->toBe($package['teacher_absence_decision'])
        ->and($work->fresh()->getAttributes())->toBe($before);

    $this->postJson($url, $payload + ['apply' => true, 'hash' => $preview['hash']])->assertOk();
    $work = $work->fresh();
    expect($work->groups[0]['points'][0]['points'])->toBe('0.00')
        ->and($work->groups[0]['comments'][0]['comment'])->toBe('Innerhalb der Frist nicht abgegeben')
        ->and($work->status['assessment_json_packages'][0]['teacher_absence_decision'])->toEqual($package['teacher_absence_decision'])
        ->and($work->status)->not->toHaveKey('submission_checks');
});

test('JSON teacher absence decision rejects target deadline changes and stale confirmation without writes', function (string $case) {
    $this->travelTo('2026-10-07T11:00:00Z');
    $work = prepareWorkDispatchImport($this);
    $package = TeachingWorkJsonFixture::withTeacherAbsenceDecision(jsonAssessmentForWork($this, $work));
    $work->update(['finish_until_date' => '2026-10-07', 'finish_until_time' => '12:00']);
    $url = "/api/admin/teaching/course_works/{$work->id}/import-json";
    $payload = ['package' => TeachingWorkJsonFixture::upload($package)];
    $hash = $this->postJson($url, $payload)->assertOk()->json('preview.hash');
    $work->update($case === 'deadline' ? ['finish_until_time' => '12:01'] : ['title' => 'Changed']);
    $before = $work->fresh()->getAttributes();

    $this->postJson($url, $payload + ['apply' => true, 'hash' => $hash])->assertStatus($case === 'deadline' ? 422 : 409);

    expect($work->fresh()->getAttributes())->toBe($before);
})->with(['deadline', 'stale confirmation']);

test('JSON missing teacher deadline requires configuration and preserves open grades on later apply', function (string $case) {
    $work = prepareWorkDispatchImport($this);
    $package = TeachingWorkJsonFixture::withSubmissionCheck(jsonAssessmentForWork($this, $work), 'open');
    $work->update(['finish_until_date' => $case === 'date' || $case === 'both' ? null : '2026-10-06',
        'finish_until_time' => $case === 'time' || $case === 'both' ? null : '12:00']);
    $before = $work->fresh()->getAttributes();
    $url = "/api/admin/teaching/course_works/{$work->id}/import-json";
    $payload = ['package' => TeachingWorkJsonFixture::upload($package)];

    $preview = $this->postJson($url, $payload)->assertOk()->json('preview');

    expect($preview['can_import'])->toBeFalse()
        ->and($preview['deadline_context']['state'])->toBe('missing_target')
        ->and($preview['deadline_context']['requires_review'])->toBeTrue()
        ->and($work->fresh()->getAttributes())->toBe($before)
        ->and($preview['rows'][1]['will_replace'])->toBeFalse();
    $this->postJson($url, $payload + ['apply' => true, 'hash' => $preview['hash']])->assertUnprocessable();
    expect($work->fresh()->getAttributes())->toBe($before);
    $work->update(['finish_until_date' => '2026-10-06', 'finish_until_time' => '12:00']);
    $preview = $this->postJson($url, $payload)->assertOk()->json('preview');
    expect($preview['can_import'])->toBeTrue()->and($preview['deadline_context']['state'])->toBe('matched');
    $response = $this->postJson($url, $payload + ['apply' => true, 'hash' => $preview['hash']])->assertOk();
    $response->assertJsonPath('data.submission_check_status.complete', false);
    $work = $work->fresh();
    expect($work->finish_until_date->format('Y-m-d'))->toBe('2026-10-06')
        ->and($work->finish_until_time)->toBe('12:00')
        ->and($work->groups[1]['grades'][0]['grade'])->toBe('3');
    $preview = $this->postJson($url, $payload)->assertOk()->json('preview');
    expect($preview['deadline_context']['requires_review'])->toBeFalse();
})->with(['date', 'time', 'both']);

test('JSON import preserves authoritative teacher deadlines and rejects stale confirmation without writes', function (string $case) {
    $work = prepareWorkDispatchImport($this);
    $package = TeachingWorkJsonFixture::withSubmissionCheck(jsonAssessmentForWork($this, $work), 'open');
    $work->update(['finish_until_date' => '2026-10-06', 'finish_until_time' => null]);
    $url = "/api/admin/teaching/course_works/{$work->id}/import-json";
    $payload = ['package' => TeachingWorkJsonFixture::upload($package)];
    $hash = $this->postJson($url, $payload)->assertOk()->json('preview.hash');
    $deadline = match ($case) {
        'date conflict' => ['finish_until_date' => '2026-10-07', 'finish_until_time' => '12:00'],
        'time conflict' => ['finish_until_date' => '2026-10-06', 'finish_until_time' => '14:50'],
        default => ['finish_until_time' => '12:00'],
    };
    $this->putJson("/api/admin/teaching/course_works/{$work->id}", $deadline)->assertOk()
        ->assertJsonPath('data.finish_until_time', $deadline['finish_until_time']);
    $before = $work->fresh()->getAttributes();
    if ($case !== 'stale') {
        $currentPreview = $this->postJson($url, $payload)->assertOk()->json('preview');
        expect($currentPreview['deadline_context']['state'])->toBe('changed')
            ->and($currentPreview['deadline_context']['current_time'])->toBe($deadline['finish_until_time'])
            ->and($currentPreview['can_import'])->toBeFalse();
    }
    $this->postJson($url, $payload + ['apply' => true, 'hash' => $hash])->assertStatus($case === 'stale' ? 409 : 422);
    expect($work->fresh()->getAttributes())->toBe($before);
})->with(['date conflict', 'time conflict', 'stale']);

test('JSON display deadline alone cannot supply a missing target deadline', function () {
    $work = prepareWorkDispatchImport($this);
    $package = jsonAssessmentForWork($this, $work);
    $package['exercise']['deadline'] = '06.10.2026, 12:00:00 Europe/Vienna';
    $work->update(['finish_until_date' => null, 'finish_until_time' => null]);
    $before = $work->fresh()->getAttributes();
    $url = "/api/admin/teaching/course_works/{$work->id}/import-json";
    $preview = $this->postJson($url, ['package' => TeachingWorkJsonFixture::upload($package)])->assertOk()->json('preview');
    expect($preview['deadline_context'])->toBeNull()->and($work->fresh()->getAttributes())->toBe($before);
});

test('JSON changed proof deadlines are previewed for review without overwriting teacher settings', function (string $case) {
    $this->travelTo('2026-10-07T11:00:00Z');
    $work = prepareWorkDispatchImport($this);
    $package = TeachingWorkJsonFixture::withFinalDownload(TeachingWorkJsonFixture::withSubmissionCheck(jsonAssessmentForWork($this, $work), 'open'));
    $work->update(['finish_until_date' => '2026-10-07', 'finish_until_time' => '12:00']);
    $package['submission_check']['participants'][0]['email_result'] = 'unresolved';
    if ($case === 'seconds') {
        $package['final_download']['deadline_at'] = '2026-10-07T10:00:01Z';
        $package['submission_check']['deadline_at'] = $package['final_download']['deadline_at'];
        $package['submission_check']['checked_at'] = '2026-10-07T10:01:00Z';
        unset($package['final_download']['download_checksum'], $package['submission_check']['check_checksum']);
        $package['final_download']['download_checksum'] = SchooltoolAssessmentJson::digest($package['final_download']);
        $package['submission_check']['check_checksum'] = SchooltoolAssessmentJson::digest($package['submission_check']);
    }
    unset($package['submission_check']['check_checksum']);
    $package['submission_check']['check_checksum'] = SchooltoolAssessmentJson::digest($package['submission_check']);
    $before = $work->fresh()->getAttributes();
    $preview = $this->postJson("/api/admin/teaching/course_works/{$work->id}/import-json", ['package' => TeachingWorkJsonFixture::upload($package)])->assertOk()->json('preview');
    expect($preview['deadline_context']['state'])->toBe('changed')->and($preview['can_import'])->toBeFalse()
        ->and($preview['overview_will_replace'])->toBeFalse()
        ->and(collect($preview['rows'])->every(fn (array $row): bool => ! $row['will_replace']))->toBeTrue();
    expect($work->fresh()->getAttributes())->toBe($before);
})->with(['contradictory proofs', 'seconds']);

test('JSON submission checkpoint is previewed applied idempotently and invalidated by changed target boundaries', function () {
    $work = prepareWorkDispatchImport($this);
    $package = TeachingWorkJsonFixture::withSubmissionCheck(jsonAssessmentForWork($this, $work));
    $work->update(['finish_until_date' => '2026-10-06', 'finish_until_time' => '12:00']);
    $url = "/api/admin/teaching/course_works/{$work->id}/import-json";
    $payload = ['package' => TeachingWorkJsonFixture::upload($package)];
    $preview = $this->postJson($url, $payload)->assertOk()->assertJsonPath('preview.submission_check.state', 'complete')->json('preview');
    expect($work->fresh()->status)->not->toHaveKey('submission_checks');
    $payload += ['apply' => 1, 'hash' => $preview['hash']];
    $this->postJson($url, $payload)->assertOk()->assertJsonPath('data.submission_check_status.complete', true);
    expect($work->fresh()->status['submission_checks'])->toHaveCount(1);
    $preview = $this->postJson($url, ['package' => TeachingWorkJsonFixture::upload($package)])->assertOk()->json('preview');
    $this->postJson($url, ['package' => TeachingWorkJsonFixture::upload($package), 'apply' => 1, 'hash' => $preview['hash']])->assertOk();
    expect($work->fresh()->status['submission_checks'])->toHaveCount(1);
    $this->putJson("/api/admin/teaching/course_works/{$work->id}", ['status' => ['submission_checks' => []]])->assertOk();
    expect($work->fresh()->status['submission_checks'])->toHaveCount(1);
    $work->update(['finish_until_time' => '12:01']);
    $this->getJson("/api/admin/teaching/course_works/{$work->id}")->assertOk()->assertJsonPath('data.submission_check_status.complete', false);
    $work->update(['finish_until_time' => '12:00']);
    $this->getJson("/api/admin/teaching/course_works/{$work->id}")->assertOk()->assertJsonPath('data.submission_check_status.complete', true);
    $this->openStudent->update(['schoolclass' => 'OTHER']);
    $this->getJson("/api/admin/teaching/course_works/{$work->id}")->assertOk()->assertJsonPath('data.submission_check_status.complete', false);
});

test('JSON submission checkpoint rejects changed deadline incomplete roster and stale apply atomically', function (string $case) {
    $work = prepareWorkDispatchImport($this);
    $package = TeachingWorkJsonFixture::withSubmissionCheck(jsonAssessmentForWork($this, $work));
    $work->update(['finish_until_date' => '2026-10-06', 'finish_until_time' => '12:00']);
    $url = "/api/admin/teaching/course_works/{$work->id}/import-json";
    $payload = ['package' => TeachingWorkJsonFixture::upload($package)];
    $hash = $this->postJson($url, $payload)->assertOk()->json('preview.hash');
    if ($case === 'deadline') {
        $work->update(['finish_until_time' => '12:01']);
    } elseif ($case === 'no time') {
        $work->update(['finish_until_time' => null]);
    } elseif ($case === 'roster') {
        $work->teachingCourse->teachingCourseStudents()->where('user_id', $this->openStudent->id)->update(['canceled_at' => now()]);
    } else {
        $work->update(['title' => 'Changed']);
    }
    $this->postJson($url, $payload + ['apply' => 1, 'hash' => $hash])->assertStatus($case === 'stale preview' ? 409 : 422);
    expect($work->fresh()->status)->not->toHaveKey('submission_checks')->not->toHaveKey('assessment_json_imports');
})->with(['deadline', 'no time', 'roster', 'stale preview']);

test('reassessment reuses legacy checks only for the same secured submission inventory and identity', function (string $change) {
    $this->travelTo('2026-10-08T11:00:00Z');
    $work = prepareWorkDispatchImport($this);
    $package = TeachingWorkJsonFixture::withSubmissionCheck(jsonAssessmentForWork($this, $work));
    $originalPdf = workEvaluationPdf('Beurteilung_Ada.pdf');
    $package['records'][0]['pdf'] = ['filename' => $originalPdf->getClientOriginalName(), 'sha256' => hash_file('sha256', $originalPdf->getRealPath())];
    $proof = TeachingWorkJsonFixture::withFinalDownload($package)['final_download'];
    $proof['deadline_at'] = $package['submission_check']['deadline_at'];
    $proof['download_completed_at'] = '2026-10-06T10:02:00Z';
    foreach ($proof['participants'] as &$person) {
        $person['submission_sha256'] = [hash('sha256', $person['participant_id'].' original submission')];
    }
    unset($person, $proof['download_checksum']);
    $proof['download_checksum'] = SchooltoolAssessmentJson::digest($proof);
    $package['final_download'] = $proof;
    $work->update(['finish_until_date' => '2026-10-06', 'finish_until_time' => '12:00']);
    $url = "/api/admin/teaching/course_works/{$work->id}/import-json";
    $payload = ['package' => TeachingWorkJsonFixture::upload($package), 'pdfs' => [$originalPdf]];
    $hash = $this->postJson($url, $payload)->assertOk()->json('preview.hash');
    $this->postJson($url, $payload + ['apply' => true, 'hash' => $hash])->assertOk();
    $before = $work->fresh()->getAttributes();
    $originalFingerprint = $package['records'][0]['source_fingerprint'];
    $package['records'][0]['source_fingerprint'] = hash('sha256', 'Updated evaluation and evidence');
    $package['records'][0]['criteria'][0]['reason'] = 'Konkreter korrigierter Fehlerhinweis mit Lernverweis.';
    $package['records'][0]['comment'] = 'Neu erläuterte Beurteilung bei unveränderter Abgabe.';
    $package['records'][0]['evaluation_completed_at'] = '2026-10-08T10:00:00Z';
    $updatedPdf = workEvaluationPdf('Beurteilung_Ada_Aktualisiert.pdf');
    $package['records'][0]['pdf'] = ['filename' => $updatedPdf->getClientOriginalName(), 'sha256' => hash_file('sha256', $updatedPdf->getRealPath())];
    if (in_array($change, ['submission bytes', 'submission bytes with unchanged fingerprint'], true)) {
        if ($change === 'submission bytes with unchanged fingerprint') {
            $package['records'][0]['source_fingerprint'] = $originalFingerprint;
        }
        $package['final_download']['participants'][0]['submission_sha256'] = [hash('sha256', 'Changed submission bytes')];
        $package['final_download']['download_completed_at'] = '2026-10-06T10:03:00Z';
        unset($package['final_download']['download_checksum']);
        $package['final_download']['download_checksum'] = SchooltoolAssessmentJson::digest($package['final_download']);
    } elseif ($change === 'collection time') {
        $package['records'][0]['email_collected_at'] = '2026-10-04T08:00:01Z';
    } elseif ($change === 'no secured inventory') {
        unset($package['final_download']);
    }
    $payload = ['package' => TeachingWorkJsonFixture::upload($package), 'pdfs' => [$updatedPdf]];
    $response = $this->postJson($url, $payload);
    expect($work->fresh()->getAttributes())->toBe($before);
    if ($change !== 'feedback') {
        $response->assertUnprocessable();

        return;
    }
    $preview = $response->assertOk()->assertJsonPath('preview.can_import', true)->json('preview');
    $this->postJson($url, $payload + ['apply' => true, 'hash' => $preview['hash']])->assertOk()->assertJsonPath('data.submission_check_status.complete', true);
    $status = $work->fresh()->status;
    $receipt = collect($status['assessment_json_imports'])->firstWhere('participant_id', $package['records'][0]['participant_id']);
    expect($receipt['history'])->toHaveCount(1);
    expect($receipt['history'][0]['record']['pdf']['sha256'])->toBe(hash_file('sha256', $originalPdf->getRealPath()));
    expect($status['submission_checks'][0]['check'])->toBe($status['submission_checks'][1]['check']);
    expect($status['assessment_json_packages'][0]['final_download'])->toBe($status['assessment_json_packages'][1]['final_download']);
})->with(['feedback', 'submission bytes', 'submission bytes with unchanged fingerprint', 'collection time', 'no secured inventory']);

/** @return array{package: array<string, mixed>, documents: string, folder: string, pdf_paths: string, pdfs: array} */
function inventoryAssessmentPayload(object $context, TeachingCourseWork $work, bool $includeHashes = true): array
{
    $package = TeachingWorkJsonFixture::withSubmissionCheck(jsonAssessmentForWork($context, $work), 'open');
    $package['submission_check']['deadline_at'] = '2026-10-09T18:00:00Z';
    unset($package['submission_check']['check_checksum']);
    $package['submission_check']['check_checksum'] = SchooltoolAssessmentJson::digest($package['submission_check']);
    $provision = TeachingWorkJsonFixture::provision($package);
    $text = json_encode($provision, JSON_THROW_ON_ERROR);
    $package = TeachingWorkJsonFixture::withAvailabilityCheck($package, hash('sha256', $text));
    if ($includeHashes) {
        $package = TeachingWorkJsonFixture::withSubmissionHashes($package);
    }
    $package['records'][0]['total_minor'] = 495;
    $package['records'][0]['criteria'][0]['earned_minor'] = 495;
    $work->update(['finish_until_date' => '2026-10-09', 'finish_until_time' => '20:00']);

    return ['package' => $package] + workFolderPayload([], ['Schooltool-Bereitstellung.json' => $text], false);
}

test('personal submission bindings allow assessment completion before the deadline without a new checkpoint', function () {
    $this->travelTo('2026-10-08T11:00:00Z');
    $work = prepareWorkDispatchImport($this);
    $payload = inventoryAssessmentPayload($this, $work);
    $package = $payload['package'];
    $payload['package'] = TeachingWorkJsonFixture::upload($package);
    $url = "/api/admin/teaching/course_works/{$work->id}/import-json";
    $hash = $this->postJson($url, $payload)->assertOk()->json('preview.hash');
    $this->postJson($url, $payload + ['apply' => true, 'hash' => $hash])->assertOk();
    $firstStatus = $work->fresh()->status;
    $firstReceipt = $firstStatus['assessment_json_imports'][0];
    $package['records'][1]['evaluation_state'] = 'complete';
    $package['records'][1]['total_minor'] = 465;
    $package['records'][1]['criteria'][0]['earned_minor'] = 465;
    $package['records'][1]['evaluation_note'] = 'Abgeschlossen';
    $package['records'][1]['comment'] = 'Endgültige Bewertung: 4,65 von 5.';
    $package['records'][1]['evaluation_completed_at'] = '2026-10-08T10:00:00Z';
    $package['records'][1]['source_fingerprint'] = hash('sha256', 'Genuine new evaluation completion proof');
    $pdf = workEvaluationPdf('Beurteilung_Bea.pdf');
    $package['records'][1]['pdf'] = ['filename' => $pdf->getClientOriginalName(), 'sha256' => hash_file('sha256', $pdf->getRealPath())];
    $payload['package'] = TeachingWorkJsonFixture::upload($package);
    $payload['pdfs'] = [$pdf];
    $before = $work->fresh()->getAttributes();

    $preview = $this->postJson($url, $payload)->assertOk()->assertJsonPath('preview.can_import', true)->json('preview');
    expect($work->fresh()->getAttributes())->toBe($before);
    $this->postJson($url, $payload + ['apply' => true, 'hash' => $preview['hash']])->assertOk()
        ->assertJsonPath('data.submission_check_status.complete', false)
        ->assertJsonPath('data.submission_check_status.checked_at', $package['submission_check']['checked_at']);
    $fresh = $work->fresh();
    expect((string) $fresh->groups[0]['points'][0]['points'])->toBe('4.95');
    expect((string) $fresh->groups[1]['points'][0]['points'])->toBe('4.65');
    expect($fresh->status['assessment_json_imports'][0])->toBe($firstReceipt);
    expect($fresh->status['assessment_json_imports'][1]['history'])->toHaveCount(1);
    expect($fresh->status['submission_checks'])->toBe($firstStatus['submission_checks']);
    expect($fresh->status['submission_checks'][0]['binding_kind'])->toBe('submission_sha256');
    $beforeRepeat = $fresh->getAttributes();
    $hash = $this->postJson($url, $payload)->assertOk()->json('preview.hash');
    $this->postJson($url, $payload + ['apply' => true, 'hash' => $hash])->assertOk();
    expect($work->fresh()->getAttributes())->toBe($beforeRepeat);
});

test('personal submission bindings reject unreviewed inventory collection identity and format changes atomically', function (string $change) {
    $this->travelTo('2026-10-08T11:00:00Z');
    $work = prepareWorkDispatchImport($this);
    $payload = inventoryAssessmentPayload($this, $work);
    $package = $payload['package'];
    $payload['package'] = TeachingWorkJsonFixture::upload($package);
    $url = "/api/admin/teaching/course_works/{$work->id}/import-json";
    $hash = $this->postJson($url, $payload)->assertOk()->json('preview.hash');
    $this->postJson($url, $payload + ['apply' => true, 'hash' => $hash])->assertOk();
    $before = $work->fresh()->getAttributes();
    switch ($change) {
        case 'changed file': $package['records'][1]['submission_sha256'][0] = str_repeat('f', 64);
            break;
        case 'removed file': array_pop($package['records'][1]['submission_sha256']);
            break;
        case 'collection': $package['records'][1]['email_collected_at'] = '2026-10-05T10:00:00Z';
            break;
        case 'identity': $package['records'][1]['identity']['class_name'] = 'OTHER';
            break;
        case 'legacy downgrade':
            foreach ($package['records'] as &$record) {
                unset($record['submission_sha256']);
            }
            unset($record);
            break;
        case 'saved inventory changed':
            $status = $work->fresh()->status;
            $status['assessment_json_imports'][1]['record']['submission_sha256'][0] = str_repeat('f', 64);
            $work->update(['status' => $status]);
            $before = $work->fresh()->getAttributes();
            $this->getJson("/api/admin/teaching/course_works/{$work->id}")->assertOk()->assertJsonPath('data.submission_check_status.checked_at', null);
            break;
    }
    $payload['package'] = TeachingWorkJsonFixture::upload($package);

    $this->postJson($url, $payload)->assertUnprocessable();
    expect($work->fresh()->getAttributes())->toBe($before);
})->with(['changed file', 'removed file', 'collection', 'identity', 'legacy downgrade', 'saved inventory changed']);

test('historical submission bindings change only with a newer checkpoint and retain the original binding history', function () {
    $this->travelTo('2026-10-08T11:00:00Z');
    $work = prepareWorkDispatchImport($this);
    $payload = inventoryAssessmentPayload($this, $work, false);
    $legacy = $payload['package'];
    $payload['package'] = TeachingWorkJsonFixture::upload($legacy);
    $url = "/api/admin/teaching/course_works/{$work->id}/import-json";
    $hash = $this->postJson($url, $payload)->assertOk()->json('preview.hash');
    $this->postJson($url, $payload + ['apply' => true, 'hash' => $hash])->assertOk();
    $status = $work->fresh()->status;
    unset($status['submission_checks'][0]['binding_kind']);
    $work->update(['status' => $status]);
    $historical = $status['submission_checks'][0];
    $this->getJson("/api/admin/teaching/course_works/{$work->id}")->assertOk()->assertJsonPath('data.submission_check_status.checked_at', $legacy['submission_check']['checked_at']);
    $package = TeachingWorkJsonFixture::withSubmissionHashes($legacy);
    $payload['package'] = TeachingWorkJsonFixture::upload($package);
    $this->postJson($url, $payload)->assertUnprocessable()->assertJsonValidationErrors('package');
    expect($work->fresh()->status['submission_checks'])->toBe([$historical]);
    $package['submission_check']['checked_at'] = '2026-10-06T10:02:00Z';
    unset($package['submission_check']['check_checksum']);
    $package['submission_check']['check_checksum'] = SchooltoolAssessmentJson::digest($package['submission_check']);
    $payload['package'] = TeachingWorkJsonFixture::upload($package);

    $hash = $this->postJson($url, $payload)->assertOk()->json('preview.hash');
    $this->postJson($url, $payload + ['apply' => true, 'hash' => $hash])->assertOk();
    $checks = $work->fresh()->status['submission_checks'];
    expect($checks)->toHaveCount(2);
    expect($checks[0])->toBe($historical);
    expect($checks[1]['binding_kind'])->toBe('submission_sha256');
    $this->getJson("/api/admin/teaching/course_works/{$work->id}")->assertOk()->assertJsonPath('data.submission_check_status.checked_at', '2026-10-06T10:02:00Z');
    $payload['package'] = TeachingWorkJsonFixture::upload($legacy);
    $this->postJson($url, $payload)->assertUnprocessable();
});

test('JSON submission checkpoint preserves history rejects older proofs and requires a fresh proof for changed submissions', function () {
    $work = prepareWorkDispatchImport($this);
    $package = TeachingWorkJsonFixture::withSubmissionCheck(jsonAssessmentForWork($this, $work));
    $work->update(['finish_until_date' => '2026-10-06', 'finish_until_time' => '12:00']);
    $url = "/api/admin/teaching/course_works/{$work->id}/import-json";
    $apply = function (array $data) use ($url): void {
        $payload = ['package' => TeachingWorkJsonFixture::upload($data)];
        $hash = $this->postJson($url, $payload)->assertOk()->json('preview.hash');
        $this->postJson($url, $payload + ['apply' => 1, 'hash' => $hash])->assertOk();
    };
    $apply($package);
    $changed = $package;
    $changed['records'][0]['source_fingerprint'] = str_repeat('b', 64);
    $this->postJson($url, ['package' => TeachingWorkJsonFixture::upload($changed)])->assertUnprocessable();
    unset($changed['submission_check']);
    $apply($changed);
    $this->getJson("/api/admin/teaching/course_works/{$work->id}")->assertOk()->assertJsonPath('data.submission_check_status.complete', false);
    $changed['submission_check'] = $package['submission_check'];
    $changed['submission_check']['checked_at'] = $changed['submission_check']['completed_at'] = '2026-10-06T10:02:00Z';
    foreach ($changed['submission_check']['coverage'] as &$coverage) {
        $coverage['end_at'] = '2026-10-06T10:02:00Z';
    }
    unset($coverage, $changed['submission_check']['check_checksum']);
    $changed['submission_check']['check_checksum'] = SchooltoolAssessmentJson::digest($changed['submission_check']);
    $apply($changed);
    expect($work->fresh()->status['submission_checks'])->toHaveCount(2);
    $this->getJson("/api/admin/teaching/course_works/{$work->id}")->assertOk()->assertJsonPath('data.submission_check_status.complete', true);
    $this->postJson($url, ['package' => TeachingWorkJsonFixture::upload($package)])->assertUnprocessable();
    expect($work->fresh()->status['submission_checks'])->toHaveCount(2);
});

test('JSON folder previews and imports original dispatch evidence atomically and idempotently', function () {
    Mail::fake();
    Notification::fake();
    $work = prepareWorkDispatchImport($this);
    $package = jsonAssessmentForWork($this, $work);
    $folder = '2026-10-04_Test';
    $text = TeachingWorkDispatchFixture::officeResultsText();
    $documents = [['path' => $folder.'/Versand/Ergebnisse/Versand_2026-10-04_02-12-33/Versandprotokoll.txt', 'text' => $text]];
    $payload = ['package' => TeachingWorkJsonFixture::upload($package), 'folder' => $folder, 'documents' => json_encode($documents, JSON_THROW_ON_ERROR)];
    $url = "/api/admin/teaching/course_works/{$work->id}/import-json";
    $preview = $this->postJson($url, $payload)->assertOk()->json('preview');
    expect($preview['dispatches'][0]['purpose'])->toBe('results')
        ->and($work->fresh()->status['dispatch_logs'] ?? [])->toBe([])
        ->and($work->fresh()->status['assessment_json_imports'] ?? [])->toBe([]);
    $changed = $payload;
    $changed['documents'] = json_encode([array_replace($documents[0], ['text' => $text."\n"])], JSON_THROW_ON_ERROR);
    $this->postJson($url, $changed + ['apply' => true, 'hash' => $preview['hash']])->assertConflict();
    $this->postJson($url, $payload + ['apply' => true, 'hash' => $preview['hash']])->assertOk();
    $status = $work->fresh()->status;
    expect($status['dispatch_logs'])->toHaveCount(1)
        ->and($status['dispatch_notifications'])->toHaveCount(1)
        ->and($status['dispatch_notifications'][0]['purpose'])->toBe('results')
        ->and($status['dispatch_notifications'][0]['student_id'])->toBe($this->student->id)
        ->and(Storage::disk('local')->get($status['dispatch_logs'][0]['file_path']))->toBe($text);
    $preview = $this->postJson($url, $payload)->assertOk()->json('preview');
    $this->postJson($url, $payload + ['apply' => true, 'hash' => $preview['hash']])->assertOk();
    expect($work->fresh()->status['dispatch_logs'])->toHaveCount(1)
        ->and($work->fresh()->status['dispatch_notifications'])->toHaveCount(1);
    Mail::assertNothingSent();
    Notification::assertNothingSent();
});

test('JSON folder native Office task evidence requires actual attachments and matching send state', function (string $case) {
    Mail::fake();
    Notification::fake();
    $work = prepareWorkDispatchImport($this);
    $package = jsonAssessmentForWork($this, $work);
    $text = TeachingWorkDispatchFixture::nativeOfficeTasksText(1);
    $metadata = json_decode(substr($text, strpos($text, '{')), true, flags: JSON_THROW_ON_ERROR);
    $row = &$metadata['Empfaenger'][0];
    switch ($case) {
        case 'explicit no attachments':
            $row['Tatsaechliche_Anhaenge'] = $row['Office_Zustand']['Attachments'] = [];
            $row['Office_Zustand']['AttachmentsVerified'] = 0;
            break;
        case 'planned only': unset($row['Tatsaechliche_Anhaenge']);
            break;
        case 'wrong hash': $row['Tatsaechliche_Anhaenge'][0]['SHA256'] = str_repeat('c', 64);
            break;
        case 'wrong sender': $row['From'] = 'other@example.test';
            break;
        case 'missing store': unset($row['Office_Zustand']['SentStoreID']);
            break;
        case 'unconfirmed': $row['Office_Zustand']['SentConfirmed'] = false;
            break;
        case 'contradictory entry': $row['SentEntryID'] = 'OTHER';
            break;
    }
    unset($row);
    $text = substr($text, 0, strpos($text, '{')).json_encode($metadata, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
    $folder = '2026-10-04_Test';
    $payload = ['package' => TeachingWorkJsonFixture::upload($package), 'folder' => $folder,
        'documents' => json_encode([['path' => $folder.'/Versand/Aufgaben/Versand_2026-10-04_14-24-08/Versandprotokoll.txt', 'text' => $text]], JSON_THROW_ON_ERROR)];
    $url = "/api/admin/teaching/course_works/{$work->id}/import-json";
    $preview = $this->postJson($url, $payload)->assertOk()->json('preview');
    expect($preview['can_import'])->toBeTrue()
        ->and($preview['dispatches'][0]['purpose'])->toBe('tasks')
        ->and($preview['dispatches'][0]['rows'][0]['accepted'])->toBe(in_array($case, ['confirmed', 'explicit no attachments'], true));
    $this->postJson($url, $payload + ['apply' => true, 'hash' => $preview['hash']])->assertOk();
    $status = $work->fresh()->status;
    expect($status['dispatch_notifications'])->toHaveCount(in_array($case, ['confirmed', 'explicit no attachments'], true) ? 1 : 0)
        ->and(Storage::disk('local')->get($status['dispatch_logs'][0]['file_path']))->toBe($text);
    if ($case === 'confirmed') {
        expect($status['dispatch_notifications'][0]['purpose'])->toBe('tasks');
    }
    Mail::assertNothingSent();
    Notification::assertNothingSent();
})->with(['confirmed', 'explicit no attachments', 'planned only', 'wrong hash', 'wrong sender', 'missing store', 'unconfirmed', 'contradictory entry']);

test('JSON folder Office Schooltool results preserve eleven individual notification times without a teacher mail', function () {
    Mail::fake();
    Notification::fake();
    $work = prepareWorkDispatchImport($this);
    $package = jsonAssessmentForWork($this, $work);
    $groups = $work->groups;
    $students = [$this->student, $this->openStudent];
    for ($index = 2; $index < 11; $index++) {
        $student = User::factory()->create(['school_id' => $this->school->id, 'first_name' => 'Student', 'last_name' => (string) $index,
            'schoolclass' => '1A', 'email' => "student{$index}@example.test"]);
        $this->course->teachingCourseStudents()->create(['user_id' => $student->id]);
        $groups[] = ['student_ids' => [$student->id], 'name' => 'Gruppe 1'];
        $students[] = $student;
    }
    $work->update(['groups' => $groups]);
    app(TeachingCourseWorkEntrySyncService::class)->syncWork($work);
    $text = TeachingWorkDispatchFixture::officeSchooltoolResultsText();
    $folder = '2026-10-08_Test';
    $payload = ['package' => TeachingWorkJsonFixture::upload($package), 'folder' => $folder,
        'documents' => json_encode([['path' => $folder.'/Versand/Ergebnisse/Versand_2026-10-08_20-08-00/Versandprotokoll.txt', 'text' => $text]], JSON_THROW_ON_ERROR)];
    $url = "/api/admin/teaching/course_works/{$work->id}/import-json";
    $preview = $this->postJson($url, $payload)->assertOk()->json('preview');
    expect($preview['can_import'])->toBeTrue()->and($preview['dispatches'][0]['rows'])->toHaveCount(11);
    foreach ($preview['dispatches'][0]['rows'] as $index => $row) {
        expect($row['student_id'])->toBe($students[$index]->id)->and($row['accepted'])->toBeTrue()
            ->and($row['sent_at'])->toBe(sprintf('2026-10-08T18:10:%02d.338Z', 5 + $index * 3));
    }
    $this->postJson($url, $payload + ['apply' => true, 'hash' => $preview['hash']])->assertOk();
    $status = $work->fresh()->status;
    expect($status['dispatch_notifications'])->toHaveCount(11)->and($status['dispatch_attempts'])->toBe([])
        ->and(Storage::disk('local')->get($status['dispatch_logs'][0]['file_path']))->toBe($text);
    foreach ($status['dispatch_notifications'] as $index => $row) {
        expect($row['student_id'])->toBe($students[$index]->id)->and($row['purpose'])->toBe('results')
            ->and($row['sent_at'])->toBe(sprintf('2026-10-08T18:10:%02d.338Z', 5 + $index * 3));
    }
    Mail::assertNothingSent();
    Notification::assertNothingSent();
});

test('dispatch precision retains exact Office fractions and rejects fractional confirmation contradictions', function (string $fraction, string $expected, bool $matching) {
    $work = prepareWorkDispatchImport($this);
    $text = TeachingWorkDispatchFixture::nativeOfficeTasksText(1);
    $metadata = json_decode(substr($text, strpos($text, '{')), true, flags: JSON_THROW_ON_ERROR);
    $metadata['Empfaenger'][0]['Providerzeit'] = '2026-10-04T15:36:20'.$fraction.'+02:00';
    $metadata['Empfaenger'][0]['Office_Zustand']['SentOn'] = $matching
        ? $metadata['Empfaenger'][0]['Providerzeit'] : '2026-10-04T15:36:20.3680000+02:00';
    $text = substr($text, 0, strpos($text, '{')).json_encode($metadata, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);

    $preview = $this->postJson("/api/admin/teaching/course_works/{$work->id}/import-dispatch", [
        'protocol' => UploadedFile::fake()->createWithContent('Versandprotokoll.txt', $text), 'purpose' => 'tasks',
    ])->assertOk()->json('preview');

    expect($preview['rows'][0]['accepted'])->toBe($matching)
        ->and($preview['rows'][0]['sent_at'])->toBe($matching ? '2026-10-04T13:36:20'.$expected.'Z' : null)
        ->and($work->fresh()->status)->toBe(['manual' => 'Keep']);
})->with([
    'seconds' => ['', '', true], 'Office trailing zero' => ['.3670000', '.367', true],
    'microseconds' => ['.123456', '.123456', true], 'seven meaningful digits' => ['.1234567', '.1234567', true],
    'zero fraction' => ['.0000000', '', true], 'fraction contradiction' => ['.3670000', '.367', false],
]);

test('dispatch precision selects the latest exact provider instant across different fraction lengths', function (string $first, string $second) {
    $work = prepareWorkDispatchImport($this);
    $recipients = array_slice(TeachingWorkDispatchFixture::recipients(), 0, 2);
    foreach ($recipients as $index => &$recipient) {
        $recipient['Betreff'] = 'Leistungsfeststellung E-Mails – INF 1';
        $recipient['Providerzeit'] = '2026-10-04T13:36:20'.($index === 0 ? $first : $second).'Z';
        $recipient['HTTPStatus'] = '200';
        $recipient['Status'] = 'Postmark-API-Annahme bestätigt';
    }
    unset($recipient);

    $preview = $this->postJson("/api/admin/teaching/course_works/{$work->id}/import-dispatch", [
        'protocol' => TeachingWorkDispatchFixture::upload($recipients, ['Versandzweck' => 'Aufgabenversand']), 'purpose' => 'tasks',
    ])->assertOk()->json('preview');

    expect(array_column($preview['rows'], 'accepted'))->toBe([true, true])
        ->and($preview['log_info']['dispatch_at'])->toBe('2026-10-04T13:36:20'.$second.'Z');
})->with([['', '.367'], ['.3', '.367'], ['.1234567', '.1234568']]);

test('dispatch precision binds exact availability and upgrades only the same archived original idempotently', function () {
    $this->travelTo('2026-10-07T11:00:00Z');
    $work = prepareWorkDispatchImport($this);
    $package = TeachingWorkJsonFixture::withSubmissionCheck(jsonAssessmentForWork($this, $work));
    $provision = TeachingWorkJsonFixture::provision($package);
    $provision['events'][0]['participant_ids'] = [$package['records'][1]['participant_id']];
    unset($provision['provision_checksum']);
    $provision['provision_checksum'] = SchooltoolAssessmentJson::digest($provision);
    $release = json_encode($provision, JSON_THROW_ON_ERROR);
    $mail = TeachingWorkDispatchFixture::nativeOfficeTasksText(1);
    $metadata = json_decode(substr($mail, strpos($mail, '{')), true, flags: JSON_THROW_ON_ERROR);
    $metadata['Empfaenger'][0]['Providerzeit'] = $metadata['Empfaenger'][0]['Office_Zustand']['SentOn'] = '2026-10-04T15:36:20.3670000+02:00';
    $mail = substr($mail, 0, strpos($mail, '{')).json_encode($metadata, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
    $package = TeachingWorkJsonFixture::withAvailabilityCheck($package, hash('sha256', $release));
    $person = &$package['submission_check']['participants'][0];
    $person['available_at'] = '2026-10-04T13:36:20.367000Z';
    $person['availability_method'] = 'email_dispatch';
    $person['availability_evidence_sha256'] = [hash('sha256', $mail)];
    $person['evidence_sha256'][] = hash('sha256', $mail);
    unset($person, $package['submission_check']['check_checksum']);
    $package['submission_check']['check_checksum'] = SchooltoolAssessmentJson::digest($package['submission_check']);
    $work->update(['finish_until_date' => '2026-10-06', 'finish_until_time' => '12:00']);
    $payload = workFolderPayload([], ['Schooltool-Bereitstellung.json' => $release,
        'Versand/Aufgaben/Versand_2026-10-04_15-36-20/Versandprotokoll.txt' => $mail], false)
        + ['package' => TeachingWorkJsonFixture::upload($package)];
    $url = "/api/admin/teaching/course_works/{$work->id}/import-json";
    $preview = $this->postJson($url, $payload)->assertOk()->assertJsonPath('preview.can_import', true)->json('preview');
    expect($preview['dispatches'][0]['rows'][0]['sent_at'])->toBe('2026-10-04T13:36:20.367Z');
    $this->postJson($url, $payload + ['apply' => true, 'hash' => $preview['hash']])->assertOk();
    $legacyStatus = $work->fresh()->status;
    $legacyStatus['dispatch_notifications'][0]['sent_at'] = '2026-10-04T13:36:20Z';
    $work->update(['status' => $legacyStatus]);

    $changedMail = $mail."\n";
    $conflict = $this->postJson("/api/admin/teaching/course_works/{$work->id}/import-dispatch", [
        'protocol' => UploadedFile::fake()->createWithContent('Versandprotokoll.txt', $changedMail), 'purpose' => 'tasks',
    ])->assertOk()->json('preview');
    expect($conflict['can_import'])->toBeFalse()->and($conflict['rows'][0]['status'])->toContain('Providerkennung');
    expect($work->fresh()->status)->toBe($legacyStatus);

    foreach (['2026-10-04T13:36:19Z', '2026-10-04T13:36:20.368Z'] as $contradictoryTime) {
        $contradictoryStatus = $legacyStatus;
        $contradictoryStatus['dispatch_notifications'][0]['sent_at'] = $contradictoryTime;
        $work->update(['status' => $contradictoryStatus]);
        $conflict = $this->postJson("/api/admin/teaching/course_works/{$work->id}/import-dispatch", [
            'protocol' => UploadedFile::fake()->createWithContent('Versandprotokoll.txt', $mail), 'purpose' => 'tasks',
        ])->assertOk()->json('preview');
        expect($conflict['can_import'])->toBeFalse()->and($work->fresh()->status)->toBe($contradictoryStatus);
    }
    $work->update(['status' => $legacyStatus]);

    $preview = $this->postJson($url, $payload)->assertOk()->assertJsonPath('preview.can_import', true)->json('preview');
    expect($work->fresh()->status)->toBe($legacyStatus);
    $this->postJson($url, $payload + ['apply' => true, 'hash' => $preview['hash']])->assertOk();
    $status = $work->fresh()->status;
    expect($status['dispatch_notifications'])->toHaveCount(1)
        ->and($status['dispatch_notifications'][0]['sent_at'])->toBe('2026-10-04T13:36:20.367Z')
        ->and($status['dispatch_logs'])->toHaveCount(2)
        ->and(Storage::disk('local')->get(collect($status['dispatch_logs'])->firstWhere('origin', 'dispatch_import')['file_path']))->toBe($mail);
    $preview = $this->postJson($url, $payload)->assertOk()->json('preview');
    $this->postJson($url, $payload + ['apply' => true, 'hash' => $preview['hash']])->assertOk();
    expect($work->fresh()->status)->toBe($status);
});

test('JSON folder accepted late submission replaces an absence zero and preserves other grades and original Office notifications', function () {
    $this->travelTo('2026-10-08T22:00:00Z');
    Mail::fake();
    Notification::fake();
    $work = prepareWorkDispatchImport($this);
    $package = jsonAssessmentForWork($this, $work);
    $received = $package['records'][0];
    $other = $received;
    $other['participant_id'] = 'FICTION-002';
    $other['identity']['first_name'] = 'Bea';
    $other['identity']['last_name'] = 'Beta';
    $other['total_minor'] = $other['criteria'][0]['earned_minor'] = 300;
    $other['source_fingerprint'] = str_repeat('c', 64);
    $package['records'][] = $other;
    $package = TeachingWorkJsonFixture::withFinalDownload($package);
    $work->update(['finish_until_date' => '2026-10-07', 'finish_until_time' => '12:00']);
    $text = TeachingWorkDispatchFixture::officeSchooltoolResultsText(2);
    $folder = '2026-10-08_Test';
    $payload = ['folder' => $folder, 'documents' => json_encode([
        ['path' => $folder.'/Versand/Ergebnisse/Versand_2026-10-08_20-08-00/Versandprotokoll.txt', 'text' => $text],
    ], JSON_THROW_ON_ERROR)];
    $url = "/api/admin/teaching/course_works/{$work->id}/import-json";
    $initial = $payload + ['package' => TeachingWorkJsonFixture::upload($package)];
    $preview = $this->postJson($url, $initial)->assertOk()->json('preview');
    $this->postJson($url, $initial + ['apply' => true, 'hash' => $preview['hash']])->assertOk();
    $work->refresh();
    expect($work->groups[0]['points'][0]['points'])->toBe('0.00');
    $otherGroup = $work->groups[1];
    $notifications = $work->status['dispatch_notifications'];

    $received['total_minor'] = $received['criteria'][0]['earned_minor'] = 440;
    $received['email_collected_at'] = '2026-10-08T19:39:28Z';
    $received['evaluation_completed_at'] = '2026-10-08T20:00:00Z';
    $received['submission_note'] = 'Nachreichung akzeptiert';
    $received['comment'] = '4,4 / 5 Punkte; kein Verspätungsabzug.';
    $received['source_fingerprint'] = str_repeat('d', 64);
    $package['records'][0] = $received;
    $package['final_download']['download_completed_at'] = '2026-10-08T19:40:00Z';
    $package['final_download']['participants'][0]['submission_sha256'] = [str_repeat('d', 64)];
    unset($package['final_download']['download_checksum']);
    $package['final_download']['download_checksum'] = SchooltoolAssessmentJson::digest($package['final_download']);
    $updated = $payload + ['package' => TeachingWorkJsonFixture::upload($package)];
    $preview = $this->postJson($url, $updated)->assertOk()->json('preview');
    expect($preview['can_import'])->toBeTrue()->and($preview['rows'][0]['total_minor'])->toBe(440)
        ->and($preview['rows'][0]['will_replace'])->toBeTrue()->and($preview['rows'][1]['will_replace'])->toBeFalse();
    $this->postJson($url, $updated + ['apply' => true, 'hash' => $preview['hash']])->assertOk();
    $work->refresh();
    expect((float) $work->groups[0]['points'][0]['points'])->toBe(4.4)
        ->and($work->groups[1])->toEqual($otherGroup)
        ->and($work->status['dispatch_notifications'])->toEqual($notifications)
        ->and(Storage::disk('local')->get($work->status['dispatch_logs'][0]['file_path']))->toBe($text);
    $repeat = $this->postJson($url, $updated)->assertOk()->json('preview');
    expect(collect($repeat['rows'])->every(fn (array $row): bool => ! $row['will_replace']))->toBeTrue();
    Mail::assertNothingSent();
    Notification::assertNothingSent();
});

test('personal corrected Office results preserve strict target and evidence checks', function (string $case) {
    Mail::fake();
    Notification::fake();
    $work = prepareWorkDispatchImport($this);
    $this->course->update(['title' => 'DGB - 1A - 2']);
    $work->update(['title' => $case === 'wrong work' ? 'Datenschutz' : ($case === 'singular title' ? 'E-Mail' : 'E-Mails')]);
    $package = jsonAssessmentForWork($this, $work);
    $text = TeachingWorkDispatchFixture::officeSchooltoolResultsText(1, 'Deine korrigierte Leistungsfeststellung E-Mails – 1A, Gruppe 2');
    $metadata = json_decode(substr($text, strpos($text, '{')), true, flags: JSON_THROW_ON_ERROR);
    $heading = substr($text, 0, strpos($text, '{'));
    unset($metadata['Bestaetigte_Schuelernachrichten'], $metadata['Bestaetigte_Lehrernachrichten']);
    $row = &$metadata['Empfaenger'][0];
    $row['Kurs'] = 'DGB - 1A - 2';
    $row['TatsaechlicheAnhaenge'] = [['Dateiname' => 'Ada.pdf', 'SHA256' => str_repeat('a', 64)]];
    $row['Office_Zustand']['Attachments'] = [['Name' => 'Ada.pdf', 'SHA256' => str_repeat('a', 64)]];
    $row['Office_Zustand']['AttachmentsVerified'] = 1;
    if ($case === 'wrong class' || $case === 'wrong group') {
        $row['Betreff'] = str_replace($case === 'wrong class' ? '1A' : 'Gruppe 2', $case === 'wrong class' ? '3B' : 'Gruppe 1', $row['Betreff']);
    } elseif ($case === 'wrong purpose') {
        $heading = str_replace('Ergebnisbenachrichtigung', 'Aufgabenversand', $heading);
        $metadata['Versandzweck'] = 'Aufgabenversand';
    } elseif ($case === 'wrong provider') {
        $heading = str_replace('Office/Outlook', 'Postmark', $heading);
        $metadata['Modus'] = 'Live-Versand (Postmark)';
    } elseif ($case === 'wrong recipient') {
        $row['To'] = $row['Office_Zustand']['To'] = 'other@example.test';
    } elseif ($case === 'different subject') {
        $row['Office_Zustand']['Subject'] = 'Another result';
    } elseif ($case === 'attachment mismatch') {
        $row['Office_Zustand']['Attachments'][0]['SHA256'] = str_repeat('b', 64);
    } elseif ($case === 'missing state') {
        unset($row['Office_Zustand']);
    } elseif ($case === 'Mailpit') {
        $row['Modus'] = 'Mailpit-Test';
    }
    unset($row);
    $text = $heading.json_encode($metadata, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
    $folder = '2026-10-04_Test';
    $payload = ['package' => TeachingWorkJsonFixture::upload($package), 'folder' => $folder, 'documents' => json_encode([
        ['path' => $folder.'/Versand/Ergebnisse/Versand_2026-10-09_09-18-24/Versandprotokoll.txt', 'text' => $text],
    ], JSON_THROW_ON_ERROR)];
    $url = "/api/admin/teaching/course_works/{$work->id}/import-json";
    $before = $work->fresh()->getAttributes();
    if (in_array($case, ['wrong work', 'wrong class', 'wrong group', 'wrong purpose', 'wrong provider'], true)) {
        $this->postJson($url, $payload)->assertUnprocessable();
    } else {
        $preview = $this->postJson($url, $payload)->assertOk()->json('preview');
        $accepted = in_array($case, ['valid', 'singular title'], true);
        expect($preview['dispatches'][0]['rows'][0]['accepted'])->toBe($accepted)
            ->and($preview['can_import'])->toBe($case !== 'wrong recipient');
        if ($accepted) {
            expect($preview['dispatches'][0]['rows'][0]['student_id'])->toBe($this->student->id);
            $this->postJson($url, $payload + ['apply' => true, 'hash' => $preview['hash']])->assertOk();
            expect($work->fresh()->status['dispatch_notifications'])->toHaveCount(1)
                ->and(Storage::disk('local')->get($work->fresh()->status['dispatch_logs'][0]['file_path']))->toBe($text);
            $repeat = $this->postJson($url, $payload)->assertOk()->json('preview');
            expect($repeat['dispatches'][0]['already_imported'])->toBeTrue();
        }
    }
    if (! in_array($case, ['valid', 'singular title'], true)) {
        expect($work->fresh()->getAttributes())->toBe($before);
    }
    Mail::assertNothingSent();
    Notification::assertNothingSent();
})->with(['valid', 'singular title', 'wrong work', 'wrong class', 'wrong group', 'wrong purpose', 'wrong provider', 'wrong recipient', 'different subject', 'attachment mismatch', 'missing state', 'Mailpit']);

test('JSON folder Office Schooltool result subjects retain provider purpose and evidence boundaries', function (string $case) {
    $work = prepareWorkDispatchImport($this);
    $package = jsonAssessmentForWork($this, $work);
    $text = TeachingWorkDispatchFixture::officeSchooltoolResultsText(1);
    $metadata = json_decode(substr($text, strpos($text, '{')), true, flags: JSON_THROW_ON_ERROR);
    $heading = substr($text, 0, strpos($text, '{'));
    unset($metadata['Bestaetigte_Schuelernachrichten'], $metadata['Bestaetigte_Lehrernachrichten']);
    $row = &$metadata['Empfaenger'][0];
    switch ($case) {
        case 'unquoted': $row['Betreff'] = $row['Office_Zustand']['Subject'] = 'Beurteilung zur Leistungsfeststellung E-Mails auf Schooltool';
            break;
        case 'straight quotes': $row['Betreff'] = $row['Office_Zustand']['Subject'] = 'Beurteilung zur Leistungsfeststellung "E-Mails" auf Schooltool';
            break;
        case 'malformed quotes': $row['Betreff'] = 'Beurteilung zur Leistungsfeststellung „E-Mails" auf Schooltool';
            break;
        case 'unknown subject': $row['Betreff'] = 'Die Beurteilung ist auf Schooltool verfügbar';
            break;
        case 'wrong purpose': $heading = str_replace('Ergebnisbenachrichtigung', 'Aufgabenversand', $heading);
            $metadata['Versandzweck'] = 'Aufgabenversand';
            break;
        case 'wrong provider': $heading = str_replace('Office/Outlook', 'Postmark', $heading);
            $metadata['Modus'] = 'Live-Versand (Postmark)';
            break;
        case 'wrong recipient': $row['To'] = $row['Office_Zustand']['To'] = 'other@example.test';
            break;
        case 'different time': $row['Office_Zustand']['SentOn'] = '2026-10-08T20:11:00+02:00';
            break;
        case 'missing state': unset($row['Office_Zustand']);
            break;
    }
    unset($row);
    $text = $heading.json_encode($metadata, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
    $folder = '2026-10-08_Test';
    $payload = ['package' => TeachingWorkJsonFixture::upload($package), 'folder' => $folder,
        'documents' => json_encode([['path' => $folder.'/Versand/Ergebnisse/Versand_2026-10-08_20-08-00/Versandprotokoll.txt', 'text' => $text]], JSON_THROW_ON_ERROR)];
    $url = "/api/admin/teaching/course_works/{$work->id}/import-json";
    if (in_array($case, ['malformed quotes', 'unknown subject', 'wrong purpose', 'wrong provider'], true)) {
        $this->postJson($url, $payload)->assertUnprocessable();
        expect($work->fresh()->status['dispatch_notifications'] ?? [])->toBe([]);

        return;
    }
    $preview = $this->postJson($url, $payload)->assertOk()->json('preview');
    expect($preview['can_import'])->toBe($case !== 'wrong recipient')
        ->and($preview['dispatches'][0]['rows'][0]['accepted'])->toBe(in_array($case, ['unquoted', 'straight quotes'], true));
    if ($case === 'wrong recipient') {
        $this->postJson($url, $payload + ['apply' => true, 'hash' => $preview['hash']])->assertUnprocessable();
    }
    expect($work->fresh()->status['dispatch_notifications'] ?? [])->toBe([]);
})->with(['unquoted', 'straight quotes', 'malformed quotes', 'unknown subject', 'wrong purpose', 'wrong provider', 'wrong recipient', 'different time', 'missing state']);

test('JSON folder Office results archive a separate teacher without marking a student notification', function () {
    Mail::fake();
    Notification::fake();
    $work = prepareWorkDispatchImport($this);
    $package = jsonAssessmentForWork($this, $work);
    $folder = '2026-10-04_Test';
    $text = TeachingWorkDispatchFixture::officeResultsWithTeacherText(1);
    $payload = ['package' => TeachingWorkJsonFixture::upload($package), 'folder' => $folder,
        'documents' => json_encode([['path' => $folder.'/Versand/Ergebnisse/Versand_2026-10-04_23-15-48/Versandprotokoll.txt', 'text' => $text]], JSON_THROW_ON_ERROR)];
    $url = "/api/admin/teaching/course_works/{$work->id}/import-json";
    $preview = $this->postJson($url, $payload)->assertOk()->json('preview');
    expect($preview['can_import'])->toBeTrue()
        ->and($preview['dispatches'][0]['rows'])->toHaveCount(2)
        ->and($preview['dispatches'][0]['rows'][1]['student_id'])->toBeNull()
        ->and($preview['dispatches'][0]['rows'][1]['accepted'])->toBeFalse();
    $this->postJson($url, $payload + ['apply' => true, 'hash' => $preview['hash']])->assertOk();
    $status = $work->fresh()->status;
    expect($status['dispatch_notifications'])->toHaveCount(1)
        ->and($status['dispatch_notifications'][0]['student_id'])->toBe($this->student->id)
        ->and($status['dispatch_logs'])->toHaveCount(1)
        ->and(Storage::disk('local')->get($status['dispatch_logs'][0]['file_path']))->toBe($text);
    Mail::assertNothingSent();
    Notification::assertNothingSent();
});

test('JSON folder Office results require confirmed send state and explicit verified attachment lists', function (string $case) {
    $work = prepareWorkDispatchImport($this);
    $package = jsonAssessmentForWork($this, $work);
    $text = TeachingWorkDispatchFixture::officeResultsText();
    $metadata = json_decode(substr($text, strpos($text, '{')), true, flags: JSON_THROW_ON_ERROR);
    if ($case === 'unconfirmed') {
        $metadata['Empfaenger'][0]['Office_Zustand']['SentConfirmed'] = false;
    } else {
        unset($metadata['Empfaenger'][0]['Anhaenge']);
    }
    $text = substr($text, 0, strpos($text, '{')).json_encode($metadata, JSON_THROW_ON_ERROR);
    $folder = '2026-10-04_Test';
    $payload = ['package' => TeachingWorkJsonFixture::upload($package), 'folder' => $folder,
        'documents' => json_encode([['path' => $folder.'/Versand/Ergebnisse/Versand_2026-10-04_02-12-33/Versandprotokoll.txt', 'text' => $text]], JSON_THROW_ON_ERROR)];
    $url = "/api/admin/teaching/course_works/{$work->id}/import-json";
    $preview = $this->postJson($url, $payload)->assertOk()->json('preview');
    $this->postJson($url, $payload + ['apply' => true, 'hash' => $preview['hash']])->assertOk();
    expect($work->fresh()->status['dispatch_logs'])->toHaveCount(1)
        ->and($work->fresh()->status['dispatch_notifications'])->toBe([]);
})->with(['unconfirmed', 'missing attachments']);

test('JSON folder blocks mismatched dispatch identities before applying assessments', function () {
    $work = prepareWorkDispatchImport($this);
    $package = jsonAssessmentForWork($this, $work);
    $recipients = TeachingWorkDispatchFixture::recipients();
    $recipients[0]['To'] = 'wrong@example.test';
    $folder = '2026-10-04_Test';
    $payload = ['package' => TeachingWorkJsonFixture::upload($package), 'folder' => $folder,
        'documents' => json_encode([['path' => $folder.'/Versand/Ergebnisse/Versand_2026-10-04_02-12-33/Versandprotokoll.txt', 'text' => TeachingWorkDispatchFixture::text($recipients)]], JSON_THROW_ON_ERROR)];
    $url = "/api/admin/teaching/course_works/{$work->id}/import-json";
    $preview = $this->postJson($url, $payload)->assertOk()->json('preview');
    expect($preview['can_import'])->toBeFalse();
    $this->postJson($url, $payload + ['apply' => true, 'hash' => $preview['hash']])->assertUnprocessable();
    expect($work->fresh()->status['assessment_json_imports'] ?? [])->toBe([])
        ->and($work->fresh()->status['dispatch_logs'] ?? [])->toBe([]);
});

test('JSON assessment event times retain version history and preserve open grades with idempotent receipts', function (string $nextState) {
    $work = prepareWorkEvaluationImport($this);
    $package = jsonAssessmentForWork($this, $work);
    $package['records'][0]['email_collected_at'] = '2026-10-06T21:50:00Z';
    $package['records'][0]['evaluation_completed_at'] = '2026-10-07T00:10:00Z';
    $url = "/api/admin/teaching/course_works/{$work->id}/import-json";
    $payload = ['package' => TeachingWorkJsonFixture::upload($package)];
    $preview = $this->postJson($url, $payload)->assertOk()->json('preview');
    expect($preview['rows'][0]['event_times']['email_collected_at'])->toBe('2026-10-06T21:50:00Z')
        ->and($work->fresh()->status['assessment_json_imports'] ?? [])->toBe([]);
    $this->postJson($url, $payload + ['apply' => true, 'hash' => $preview['hash']])->assertOk();
    $grades = $work->fresh()->groups;
    $previous = $work->fresh()->status['assessment_json_imports'][0];
    $record = &$package['records'][0];
    $record['evaluation_completed_at'] = null;
    unset($record['email_collected_at']);
    $record['evaluation_state'] = $nextState;
    if ($nextState !== 'complete') {
        $record['total_minor'] = null;
        $record['criteria'][0]['earned_minor'] = null;
    }
    if ($nextState === 'partial') {
        $package['rubric'][0]['maximum_minor'] = 300;
        $package['rubric'][] = ['criterion' => 'Weitere Prüfung', 'maximum_minor' => 200];
        $record['criteria'][0]['maximum_minor'] = 300;
        $record['criteria'][] = ['criterion' => 'Weitere Prüfung', 'maximum_minor' => 200, 'earned_minor' => 100, 'checkability' => 'checkable', 'reason' => 'Vorläufig'];
    }
    unset($record);
    $payload = ['package' => TeachingWorkJsonFixture::upload($package)];
    $preview = $this->postJson($url, $payload)->assertOk()->json('preview');
    expect($preview['rows'][0]['previous_event_times']['evaluation_completed_at'])->toBe('2026-10-07T00:10:00Z')
        ->and($preview['rows'][0]['event_times']['evaluation_completed_at'])->toBeNull();
    $this->postJson($url, $payload + ['apply' => true, 'hash' => $preview['hash']])->assertOk();
    $receipt = $work->fresh()->status['assessment_json_imports'][0];
    expect($receipt['record']['evaluation_completed_at'])->toBeNull()
        ->and($receipt['history'][0]['record']['evaluation_completed_at'])->toBe('2026-10-07T00:10:00Z')
        ->and($receipt['history'][0]['record']['email_collected_at'])->toBe('2026-10-06T21:50:00Z')
        ->and($receipt['history'][0]['record_checksum'])->toBe($previous['record_checksum'])
        ->and($work->fresh()->groups)->toBe($grades);
    $preview = $this->postJson($url, $payload)->assertOk()->json('preview');
    $this->postJson($url, $payload + ['apply' => true, 'hash' => $preview['hash']])->assertOk();
    expect($work->fresh()->status['assessment_json_imports'][0])->toBe($receipt);
    $package['records'][0]['email_collected_at'] = '2026-10-07T02:00:00Z';
    $changed = ['package' => TeachingWorkJsonFixture::upload($package)];
    $this->postJson($url, $changed + ['apply' => true, 'hash' => $preview['hash']])->assertConflict();
    $preview = $this->postJson($url, $changed)->assertOk()->json('preview');
    $this->postJson($url, $changed + ['apply' => true, 'hash' => $preview['hash']])->assertOk();
    expect($work->fresh()->status['assessment_json_imports'][0]['record']['email_collected_at'])->toBe('2026-10-07T02:00:00Z')
        ->and($work->fresh()->status['assessment_json_imports'][0]['history'])->toHaveCount(2)
        ->and($work->fresh()->groups)->toBe($grades);
})->with(['open', 'partial', 'complete']);

test('JSON assessment previews separately applies 475 hundredths and preserves manually corrected repeats', function () {
    $work = prepareWorkEvaluationImport($this);
    $package = jsonAssessmentForWork($this, $work);
    $url = "/api/admin/teaching/course_works/{$work->id}/import-json";
    $payload = ['package' => TeachingWorkJsonFixture::upload($package)];
    $before = $work->fresh()->groups;
    $preview = $this->postJson($url, $payload)->assertOk()->json('preview');
    expect($work->fresh()->groups)->toBe($before)
        ->and($preview['rows'][0]['total_minor'])->toBe(475)
        ->and($preview['rows'][0]['status'])->toBe('Neu');
    $this->postJson($url, $payload + ['apply' => true, 'hash' => $preview['hash']])->assertOk();
    expect((float) $work->fresh()->groups[0]['points'][0]['points'])->toBe(4.75)
        ->and($work->fresh()->groups[0]['comments'][0]['comment'])->toBe($package['records'][0]['comment']);
    $groups = $work->fresh()->groups;
    $groups[0]['points'][0]['points'] = 3.5;
    $groups[0]['grades'][0]['grade'] = '3.5';
    $work->update(['groups' => $groups]);
    app(TeachingCourseWorkEntrySyncService::class)->syncWork($work);
    $repeat = $this->postJson($url, $payload)->assertOk()->json('preview');
    expect($repeat['rows'][0]['status'])->toBe('Unverändert');
    $this->postJson($url, $payload + ['apply' => true, 'hash' => $repeat['hash']])->assertOk();
    expect($work->fresh()->groups[0]['points'][0]['points'])->toBe(3.5)
        ->and($work->fresh()->status['assessment_json_packages'])->toHaveCount(1);
    $package['records'][0]['total_minor'] = 450;
    $package['records'][0]['criteria'][0]['earned_minor'] = 450;
    $changed = ['package' => TeachingWorkJsonFixture::upload($package)];
    $next = $this->postJson($url, $changed)->assertOk()->json('preview');
    expect($next['rows'][0]['status'])->toBe('Aktualisierung');
    $this->postJson($url, $changed + ['apply' => true, 'hash' => $next['hash']])->assertOk();
    expect((float) $work->fresh()->groups[0]['points'][0]['points'])->toBe(4.50);
});

test('JSON assessment open and partial preserve points comments and personal PDFs', function (string $state) {
    $work = prepareWorkEvaluationImport($this);
    $package = jsonAssessmentForWork($this, $work);
    $pdf = workEvaluationPdf('frei benannter Bericht.pdf');
    $package['records'][0]['pdf'] = ['filename' => $pdf->getClientOriginalName(), 'sha256' => hash_file('sha256', $pdf->getRealPath())];
    $url = "/api/admin/teaching/course_works/{$work->id}/import-json";
    $payload = ['package' => TeachingWorkJsonFixture::upload($package), 'pdfs' => [$pdf]];
    $preview = $this->postJson($url, $payload)->assertOk()->json('preview');
    $this->postJson($url, $payload + ['apply' => true, 'hash' => $preview['hash']])->assertOk();
    $previous = $work->fresh()->groups;
    $previousPdfs = $work->fresh()->status['evaluation_pdfs'];
    $package['records'][0]['evaluation_state'] = $state;
    $package['records'][0]['total_minor'] = null;
    $package['records'][0]['comment'] = 'Vorläufiger Kommentar';
    $newPdf = workEvaluationPdf('vorlaeufig.pdf');
    $package['records'][0]['pdf'] = ['filename' => 'vorlaeufig.pdf', 'sha256' => hash_file('sha256', $newPdf->getRealPath())];
    $package['records'][0]['criteria'][0]['earned_minor'] = null;
    if ($state === 'partial') {
        $package['rubric'][0]['maximum_minor'] = 300;
        $package['rubric'][] = ['criterion' => 'Weitere Prüfung', 'maximum_minor' => 200];
        $package['records'][0]['criteria'][0]['maximum_minor'] = 300;
        $package['records'][0]['criteria'][] = ['criterion' => 'Weitere Prüfung', 'maximum_minor' => 200, 'earned_minor' => 100, 'checkability' => 'checkable', 'reason' => 'Vorläufig'];
    }
    $payload = ['package' => TeachingWorkJsonFixture::upload($package), 'pdfs' => [$newPdf]];
    $preview = $this->postJson($url, $payload)->assertOk()->json('preview');
    expect($preview['rows'][0]['will_replace'])->toBeFalse();
    $this->postJson($url, $payload + ['apply' => true, 'hash' => $preview['hash']])->assertOk();
    expect($work->fresh()->groups)->toBe($previous)
        ->and($work->fresh()->status['evaluation_pdfs'])->toBe($previousPdfs)
        ->and($work->fresh()->status['assessment_json_imports'][0]['record']['evaluation_state'])->toBe($state);
})->with(['open', 'partial']);

test('JSON assessment matches verified current Import116 fields without changing accounts', function () {
    $work = prepareWorkEvaluationImport($this);
    $package = jsonAssessmentForWork($this, $work);
    $this->student->update(['first_name' => 'Registered name', 'schoolclass' => null]);
    $import = Import116::factory()->create([
        'school_id' => $this->school->id, 'schoolyear_id' => $this->schoolyear->id,
        'user_id' => $this->student->id, 'first_name' => 'Ada', 'last_name' => 'Van Alpha', 'class' => '1A', 'import_user_id' => $this->admin->id,
    ]);
    $this->course->teachingCourseStudents()->where('user_id', $this->student->id)->update(['import116_id' => $import->id]);
    $url = "/api/admin/teaching/course_works/{$work->id}/import-json";
    $payload = ['package' => TeachingWorkJsonFixture::upload($package)];
    $preview = $this->postJson($url, $payload)->assertOk()->json('preview');
    expect($preview['can_import'])->toBeTrue();
    $this->postJson($url, $payload + ['apply' => true, 'hash' => $preview['hash']])->assertOk();
    expect($this->student->fresh()->schoolclass)->toBeNull()->and($this->student->fresh()->first_name)->toBe('Registered name');
    $import->update(['schoolyear_id' => $this->otherSchoolyear->id]);
    $this->postJson($url, $payload)->assertOk()->assertJsonPath('preview.can_import', false);
});

test('JSON assessment blocks incorrect identities groups IDs and duplicate targets atomically', function (string $case) {
    $work = prepareWorkEvaluationImport($this);
    $package = jsonAssessmentForWork($this, $work);
    if ($case === 'class') {
        $package['records'][0]['identity']['class_name'] = '3B';
    }
    if ($case === 'group') {
        $package['records'][0]['identity']['group_name'] = 'Andere Gruppe';
    }
    if ($case === 'id') {
        $package['records'][0]['identity']['schooltool_person_id'] = (string) $this->openStudent->id;
    }
    if ($case === 'canceled') {
        $this->course->teachingCourseStudents()->where('user_id', $this->student->id)->update(['canceled_at' => now()]);
    }
    if ($case === 'ambiguous') {
        $duplicate = User::factory()->create(['school_id' => $this->school->id, 'first_name' => 'Ada', 'last_name' => 'Van Alpha', 'schoolclass' => '1A']);
        $this->course->teachingCourseStudents()->create(['user_id' => $duplicate->id]);
    }
    if ($case === 'group work') {
        $groups = $work->groups;
        $groups[0]['use_individual_grades'] = false;
        $work->update(['groups' => $groups]);
    }
    $url = "/api/admin/teaching/course_works/{$work->id}/import-json";
    $payload = ['package' => TeachingWorkJsonFixture::upload($package)];
    $before = $work->fresh()->toArray();
    $preview = $this->postJson($url, $payload)->assertOk()->json('preview');
    expect($preview['can_import'])->toBeFalse();
    $this->postJson($url, $payload + ['apply' => true, 'hash' => $preview['hash']])->assertUnprocessable();
    expect($work->fresh()->toArray())->toBe($before);
})->with(['class', 'group', 'id', 'canceled', 'ambiguous', 'group work']);

test('JSON assessment rejects stale previews and wrong target maxima', function () {
    $work = prepareWorkEvaluationImport($this);
    $package = jsonAssessmentForWork($this, $work);
    $url = "/api/admin/teaching/course_works/{$work->id}/import-json";
    $payload = ['package' => TeachingWorkJsonFixture::upload($package)];
    $preview = $this->postJson($url, $payload)->assertOk()->json('preview');
    $work->update(['title' => 'Manuell geändert']);
    $this->postJson($url, $payload + ['apply' => true, 'hash' => $preview['hash']])->assertConflict();
    $this->course->teachingEntryArea->entryDefinitions()->update(['maximum_points' => 10]);
    $this->postJson($url, $payload)->assertUnprocessable();
});

test('JSON assessment checks PDF presence hash MIME and upload transport limits', function (string $case) {
    $work = prepareWorkEvaluationImport($this);
    $package = jsonAssessmentForWork($this, $work);
    $pdf = workEvaluationPdf('report.pdf');
    $package['records'][0]['pdf'] = ['filename' => 'report.pdf', 'sha256' => hash_file('sha256', $pdf->getRealPath())];
    $uploads = [$pdf];
    if ($case === 'missing') {
        $uploads = [];
    }
    if ($case === 'hash') {
        $package['records'][0]['pdf']['sha256'] = str_repeat('a', 64);
    }
    if ($case === 'mime') {
        $uploads = [UploadedFile::fake()->createWithContent('report.pdf', 'not a PDF')];
    }
    if ($case === 'transport') {
        $this->withServerVariables(['CONTENT_LENGTH' => 6291457]);
    }
    $this->postJson("/api/admin/teaching/course_works/{$work->id}/import-json", ['package' => TeachingWorkJsonFixture::upload($package), 'pdfs' => $uploads])->assertUnprocessable();
    expect($work->fresh()->status['assessment_json_imports'] ?? [])->toBe([])
        ->and(Storage::disk('local')->allFiles())->toBe([]);
})->with(['missing', 'hash', 'mime', 'transport']);

test('JSON assessment PDF failure rolls back all evaluations receipts and newly stored files', function (string $failure) {
    $work = prepareWorkEvaluationImport($this);
    $package = jsonAssessmentForWork($this, $work);
    $package['records'][0]['email_collected_at'] = '2026-10-06T21:50:00Z';
    $package['records'][0]['evaluation_completed_at'] = '2026-10-07T00:10:00Z';
    $pdfs = [workEvaluationPdf('overview.pdf'), workEvaluationPdf('personal.pdf')];
    $package['overview_pdf'] = ['filename' => 'overview.pdf', 'sha256' => hash_file('sha256', $pdfs[0]->getRealPath())];
    $package['records'][0]['pdf'] = ['filename' => 'personal.pdf', 'sha256' => hash_file('sha256', $pdfs[1]->getRealPath())];
    $payload = ['package' => TeachingWorkJsonFixture::upload($package), 'pdfs' => $pdfs];
    $url = "/api/admin/teaching/course_works/{$work->id}/import-json";
    $preview = $this->postJson($url, $payload)->assertOk()->json('preview');
    $before = $work->fresh()->toArray();
    $entries = TeachingCourseStudentEntry::where('teaching_course_work_id', $work->id)->get()->toArray();
    $disk = Storage::disk('local');
    if ($failure === 'scanner') {
        config(['schooltool.upload_scanner' => 'configured-scanner']);
        Process::fake(['*' => Process::sequence()->push(Process::result())->push(Process::result(exitCode: 1))]);
    } else {
        Storage::shouldReceive('disk')->with('local')->andReturn($mock = Mockery::mock($disk)->makePartial());
        $mock->shouldReceive('putFileAs')->once()->passthru()->ordered();
        $mock->shouldReceive('putFileAs')->once()->andReturn(false)->ordered();
    }
    $this->postJson($url, $payload + ['apply' => true, 'hash' => $preview['hash']])->assertUnprocessable();
    if ($failure === 'scanner') {
        Process::assertRanTimes(fn ($process) => ($process->command[0] ?? null) === 'configured-scanner', 2);
    }

    expect($work->fresh()->toArray())->toBe($before)
        ->and(TeachingCourseStudentEntry::where('teaching_course_work_id', $work->id)->get()->toArray())->toBe($entries)
        ->and($disk->allFiles())->toBe([]);
})->with(['storage', 'scanner']);

test('JSON assessment preserves immutable participant binding and protects receipts from manual updates', function () {
    $work = prepareWorkEvaluationImport($this);
    $package = jsonAssessmentForWork($this, $work);
    $url = "/api/admin/teaching/course_works/{$work->id}/import-json";
    $payload = ['package' => TeachingWorkJsonFixture::upload($package)];
    $preview = $this->postJson($url, $payload)->assertOk()->json('preview');
    $this->postJson($url, $payload + ['apply' => true, 'hash' => $preview['hash']])->assertOk();
    $receipts = $work->fresh()->status['assessment_json_imports'];
    $this->putJson("/api/admin/teaching/course_works/{$work->id}", ['status' => ['assessment_json_imports' => [], 'assessment_json_packages' => []]])->assertOk();
    expect($work->fresh()->status['assessment_json_imports'])->toBe($receipts);
    $package['records'][0]['identity']['first_name'] = 'Bea';
    $package['records'][0]['identity']['last_name'] = 'Beta';
    $next = $this->postJson($url, ['package' => TeachingWorkJsonFixture::upload($package)])->assertOk()->json('preview');
    expect($next['can_import'])->toBeFalse()->and($next['rows'][0]['status'])->toContain('umgehängt');
});

test('JSON assessment rejects unauthorized or foreign school access before any changes', function (string $actor) {
    $work = prepareWorkEvaluationImport($this);
    $package = jsonAssessmentForWork($this, $work);
    $user = $actor === 'student' ? $this->student : User::factory()->create(['school_id' => $this->otherSchool->id, 'schoolyear_id' => $this->otherSchoolyear->id])->assignRole('teacher');
    $this->actingAs($user, 'sanctum');
    $this->postJson("/api/admin/teaching/course_works/{$work->id}/import-json", ['package' => TeachingWorkJsonFixture::upload($package)])->assertForbidden();
    expect($work->fresh()->status['assessment_json_imports'] ?? [])->toBe([]);
})->with(['student', 'foreign school']);

test('JSON assessment detects concurrent participant changes and does not create missing accounts', function () {
    $work = prepareWorkEvaluationImport($this);
    $package = jsonAssessmentForWork($this, $work);
    $url = "/api/admin/teaching/course_works/{$work->id}/import-json";
    $payload = ['package' => TeachingWorkJsonFixture::upload($package)];
    $preview = $this->postJson($url, $payload)->assertOk()->json('preview');
    $this->openStudent->update(['first_name' => 'Verändert']);
    $this->postJson($url, $payload + ['apply' => true, 'hash' => $preview['hash']])->assertConflict();
    $users = User::count();
    $this->course->teachingCourseStudents()->create(['user_id' => null]);
    $preview = $this->postJson($url, $payload)->assertOk()->json('preview');
    $this->postJson($url, $payload + ['apply' => true, 'hash' => $preview['hash']])->assertOk();
    expect(User::count())->toBe($users);
});

test('JSON assessment individual work binds group name to the course and uses only existing users', function () {
    $work = prepareWorkEvaluationImport($this);
    $package = TeachingWorkJsonFixture::package();
    $package['records'][0]['identity']['class_name'] = '1A';
    $package['records'][0]['identity']['group_name'] = $this->course->title;
    $package['records'][0]['identity']['schooltool_person_id'] = (string) $this->student->id;
    $this->course->teachingCourseStudents()->create(['user_id' => null]);
    $users = User::count();
    $url = "/api/admin/teaching/course_works/{$work->id}/import-json";
    $payload = ['package' => TeachingWorkJsonFixture::upload($package)];
    $preview = $this->postJson($url, $payload)->assertOk()->json('preview');
    expect($preview['can_import'])->toBeTrue()->and($preview['rows'][0]['target']['group_name'])->toBe($this->course->title);
    $this->postJson($url, $payload + ['apply' => true, 'hash' => $preview['hash']])->assertOk();
    expect((float) $work->fresh()->groups[0]['points'][0]['points'])->toBe(4.75)
        ->and(User::count())->toBe($users);
});

beforeEach(function () {
    $this->freezeTime();
});

test('work completion override persists both directions only for the selected work and preserves evidence', function () {
    $work = prepareWorkDispatchImport($this);
    $history = ['manual' => 'Keep',
        'dispatch_notifications' => [['student_id' => $this->student->id, 'purpose' => 'results', 'sent_at' => '2026-10-02T10:00:00Z']],
        'assessment_json_imports' => [], 'folder_imported_at' => '2026-10-02T10:00:00Z',
        'portal_submissions' => [['student_id' => $this->student->id, 'name' => 'Beispiel.pdf']],
        'final_deadline_sync_pending' => true];
    $work->update(['status' => $history, 'finish_until_date' => '2026-10-05', 'finish_until_time' => '18:00']);
    $otherWork = TeachingCourseWork::factory()->create(['teaching_course_id' => $this->course->id, 'status' => ['manual' => 'Other']]);
    $url = "/api/admin/teaching/course_works/{$work->id}";
    $groups = $this->getJson($url)->assertOk()->json('data.groups');
    $entries = fn () => TeachingCourseStudentEntry::where('teaching_course_work_id', $work->id)->orderBy('id')->get()->toArray();
    $savedEntries = $entries();
    $groupRows = $work->teachingCourseWorkGroupStudents()->orderBy('id')->pluck('id')->all();
    expect($savedEntries)->not->toBeEmpty();
    expect($groupRows)->not->toBeEmpty();
    Http::fake();
    Mail::fake();
    Notification::fake();
    Queue::fake();

    foreach ([true, false] as $complete) {
        $this->putJson($url, ['completion_override' => $complete])->assertOk()
            ->assertJsonPath('data.status.completion_override', $complete)
            ->assertJsonPath('data.automation_enabled', true)
            ->assertJsonPath('data.finish_until_date', '2026-10-05')
            ->assertJsonPath('data.finish_until_time', '18:00')
            ->assertJsonPath('data.groups', $groups);
        $overview = $this->getJson("/api/admin/teaching/course_works?course_id={$this->course->id}")->assertOk();
        expect(collect($overview->json('data'))->firstWhere('id', $work->id)['status']['completion_override'])->toBe($complete);
        $table = $this->getJson("/api/admin/teaching/course_student_entries?course_id={$this->course->id}&include_table_data=1")->assertOk();
        expect(collect($table->json('course_works'))->firstWhere('id', $work->id)['status']['completion_override'])->toBe($complete);
        expect($work->fresh()->status)->toEqual($history + ['completion_override' => $complete]);
        expect($entries())->toEqual($savedEntries);
        expect($work->teachingCourseWorkGroupStudents()->orderBy('id')->pluck('id')->all())->toBe($groupRows);
    }

    Http::assertNothingSent();
    Mail::assertNothingOutgoing();
    Notification::assertNothingSent();
    Queue::assertNothingPushed();
    $this->putJson($url, ['status' => ['completion_override' => true]])->assertOk()
        ->assertJsonPath('data.status.completion_override', false);
    expect($otherWork->fresh()->status)->toBe(['manual' => 'Other']);
});

test('work completion override rejects invalid input without changing the saved state', function () {
    $work = prepareWorkDispatchImport($this);
    $status = $work->status;
    $this->putJson("/api/admin/teaching/course_works/{$work->id}", ['completion_override' => 'invalid'])
        ->assertUnprocessable()->assertJsonValidationErrors('completion_override');
    expect($work->fresh()->status)->toBe($status);
});

test('manual workflow completion persists reversibly without sending mail or changing evidence', function (string $field) {
    $work = prepareWorkDispatchImport($this);
    $history = ['automation_enabled' => true, 'manual' => 'Keep', 'dispatch_notifications' => [],
        'dispatch_logs' => [], 'submission_checks' => [], 'assessment_json_imports' => [],
        'assessment_json_packages' => [], 'folder_imported_at' => '2026-10-02T10:00:00Z'];
    $work->update(['status' => $history]);
    $otherWork = TeachingCourseWork::factory()->create(['teaching_course_id' => $this->course->id, 'status' => ['manual' => 'Other']]);
    $url = "/api/admin/teaching/course_works/{$work->id}";
    $groups = $work->fresh()->groups;
    Mail::fake();
    Notification::fake();

    foreach ([true, false] as $complete) {
        $this->putJson($url, [$field => $complete])->assertOk()
            ->assertJsonPath("data.status.{$field}", $complete);
        $this->getJson($url)->assertOk()->assertJsonPath("data.status.{$field}", $complete);
        expect($work->fresh()->status)->toEqual($history + [$field => $complete]);
        expect($work->fresh()->groups)->toBe($groups);
        $this->putJson($url, ['title' => $work->title])->assertOk()->assertJsonPath("data.status.{$field}", $complete);
    }

    $this->putJson($url, ['status' => [$field => true]])->assertOk()
        ->assertJsonPath("data.status.{$field}", false);
    expect($otherWork->fresh()->status)->toBe(['manual' => 'Other']);
    Mail::assertNothingSent();
    Notification::assertNothingSent();
})->with(['email_preparation_completed', 'task_dispatch_completed', 'submission_collection_completed', 'evaluation_completed', 'publication_completed', 'notification_completed']);

test('manual workflow completion rejects invalid input without mutation', function (string $field) {
    $work = prepareWorkDispatchImport($this);
    $status = $work->status;
    $this->putJson("/api/admin/teaching/course_works/{$work->id}", [$field => 'invalid'])
        ->assertUnprocessable()->assertJsonValidationErrors($field);
    expect($work->fresh()->status)->toBe($status);
})->with(['email_preparation_completed', 'task_dispatch_completed', 'submission_collection_completed', 'evaluation_completed', 'publication_completed', 'notification_completed']);

test('manual workflow completion rejects unauthorized actors before mutation', function (string $actor, string $field) {
    $work = prepareWorkDispatchImport($this);
    $status = $work->status;
    $user = User::factory()->create(['school_id' => $actor === 'foreign' ? School::factory()->create()->id : $this->school->id]);
    $user->assignRole($actor === 'foreign' ? 'teacher' : 'student');
    $this->actingAs($user, 'sanctum')->putJson("/api/admin/teaching/course_works/{$work->id}", [$field => true])->assertForbidden();
    expect($work->fresh()->status)->toBe($status);
})->with(['student', 'foreign'])->with(['email_preparation_completed', 'task_dispatch_completed', 'submission_collection_completed', 'evaluation_completed', 'publication_completed', 'notification_completed']);

test('work completion override rejects unauthorized or foreign school access before mutation', function (string $actor) {
    $work = prepareWorkDispatchImport($this);
    $status = $work->status;
    $user = User::factory()->create(['school_id' => $actor === 'foreign' ? School::factory()->create()->id : $this->school->id]);
    $user->assignRole($actor === 'foreign' ? 'teacher' : 'student');
    $this->actingAs($user, 'sanctum')->putJson("/api/admin/teaching/course_works/{$work->id}", ['completion_override' => true])->assertForbidden();
    expect($work->fresh()->status)->toBe($status);
})->with(['student', 'foreign']);

test('work automation defaults to enabled and manual mode persists without losing historical evidence or grades', function () {
    $work = prepareWorkDispatchImport($this);
    $history = ['dispatch_logs' => [['sha256' => str_repeat('a', 64), 'file_path' => 'history.txt']],
        'assessment_json_imports' => [], 'folder_imported_at' => '2026-10-02T10:00:00Z'];
    $work->update(['status' => $history]);
    $url = "/api/admin/teaching/course_works/{$work->id}";
    $groups = $this->getJson($url)->assertOk()->assertJsonPath('data.automation_enabled', true)->json('data.groups');

    $this->putJson($url, ['automation_enabled' => false])->assertOk()
        ->assertJsonPath('data.automation_enabled', false)->assertJsonPath('data.groups', $groups);
    expect($work->fresh()->status)->toEqual($history + ['automation_enabled' => false]);

    $this->putJson($url, ['title' => 'Manuelle Arbeit', 'status' => ['automation_enabled' => true]])->assertOk()
        ->assertJsonPath('data.automation_enabled', false);
    expect($work->fresh()->status['dispatch_logs'])->toBe($history['dispatch_logs']);
    $this->putJson($url, ['automation_enabled' => true])->assertOk()->assertJsonPath('data.automation_enabled', true);
    expect($work->fresh()->status['dispatch_logs'])->toBe($history['dispatch_logs'])
        ->and($work->fresh()->status['folder_imported_at'])->toBe($history['folder_imported_at']);
});

test('work automation is validated on creation and supports manual work without an assigned folder', function () {
    prepareWorkDispatchImport($this);
    $payload = ['teaching_course_id' => $this->course->id, 'type' => 'MA', 'title' => 'Manuelle Arbeit'];
    $this->postJson('/api/admin/teaching/course_works', $payload + ['automation_enabled' => 'invalid'])
        ->assertUnprocessable()->assertJsonValidationErrors('automation_enabled');
    $this->postJson('/api/admin/teaching/course_works', $payload + ['automation_enabled' => false])
        ->assertCreated()->assertJsonPath('data.automation_enabled', false)->assertJsonPath('data.status.automation_enabled', false);
    $this->postJson('/api/admin/teaching/course_works', $payload)->assertCreated()->assertJsonPath('data.automation_enabled', true);
});

test('ordinary work saves preserve submission receipts and the independent release decisions', function (): void {
    $work = prepareWorkDispatchImport($this);
    $status = [
        'provision_method' => ['channel' => 'email'],
        'submission_method' => ['channel' => 'email', 'email' => 'aufgaben@example.test'],
        'portal_submissions' => [['student_id' => $this->student->id, 'name' => 'Abgabe.pdf']],
        'assignment_mail' => ['batches' => ['all' => ['state' => 'sent']]],
        'grade_visibility' => ['visible' => true, 'changed_at' => now()->toIso8601String()],
    ];
    $work->update(['status' => $status]);
    $this->putJson("/api/admin/teaching/course_works/{$work->id}", [
        'status' => ['provision_method' => ['channel' => 'portal'], 'submission_method' => ['channel' => 'portal'], 'grade_visibility' => ['visible' => false]],
    ])->assertOk();
    foreach ($status as $key => $value) {
        expect($work->fresh()->status[$key])->toEqual($value);
    }

    $this->postJson('/api/admin/teaching/course_works', [
        'teaching_course_id' => $this->course->id, 'type' => 'MA', 'title' => 'Neue Arbeit', 'status' => $status,
    ])->assertCreated()->assertJsonPath('data.status.grade_visibility.visible', false)
        ->assertJsonMissingPath('data.status.portal_submissions')->assertJsonMissingPath('data.status.assignment_mail')
        ->assertJsonMissingPath('data.status.submission_method')->assertJsonMissingPath('data.status.provision_method');
});

test('only portal provision can be saved, independently of existing submission and release records', function (): void {
    $work = prepareWorkDispatchImport($this);
    $existing = ['provision_method' => ['channel' => 'email'], 'submission_method' => ['channel' => 'portal', 'email' => null],
        'student_distribution' => ['published_at' => '2026-11-15T08:00:00+01:00', 'withdrawn_at' => '2026-11-17T15:00:00+01:00']];
    $work->update(['status' => $existing]);
    $url = "/api/admin/teaching/course_works/{$work->id}/provision-method";
    Http::fake();
    Queue::fake();
    Mail::fake();
    $this->putJson($url, ['channel' => 'other', 'expected' => null])->assertUnprocessable();
    $this->putJson($url, ['channel' => 'email', 'expected' => 'email'])->assertUnprocessable();
    $this->putJson($url, ['channel' => null, 'expected' => 'email'])->assertUnprocessable();
    expect($work->fresh()->status)->toEqual($existing);
    $this->putJson($url, ['channel' => 'portal', 'expected' => null])->assertConflict()->assertJsonPath('current', 'email');
    $choice = ['channel' => 'portal', 'expected' => 'email'];
    $this->putJson($url, $choice)->assertOk()->assertJsonPath('data.status.provision_method.channel', 'portal');
    $this->putJson($url, $choice)->assertOk();
    expect($work->fresh()->status)->toEqual([...$existing, 'provision_method' => ['channel' => 'portal']]);
    $other = User::factory()->create(['school_id' => $this->school->id, 'schoolyear_id' => $this->schoolyear->id])->assignRole('teacher');
    $this->actingAs($other, 'sanctum')->putJson($url, $choice)->assertForbidden();
    Queue::assertNothingPushed();
    Mail::assertNothingOutgoing();
    Http::assertNothingSent();
});

test('preparation saves both independent channels without touching release or submitted files', function (string $provision, string $submissionChannel): void {
    $work = prepareWorkDispatchImport($this);
    $receipts = [['id' => 'already-submitted', 'name' => 'Datei.pdf']];
    $work->update(['status' => ['portal_submissions' => $receipts]]);
    $url = "/api/admin/teaching/course_works/{$work->id}/provision-method";
    $submission = ['channel' => $submissionChannel, 'email' => $submissionChannel === 'email' ? 'abgabe@example.test' : null];
    $choice = ['channel' => $provision, 'expected' => null, 'submission' => $submission, 'expected_submission' => null];
    Queue::fake();
    Mail::fake();
    Http::preventStrayRequests();

    $this->putJson($url, $choice)->assertOk()
        ->assertJsonPath('data.status.provision_method.channel', $provision)
        ->assertJsonPath('data.status.submission_method', $submission)
        ->assertJsonPath('data.status.portal_submissions', $receipts)
        ->assertJsonMissingPath('data.status.student_distribution')
        ->assertJsonMissingPath('data.status.assignment_mail');
    $this->putJson($url, $choice)->assertOk();
    expect($work->fresh()->status['portal_submissions'])->toBe($receipts);
    Queue::assertNothingPushed();
    Mail::assertNothingOutgoing();
    Http::assertNothingSent();
})->with([['portal', 'portal'], ['portal', 'email']]);

test('invalid or conflicting preparation leaves both methods and existing submissions intact', function (): void {
    $work = prepareWorkDispatchImport($this);
    $portal = ['channel' => 'portal', 'email' => null];
    $email = ['channel' => 'email', 'email' => 'abgabe@example.test'];
    $existing = ['provision_method' => ['channel' => 'portal'], 'submission_method' => $portal,
        'portal_submissions' => [['id' => 'already-submitted', 'name' => 'Datei.pdf']]];
    $work->update(['status' => $existing]);
    $url = "/api/admin/teaching/course_works/{$work->id}/provision-method";
    $choice = ['channel' => 'portal', 'expected' => 'portal', 'submission' => $email, 'expected_submission' => $portal];
    $this->putJson($url, array_replace($choice, ['channel' => 'email', 'expected' => null]))->assertUnprocessable()
        ->assertJsonValidationErrors('channel');
    $this->putJson($url, array_replace($choice, ['submission' => ['channel' => 'email']]))
        ->assertUnprocessable()->assertJsonValidationErrors('submission.email');
    $this->putJson($url, array_replace($choice, ['submission' => ['channel' => 'email', 'email' => 'ungueltig']]))
        ->assertUnprocessable()->assertJsonValidationErrors('submission.email');
    $this->putJson($url, array_diff_key($choice, ['expected_submission' => true]))
        ->assertUnprocessable()->assertJsonValidationErrors('expected_submission');
    $this->putJson($url, array_replace($choice, ['expected_submission' => null]))->assertConflict()
        ->assertJsonPath('current', 'portal')->assertJsonPath('current_submission', $portal);
    $other = User::factory()->create(['school_id' => $this->school->id, 'schoolyear_id' => $this->schoolyear->id])->assignRole('teacher');
    $this->actingAs($other, 'sanctum')->putJson($url, $choice)->assertForbidden();
    expect($work->fresh()->status)->toEqual($existing);
});

test('a title-only correction without an assigned folder needs no Dropbox call and rejects another teacher', function () {
    $work = prepareWorkDispatchImport($this);
    $groups = $work->groups;
    Http::preventStrayRequests();
    $url = "/api/admin/teaching/course_works/{$work->id}";
    $this->putJson($url, ['title' => 'Korrigierter Titel'])->assertOk()->assertJsonPath('data.title', 'Korrigierter Titel');
    expect($work->fresh()->groups)->toEqual($groups);
    Http::assertNothingSent();
    $other = User::factory()->create(['school_id' => $this->school->id, 'schoolyear_id' => $this->schoolyear->id]);
    $other->assignRole('teacher');
    $this->actingAs($other, 'sanctum')->putJson($url, ['title' => 'Fremde Änderung'])->assertForbidden();
    expect($work->fresh()->title)->toBe('Korrigierter Titel');
    Http::assertNothingSent();
});

test('repeating a work creation request returns the original work and rejects changed inputs', function (bool $automatic) {
    prepareWorkDispatchImport($this);
    $payload = ['teaching_course_id' => $this->course->id, 'type' => 'MA', 'title' => 'Beispielarbeit',
        'automation_enabled' => $automatic, 'finish_until_date' => '2026-10-25',
        'creation_request_id' => 'ff5efca0-fd83-4e71-8d0c-9e28fce62651'];
    $url = '/api/admin/teaching/course_works';
    Http::preventStrayRequests();
    $firstId = $this->postJson($url, $payload)->assertCreated()
        ->assertJsonPath('data.automation_enabled', $automatic)
        ->assertJsonPath('data.finish_until_date', '2026-10-25')->json('data.id');
    $this->postJson($url, $payload)->assertCreated()->assertJsonPath('data.id', $firstId);
    $this->postJson($url, array_replace($payload, ['title' => 'Anderer Titel']))->assertConflict();
    expect(TeachingCourseWork::query()->where('teaching_course_id', $this->course->id)->where('title', 'Beispielarbeit')->count())->toBe(1);

    $work = TeachingCourseWork::findOrFail($firstId);
    $this->getJson("{$url}/{$firstId}")->assertOk()
        ->assertJsonPath('data.title', 'Beispielarbeit')
        ->assertJsonPath('data.type', 'MA')
        ->assertJsonPath('data.finish_until_date', '2026-10-25')
        ->assertJsonPath('data.automation_enabled', $automatic);
    $receipt = $work->status['creation_receipt'];
    $this->putJson("{$url}/{$firstId}", ['status' => ['creation_receipt' => ['id' => 'forged']]])->assertOk();
    expect($work->fresh()->status['creation_receipt'])->toBe($receipt);
    $this->postJson($url, $payload)->assertCreated()->assertJsonPath('data.id', $firstId);
    Http::assertNothingSent();
})->with(['manual assessment' => [false], 'automatic assessment' => [true]]);

test('manual work blocks automation endpoints before importing or contacting Dropbox', function () {
    $work = prepareWorkDispatchImport($this);
    $work->update(['status' => [...$work->status, 'automation_enabled' => false]]);
    $before = $work->fresh()->getAttributes();
    Http::preventStrayRequests();
    foreach (['import-json', 'import-folder', 'import-dispatch', 'import-evaluations', 'dropbox/connect', 'dropbox/folder', 'dropbox/import'] as $endpoint) {
        $this->postJson("/api/admin/teaching/course_works/{$work->id}/{$endpoint}", [])
            ->assertUnprocessable()->assertJsonPath('message', 'Automatik ist für diese Arbeit ausgeschaltet.');
    }
    $this->getJson("/api/admin/teaching/course_works/{$work->id}/ai-export")->assertUnprocessable()
        ->assertJsonPath('message', 'Automatik ist für diese Arbeit ausgeschaltet.');
    expect($work->fresh()->getAttributes())->toBe($before);
    Http::assertNothingSent();
});

test('folder import records the latest successful import time and protects it from manual edits', function () {
    $work = prepareWorkDispatchImport($this);
    $url = "/api/admin/teaching/course_works/{$work->id}/import-folder";
    $updateUrl = "/api/admin/teaching/course_works/{$work->id}";
    $this->putJson($updateUrl, ['status' => ['folder_imported_at' => '2000-01-01T00:00:00Z']])->assertOk();
    expect($work->fresh()->status)->not->toHaveKey('folder_imported_at');

    $this->travelTo(now()->setDate(2026, 10, 6)->setTime(8, 30));
    $firstImport = now()->toISOString();
    $this->postJson($url, workFolderPayload())->assertOk()->assertJsonPath('data.status.folder_imported_at', $firstImport);
    expect($work->fresh()->status['folder_imported_at'])->toBe($firstImport);

    $this->travel(1)->hour();
    $lastImport = now()->toISOString();
    $this->postJson($url, workFolderPayload())->assertOk()->assertJsonPath('data.status.folder_imported_at', $lastImport);
    expect($lastImport)->not->toBe($firstImport);
    expect($work->fresh()->status['folder_imported_at'])->toBe($lastImport);

    $this->putJson($updateUrl, ['status' => ['folder_imported_at' => '2000-01-01T00:00:00Z']])->assertOk();
    expect($work->fresh()->status['folder_imported_at'])->toBe($lastImport);

    $this->travel(1)->hour();
    $this->postJson($url, workFolderPayload([], [], false))->assertOk();
    expect($work->fresh()->status['folder_imported_at'])->toBe($lastImport);
    $invalid = workFolderPayload();
    $invalid['documents'] = str_replace('title:', 'unknown:', $invalid['documents']);
    $this->postJson($url, $invalid)->assertUnprocessable();
    expect($work->fresh()->status['folder_imported_at'])->toBe($lastImport);
});

function prepareWorkDispatchImport(object $context): TeachingCourseWork
{
    $work = prepareWorkEvaluationImport($context);
    $context->course->update(['title' => 'INF 1']);
    $context->student->update(['email' => 'ada@example.test']);
    $context->openStudent->update(['email' => 'bea@example.test']);
    $work->update(['title' => 'Übung: E-Mails', 'status' => ['manual' => 'Keep']]);

    return $work;
}

/** @return array<string, mixed> */
function workFolderPayload(?array $reports = null, ?array $protocols = null, bool $includePdfs = true): array
{
    $folder = '2026-10-02_IT-Grundlagen_Test';
    if ($reports === null) {
        $reports = TeachingWorkEvaluationFixture::reports();
        unset($reports['Beurteilung_Gamma_Chris.md']);
        $reports['Gesamtuebersicht_Beurteilungen_Test.md'] = str_replace("| Chris Gamma / 5F | Vorhanden | Beurteilt | 2,0 | 2,5 | 4,5 |\n", '', $reports['Gesamtuebersicht_Beurteilungen_Test.md']);
    }
    $documents = [];
    foreach ($reports as $name => $text) {
        $documents[] = ['path' => $folder.'/Beurteilungen/'.$name, 'text' => $text];
    }
    foreach ($protocols ?? [
        'Versand/Aufgaben/Versand_2026-10-02_17-02-40/Versandprotokoll.txt' => TeachingWorkDispatchFixture::tasksText(true),
        'Versand/Ergebnisse/Versand_2026-10-04_02-12-33/Versandprotokoll.txt' => TeachingWorkDispatchFixture::text(),
    ] as $path => $text) {
        $documents[] = ['path' => $folder.'/'.$path, 'text' => $text];
    }
    $pdfs = $includePdfs && $reports !== [] ? [workEvaluationPdf('Gesamtuebersicht_Beurteilungen_Test.pdf'), workEvaluationPdf('Beurteilung_Van Alpha_Ada.pdf')] : [];

    return ['folder' => $folder, 'documents' => json_encode($documents, JSON_THROW_ON_ERROR),
        'pdf_paths' => json_encode(array_map(fn (UploadedFile $file): string => $folder.'/Beurteilungen/'.$file->getClientOriginalName(), $pdfs), JSON_THROW_ON_ERROR), 'pdfs' => $pdfs];
}

/** @return array{work: TeachingCourseWork, import: Import116, metadata: array<string, mixed>, text: string} */
function lateTaskParticipantFixture(object $context): array
{
    $work = prepareWorkDispatchImport($context);
    $work->update(['date_for_all_groups' => '2026-10-13', 'finish_until_date' => '2026-10-13', 'finish_until_time' => '20:15']);
    $text = TeachingWorkDispatchFixture::nativeOfficeTasksText(13);
    $metadata = json_decode(substr($text, strpos($text, '{')), true, flags: JSON_THROW_ON_ERROR);
    $context->openStudent->update(['first_name' => 'Student', 'last_name' => '1', 'email' => 'student1@example.test', 'schoolyear_id' => $context->schoolyear->id]);
    for ($index = 2; $index < 12; $index++) {
        $user = User::factory()->create(['school_id' => $context->school->id, 'schoolyear_id' => $context->schoolyear->id,
            'first_name' => 'Student', 'last_name' => (string) $index, 'schoolclass' => '1A', 'email' => "student{$index}@example.test"]);
        $user->assignRole('student');
        $context->course->teachingCourseStudents()->create(['user_id' => $user->id]);
    }
    $import = Import116::factory()->create(['school_id' => $context->school->id, 'schoolyear_id' => $context->schoolyear->id,
        'first_name' => 'Student', 'last_name' => '12', 'class' => '1A', 'email' => 'student12@example.test', 'user_id' => null]);
    app(TeachingCourseWorkEntrySyncService::class)->syncWork($work);
    foreach ($metadata['Empfaenger'] as $index => &$recipient) {
        $recipient['Providerzeit'] = $recipient['Office_Zustand']['SentOn'] = $index === 12 ? '2026-10-13T22:56:52+02:00' : '2026-10-13T08:49:50+02:00';
    }
    unset($recipient);
    $metadata['Empfaenger'][12]['Teilnehmerzugang'] = 'nachträglich';
    $text = substr($text, 0, strpos($text, '{')).json_encode($metadata, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);

    return compact('work', 'import', 'metadata', 'text');
}

test('provision-only folder previews and archives direct release without creating email records or changing grades', function () {
    $this->travelTo('2026-10-07T11:00:00Z');
    $work = prepareWorkDispatchImport($this);
    $package = TeachingWorkJsonFixture::withSubmissionCheck(jsonAssessmentForWork($this, $work));
    $provision = TeachingWorkJsonFixture::provision($package);
    $text = json_encode($provision, JSON_THROW_ON_ERROR);
    $payload = workFolderPayload([], ['Schooltool-Bereitstellung.json' => $text], false);
    $url = "/api/admin/teaching/course_works/{$work->id}/import-json";
    $before = $work->fresh()->getAttributes();
    Mail::fake();
    Notification::fake();
    $preview = $this->postJson($url, $payload)->assertOk()->json('preview');
    expect($preview['can_import'])->toBeTrue();
    expect($preview['dispatches'])->toBe([]);
    expect($preview['provisions'][0]['records'])->toHaveCount(2);
    expect($work->fresh()->getAttributes())->toBe($before);
    $this->postJson($url, $payload + ['apply' => true, 'hash' => $preview['hash']])->assertOk();
    $work->refresh();
    expect($work->status['provision_events'])->toHaveCount(2);
    expect($work->status['dispatch_notifications'] ?? [])->toBe([]);
    expect($work->status['dispatch_attempts'] ?? [])->toBe([]);
    expect($work->groups)->toEqual(json_decode($before['groups'], true));
    expect(Storage::disk('local')->get($work->status['dispatch_logs'][0]['file_path']))->toBe($text);
    $this->getJson("/api/admin/teaching/course_works/{$work->id}/dispatch/".hash('sha256', $text))->assertOk()->assertHeader('Content-Type', 'application/json; charset=UTF-8');
    $status = $work->status;
    $preview = $this->postJson($url, $payload)->assertOk()->json('preview');
    $this->postJson($url, $payload + ['apply' => true, 'hash' => $preview['hash']])->assertOk();
    expect($work->fresh()->status)->toBe($status);
    $this->putJson("/api/admin/teaching/course_works/{$work->id}", ['status' => ['provision_events' => [], 'provision_imports' => []]])->assertOk();
    expect($work->fresh()->status['provision_events'])->toBe($status['provision_events']);
    Mail::assertNothingSent();
    Notification::assertNothingSent();
});

test('assessment v2 uses bound release evidence in the same folder and preserves the teacher deadline', function (string $method) {
    $this->travelTo('2026-10-07T11:00:00Z');
    $work = prepareWorkDispatchImport($this);
    $package = TeachingWorkJsonFixture::withSubmissionCheck(jsonAssessmentForWork($this, $work));
    $provision = TeachingWorkJsonFixture::provision($package);
    $provision['events'][0]['method'] = $method;
    unset($provision['provision_checksum']);
    $provision['provision_checksum'] = SchooltoolAssessmentJson::digest($provision);
    $text = json_encode($provision, JSON_THROW_ON_ERROR);
    $package = TeachingWorkJsonFixture::withAvailabilityCheck($package, hash('sha256', $text), $method);
    $work->update(['finish_until_date' => '2026-10-06', 'finish_until_time' => '12:00']);
    $payload = workFolderPayload([], ['Schooltool-Bereitstellung.json' => $text], false) + ['package' => TeachingWorkJsonFixture::upload($package)];
    $url = "/api/admin/teaching/course_works/{$work->id}/import-json";
    $preview = $this->postJson($url, $payload)->assertOk()->json('preview');
    expect($preview['can_import'])->toBeTrue();
    $this->postJson($url, $payload + ['apply' => true, 'hash' => $preview['hash']])->assertOk();
    expect($work->fresh()->status['submission_checks'][0]['check']['schema_version'])->toBe(2);
    expect($work->fresh()->finish_until_time)->toBe('12:00');
    expect($work->fresh()->status['dispatch_notifications'] ?? [])->toBe([]);
    $this->getJson("/api/admin/teaching/course_works/{$work->id}")->assertOk()->assertJsonPath('data.submission_check_status.complete', true);
})->with(['download_release', 'direct_issue']);

test('provision blocks ambiguous person class group id and incomplete work rosters without writes', function (string $case) {
    $work = prepareWorkDispatchImport($this);
    $package = TeachingWorkJsonFixture::withSubmissionCheck(jsonAssessmentForWork($this, $work));
    $provision = TeachingWorkJsonFixture::provision($package);
    if ($case === 'roster') {
        array_pop($provision['participants']);
        $ids = array_column($provision['participants'], 'participant_id');
        $provision['events'][0]['participant_ids'] = $ids;
        $provision['roster_fingerprint'] = SchooltoolAssessmentJson::digest($ids);
    } else {
        $field = ['person' => 'first_name', 'class' => 'class_name', 'group' => 'group_name', 'id' => 'schooltool_person_id'][$case];
        $provision['participants'][0]['identity'][$field] = 'unrelated';
    }
    unset($provision['provision_checksum']);
    $provision['provision_checksum'] = SchooltoolAssessmentJson::digest($provision);
    $payload = workFolderPayload([], ['Schooltool-Bereitstellung.json' => json_encode($provision, JSON_THROW_ON_ERROR)], false);
    $url = "/api/admin/teaching/course_works/{$work->id}/import-json";
    $before = $work->fresh()->getAttributes();
    $preview = $this->postJson($url, $payload)->assertOk()->assertJsonPath('preview.can_import', false)->json('preview');
    $this->postJson($url, $payload + ['apply' => true, 'hash' => $preview['hash']])->assertUnprocessable();
    expect($work->fresh()->getAttributes())->toBe($before);
    expect(Storage::disk('local')->allFiles())->toBe([]);
})->with(['person', 'class', 'group', 'id', 'roster']);

test('assessment v2 reuses an archived provision and respects the later individual release and earliest event', function () {
    $this->travelTo('2026-10-07T11:00:00Z');
    $work = prepareWorkDispatchImport($this);
    $package = TeachingWorkJsonFixture::withSubmissionCheck(jsonAssessmentForWork($this, $work));
    $provision = TeachingWorkJsonFixture::provision($package);
    $ids = array_column($package['records'], 'participant_id');
    $provision['events'][0]['participant_ids'] = [$ids[0]];
    $provision['events'][] = array_replace($provision['events'][0], ['event_id' => 'later-person', 'participant_ids' => [$ids[1]], 'available_at' => '2026-10-05T08:00:00Z']);
    $provision['events'][] = array_replace($provision['events'][0], ['event_id' => 'second-issue', 'available_at' => '2026-10-05T09:00:00Z']);
    unset($provision['provision_checksum']);
    $provision['provision_checksum'] = SchooltoolAssessmentJson::digest($provision);
    $text = json_encode($provision, JSON_THROW_ON_ERROR);
    $payload = workFolderPayload([], ['Schooltool-Bereitstellung.json' => $text], false);
    $url = "/api/admin/teaching/course_works/{$work->id}/import-json";
    $preview = $this->postJson($url, $payload)->assertOk()->json('preview');
    $this->postJson($url, $payload + ['apply' => true, 'hash' => $preview['hash']])->assertOk();
    $work->update(['finish_until_date' => '2026-10-06', 'finish_until_time' => '12:00']);
    $package = TeachingWorkJsonFixture::withAvailabilityCheck($package, hash('sha256', $text));
    $package['submission_check']['participants'][1]['available_at'] = '2026-10-05T08:00:00Z';
    unset($package['submission_check']['check_checksum']);
    $package['submission_check']['check_checksum'] = SchooltoolAssessmentJson::digest($package['submission_check']);
    $payload = ['package' => TeachingWorkJsonFixture::upload($package)];
    $preview = $this->postJson($url, $payload)->assertOk()->assertJsonPath('preview.can_import', true)->json('preview');
    $this->postJson($url, $payload + ['apply' => true, 'hash' => $preview['hash']])->assertOk();
    expect($work->fresh()->status['provision_events'])->toHaveCount(3);
    $package['submission_check']['participants'][0]['available_at'] = '2026-10-05T09:00:00Z';
    unset($package['submission_check']['check_checksum']);
    $package['submission_check']['check_checksum'] = SchooltoolAssessmentJson::digest($package['submission_check']);
    $this->postJson($url, ['package' => TeachingWorkJsonFixture::upload($package)])->assertUnprocessable();
});

test('provision apply rejects a stale preview without storing an original', function () {
    $work = prepareWorkDispatchImport($this);
    $package = TeachingWorkJsonFixture::withSubmissionCheck(jsonAssessmentForWork($this, $work));
    $text = json_encode(TeachingWorkJsonFixture::provision($package), JSON_THROW_ON_ERROR);
    $payload = workFolderPayload([], ['Schooltool-Bereitstellung.json' => $text], false);
    $url = "/api/admin/teaching/course_works/{$work->id}/import-json";
    $preview = $this->postJson($url, $payload)->assertOk()->json('preview');
    $work->update(['finish_until_date' => '2026-10-08']);
    $this->postJson($url, $payload + ['apply' => true, 'hash' => $preview['hash']])->assertConflict();
    expect($work->fresh()->status['provision_events'] ?? [])->toBe([]);
    expect(Storage::disk('local')->allFiles())->toBe([]);
});

test('assessment v2 accepts mixed direct release and actual task mail but rejects local mail tests as availability', function (bool $actualMail) {
    $this->travelTo('2026-10-07T11:00:00Z');
    $work = prepareWorkDispatchImport($this);
    $package = TeachingWorkJsonFixture::withSubmissionCheck(jsonAssessmentForWork($this, $work));
    $provision = TeachingWorkJsonFixture::provision($package);
    $provision['events'][0]['participant_ids'] = [$package['records'][1]['participant_id']];
    unset($provision['provision_checksum']);
    $provision['provision_checksum'] = SchooltoolAssessmentJson::digest($provision);
    $text = json_encode($provision, JSON_THROW_ON_ERROR);
    $mail = TeachingWorkDispatchFixture::tasksText(! $actualMail);
    $package = TeachingWorkJsonFixture::withAvailabilityCheck($package, hash('sha256', $text));
    $person = &$package['submission_check']['participants'][0];
    $person['available_at'] = $actualMail ? '2026-10-01T15:02:40Z' : '2026-10-02T15:02:40Z';
    $person['availability_method'] = 'email_dispatch';
    $person['availability_evidence_sha256'] = [hash('sha256', $mail)];
    $person['evidence_sha256'][] = hash('sha256', $mail);
    unset($person);
    foreach ($package['submission_check']['coverage'] as &$coverage) {
        $coverage['start_at'] = '2026-10-01T15:02:40Z';
    }
    unset($coverage, $package['submission_check']['check_checksum']);
    $package['submission_check']['check_checksum'] = SchooltoolAssessmentJson::digest($package['submission_check']);
    $work->update(['finish_until_date' => '2026-10-06', 'finish_until_time' => '12:00']);
    $payload = workFolderPayload([], ['Schooltool-Bereitstellung.json' => $text,
        'Versand/Aufgaben/Versand_2026-10-02_17-02-40/Versandprotokoll.txt' => $mail], false) + ['package' => TeachingWorkJsonFixture::upload($package)];
    $url = "/api/admin/teaching/course_works/{$work->id}/import-json";
    $response = $this->postJson($url, $payload);
    if (! $actualMail) {
        $response->assertUnprocessable();
        expect($work->fresh()->status['provision_events'] ?? [])->toBe([]);

        return;
    }
    $preview = $response->assertOk()->assertJsonPath('preview.can_import', true)->json('preview');
    $this->postJson($url, $payload + ['apply' => true, 'hash' => $preview['hash']])->assertOk();
    expect($work->fresh()->status['provision_events'])->toHaveCount(1);
    expect($work->fresh()->status['dispatch_notifications'])->toHaveCount(1);
    expect($work->fresh()->status['dispatch_notifications'][0]['student_id'])->toBe($this->student->id);
})->with([true, false]);

test('assessment v2 rejects missing inconsistent and unrelated release evidence before writes', function (string $case) {
    $this->travelTo('2026-10-07T11:00:00Z');
    $work = prepareWorkDispatchImport($this);
    $package = TeachingWorkJsonFixture::withSubmissionCheck(jsonAssessmentForWork($this, $work));
    $provision = TeachingWorkJsonFixture::provision($package);
    $text = json_encode($provision, JSON_THROW_ON_ERROR);
    $package = TeachingWorkJsonFixture::withAvailabilityCheck($package, $case === 'unbound hash' ? str_repeat('f', 64) : hash('sha256', $text));
    if ($case === 'changed time') {
        $package['submission_check']['participants'][0]['available_at'] = '2026-10-04T08:00:01Z';
    } elseif ($case === 'different method') {
        $package['submission_check']['participants'][0]['availability_method'] = 'direct_issue';
    } elseif ($case === 'other exercise') {
        $package['exercise_id'] = $package['submission_check']['exercise_id'] = 'another-exercise';
    }
    unset($package['submission_check']['check_checksum']);
    $package['submission_check']['check_checksum'] = SchooltoolAssessmentJson::digest($package['submission_check']);
    $work->update(['finish_until_date' => '2026-10-06', 'finish_until_time' => '12:00']);
    $payload = workFolderPayload([], $case === 'missing' ? [] : ['Schooltool-Bereitstellung.json' => $text], false) + ['package' => TeachingWorkJsonFixture::upload($package)];
    $before = $work->fresh()->getAttributes();
    $this->postJson("/api/admin/teaching/course_works/{$work->id}/import-json", $payload)->assertUnprocessable();
    expect($work->fresh()->getAttributes())->toBe($before);
    expect(Storage::disk('local')->allFiles())->toBe([]);
})->with(['missing', 'unbound hash', 'changed time', 'different method', 'other exercise']);

test('complete task folder previews thirteen recipients without writes and enrolls one explicit late participant only on apply', function () {
    $this->travelTo('2026-10-13T21:10:00Z');
    ['work' => $work, 'import' => $import, 'metadata' => $metadata, 'text' => $text] = lateTaskParticipantFixture($this);
    $heading = substr($text, 0, strpos($text, '{'));
    $original = $metadata;
    $original['Empfaenger'] = array_slice($metadata['Empfaenger'], 0, 12);
    $late = $metadata;
    $late['Empfaenger'] = [$metadata['Empfaenger'][12]];
    $late['Empfaenger'][0]['Datensatzposition'] = 1;
    unset($late['Empfaenger'][0]['Teilnehmerzugang']);
    $payload = workFolderPayload([], [
        'Versand/Aufgaben/Versand_2026-10-13_08-28-16/Versandprotokoll.txt' => $heading.json_encode($original, JSON_THROW_ON_ERROR),
        'Versand/Aufgaben/Versand_2026-10-13_22-54-59/Versandprotokoll.txt' => $heading.json_encode($late, JSON_THROW_ON_ERROR),
        'Versand/Aufgaben/Versand_2026-10-13_22-59-39/Versandprotokoll.txt' => $text,
    ], false);
    $url = "/api/admin/teaching/course_works/{$work->id}/import-json";
    $originalPayload = workFolderPayload([], ['Versand/Aufgaben/Versand_2026-10-13_08-28-16/Versandprotokoll.txt' => $heading.json_encode($original, JSON_THROW_ON_ERROR)], false);
    $originalPreview = $this->postJson($url, $originalPayload)->assertOk()->json('preview');
    $this->postJson($url, $originalPayload + ['apply' => true, 'hash' => $originalPreview['hash']])->assertOk();
    $work->refresh();
    $beforeNotifications = $work->status['dispatch_notifications'];
    $beforeGroups = $work->fresh()->groups;
    $users = User::count();
    $enrollments = $this->course->teachingCourseStudents()->count();
    Mail::fake();
    Notification::fake();

    $preview = $this->postJson($url, $payload)->assertOk()->json('preview');

    expect($preview['can_import'])->toBeTrue()->and($preview['assessment_included'])->toBeFalse();
    expect($preview['dispatches'][2]['rows'])->toHaveCount(13);
    expect(collect($preview['dispatches'][2]['rows'])->where('accepted', true))->toHaveCount(13);
    expect($preview['dispatches'][2]['rows'][12]['participant_addition']['create_account'])->toBeTrue();
    expect(User::count())->toBe($users);
    expect($this->course->teachingCourseStudents()->count())->toBe($enrollments);
    expect($work->fresh()->groups)->toBe($beforeGroups);
    expect($import->fresh()->user_id)->toBeNull();

    $this->postJson($url, $payload + ['apply' => true, 'hash' => $preview['hash']])->assertOk();

    $work->refresh();
    $studentId = $import->fresh()->user_id;
    expect($studentId)->not->toBeNull();
    expect(User::count())->toBe($users + 1);
    expect($this->course->teachingCourseStudents()->where('user_id', $studentId)->whereNull('canceled_at')->count())->toBe(1);
    expect(array_slice($work->groups, 0, 12))->toBe($beforeGroups);
    expect($work->groups[12]['student_ids'])->toBe([$studentId]);
    expect($work->finish_until_time)->toBe('20:15');
    expect($work->status['dispatch_notifications'])->toHaveCount(13);
    expect(array_slice($work->status['dispatch_notifications'], 0, 12))->toBe($beforeNotifications);
    expect(collect($work->status['dispatch_notifications'])->firstWhere('student_id', $studentId)['sent_at'])->toBe('2026-10-13T20:56:52Z');
    $notifications = $work->status['dispatch_notifications'];
    $preview = $this->postJson($url, $payload)->assertOk()->json('preview');
    $this->postJson($url, $payload + ['apply' => true, 'hash' => $preview['hash']])->assertOk();
    expect(User::count())->toBe($users + 1);
    expect($work->fresh()->status['dispatch_notifications'])->toBe($notifications);
    Mail::assertNothingSent();
    Notification::assertNothingSent();
});

test('dispatch imports accept the same linked student account email without rewriting the different current import address', function () {
    $work = prepareWorkDispatchImport($this);
    $import = Import116::factory()->create(['school_id' => $this->school->id, 'schoolyear_id' => $this->schoolyear->id,
        'user_id' => $this->student->id, 'first_name' => 'Ada', 'last_name' => 'Van Alpha', 'class' => '1A', 'email' => 'current-import@example.test']);
    $this->student->update(['import116_id' => $import->id]);
    $this->course->teachingCourseStudents()->where('user_id', $this->student->id)->update(['import116_id' => $import->id]);
    $payload = workFolderPayload([], ['Versand/Aufgaben/Versand_2026-10-13_22-59-39/Versandprotokoll.txt' => TeachingWorkDispatchFixture::nativeOfficeTasksText(1)], false);
    $preview = $this->postJson("/api/admin/teaching/course_works/{$work->id}/import-json", $payload)->assertOk()->json('preview');
    expect($preview['can_import'])->toBeTrue();
    expect($preview['dispatches'][0]['rows'][0]['student_id'])->toBe($this->student->id);
    expect($preview['dispatches'][0]['rows'][0]['accepted'])->toBeTrue();
    expect($import->fresh()->email)->toBe('current-import@example.test');
});

test('dispatch account aliases remain blocked when another active course person owns that address', function () {
    $work = prepareWorkDispatchImport($this);
    $otherImport = Import116::factory()->create(['school_id' => $this->school->id, 'schoolyear_id' => $this->schoolyear->id,
        'user_id' => $this->openStudent->id, 'first_name' => 'Bea', 'last_name' => 'Beta', 'class' => '1A', 'email' => 'ada@example.test']);
    $this->openStudent->update(['import116_id' => $otherImport->id]);
    $this->course->teachingCourseStudents()->where('user_id', $this->openStudent->id)->update(['import116_id' => $otherImport->id]);
    $import = Import116::factory()->create(['school_id' => $this->school->id, 'schoolyear_id' => $this->schoolyear->id,
        'user_id' => $this->student->id, 'first_name' => 'Ada', 'last_name' => 'Van Alpha', 'class' => '1A', 'email' => 'current-import@example.test']);
    $this->student->update(['import116_id' => $import->id]);
    $this->course->teachingCourseStudents()->where('user_id', $this->student->id)->update(['import116_id' => $import->id]);
    $payload = workFolderPayload([], ['Versand/Aufgaben/Versand_2026-10-13_22-59-39/Versandprotokoll.txt' => TeachingWorkDispatchFixture::nativeOfficeTasksText(1)], false);
    $preview = $this->postJson("/api/admin/teaching/course_works/{$work->id}/import-json", $payload)->assertOk()->json('preview');
    expect($preview['can_import'])->toBeFalse();
});

test('explicit late task participants reject foreign ambiguous removed and conflicting identities before writes', function (string $case) {
    ['work' => $work, 'import' => $import, 'metadata' => $metadata, 'text' => $text] = lateTaskParticipantFixture($this);
    if ($case === 'foreign school') {
        $import->update(['school_id' => $this->otherSchool->id]);
    } elseif ($case === 'old year') {
        $import->update(['schoolyear_id' => $this->otherSchoolyear->id]);
    } elseif ($case === 'ambiguous') {
        Import116::factory()->create(['school_id' => $this->school->id, 'schoolyear_id' => $this->schoolyear->id,
            'first_name' => 'Student', 'last_name' => '12', 'class' => '1A', 'email' => 'student12@example.test']);
    } elseif ($case === 'removed') {
        $enrollment = $this->course->teachingCourseStudents()->create(['import116_id' => $import->id]);
        $enrollment->delete();
    } elseif ($case === 'canceled') {
        $this->course->teachingCourseStudents()->create(['import116_id' => $import->id, 'canceled_at' => now()]);
    } elseif ($case === 'foreign identity') {
        User::factory()->create(['school_id' => $this->school->id, 'schoolyear_id' => $this->schoolyear->id, 'email' => 'student12@example.test',
            'first_name' => 'Other', 'last_name' => 'Person'])->assignRole('student');
    } elseif ($case === 'group work') {
        $work->update(['is_group_work' => true]);
    } elseif ($case === 'wrong email') {
        $metadata['Empfaenger'][12]['To'] = $metadata['Empfaenger'][12]['Office_Zustand']['To'] = 'foreign@example.test';
    } elseif ($case === 'ambiguous course identity') {
        foreach (['first@example.test', 'second@example.test'] as $email) {
            $user = User::factory()->create(['school_id' => $this->school->id, 'schoolyear_id' => $this->schoolyear->id,
                'first_name' => 'Student', 'last_name' => '12', 'schoolclass' => '1A', 'email' => $email]);
            $this->course->teachingCourseStudents()->create(['user_id' => $user->id]);
        }
    } elseif ($case === 'known wrong email') {
        $metadata['Empfaenger'][0]['Teilnehmerzugang'] = 'nachträglich';
        $metadata['Empfaenger'][0]['To'] = $metadata['Empfaenger'][0]['Office_Zustand']['To'] = 'foreign@example.test';
    }
    $text = substr($text, 0, strpos($text, '{')).json_encode($metadata, JSON_THROW_ON_ERROR);
    $payload = workFolderPayload([], ['Versand/Aufgaben/Versand_2026-10-13_22-59-39/Versandprotokoll.txt' => $text], false);
    $users = User::count();
    $before = $work->fresh()->getAttributes();
    $this->postJson("/api/admin/teaching/course_works/{$work->id}/import-json", $payload)->assertUnprocessable();
    $this->postJson("/api/admin/teaching/course_works/{$work->id}/import-folder", $payload)->assertUnprocessable();
    expect(User::count())->toBe($users);
    expect($work->fresh()->getAttributes())->toBe($before);
    expect(Storage::disk('local')->allFiles())->toBe([]);
})->with(['foreign school', 'old year', 'ambiguous', 'removed', 'canceled', 'foreign identity', 'group work', 'wrong email', 'ambiguous course identity', 'known wrong email']);

test('changed late participant identity invalidates the preview before enrollment', function () {
    ['work' => $work, 'import' => $import, 'text' => $text] = lateTaskParticipantFixture($this);
    $payload = workFolderPayload([], ['Versand/Aufgaben/Versand_2026-10-13_22-59-39/Versandprotokoll.txt' => $text], false);
    $url = "/api/admin/teaching/course_works/{$work->id}/import-json";
    $preview = $this->postJson($url, $payload)->assertOk()->json('preview');
    $import->update(['phone_1' => 'changed']);
    $users = User::count();
    $this->postJson($url, $payload + ['apply' => true, 'hash' => $preview['hash']])->assertConflict();
    expect(User::count())->toBe($users);
    expect($import->fresh()->user_id)->toBeNull();
});

test('compact folder evaluations import points and personal PDFs while retaining open grades and comments', function () {
    $work = prepareWorkDispatchImport($this);
    $payload = workFolderPayload(TeachingWorkEvaluationFixture::compactReports(), [], false);
    $payload['pdfs'] = [workEvaluationPdf('Gesamtübersicht.pdf'), workEvaluationPdf('Van Alpha_Ada.pdf'), workEvaluationPdf('Beta_Bea.pdf')];
    $payload['pdf_paths'] = json_encode(array_map(fn (UploadedFile $pdf): string => $payload['folder'].'/Beurteilungen/'.$pdf->getClientOriginalName(), $payload['pdfs']), JSON_THROW_ON_ERROR);

    $this->postJson("/api/admin/teaching/course_works/{$work->id}/import-folder", $payload)->assertOk();
    $work->refresh();
    expect($work->groups[0]['points'][0]['points'])->toBe(4.6);
    expect($work->groups[0]['comments'][0]['comment'])->toBe('**Ergebnis der vorliegenden Abgabe: 4,6 von 5,0 Punkten.** E-Mail: 3,0/3,0; MC-PDF: 1,6/2,0.');
    expect($work->groups[1]['points'][0]['points'])->toBe(3);
    expect($work->groups[1]['comments'][0]['comment'])->toBe('Offen vorher');
    expect($work->status['evaluation_pdfs'])->toHaveCount(3);
    expect(collect($work->status['evaluation_pdfs'])->firstWhere('student_id', $this->student->id)['name'])->toBe('Van Alpha_Ada.pdf');
});

test('single teacher task test folder logs retain original bytes without grades student flags or mail', function (string $provider) {
    $work = prepareWorkDispatchImport($this);
    $before = $work->groups;
    Mail::fake();
    Notification::fake();
    $text = TeachingWorkDispatchFixture::teacherTaskTestText($provider);
    $path = 'Versand/Aufgaben/Versand_2026-10-04_16-35-22/Versandprotokoll.txt';
    $payload = workFolderPayload([], [$path => $text], false);
    $url = "/api/admin/teaching/course_works/{$work->id}/import-folder";

    $this->postJson($url, $payload)->assertOk();
    $status = $work->fresh()->status;
    expect($status['dispatch_logs'])->toHaveCount(1);
    expect($status['dispatch_logs'][0]['purpose'])->toBe('tasks');
    expect($status['dispatch_logs'][0]['mode'])->toBe('teacher_test');
    expect($status['dispatch_logs'][0]['recipient_scope'])->toBe('teacher');
    expect($status['dispatch_notifications'] ?? [])->toBe([]);
    expect($status['dispatch_attempts'] ?? [])->toBe([]);
    expect($work->fresh()->groups)->toEqual($before);
    expect(Storage::disk('local')->get($status['dispatch_logs'][0]['file_path']))->toBe($text);
    $this->postJson($url, $payload)->assertOk();
    expect($work->fresh()->status)->toBe($status);
    Mail::assertNothingSent();
    Notification::assertNothingSent();
})->with(['Postmark', 'Office']);

test('teacher test folder logs are archived without grades or student dispatch flags', function (string $subject) {
    $work = prepareWorkDispatchImport($this);
    Mail::fake();
    Notification::fake();
    $path = 'Versand/Ergebnisse/Versand_2026-10-04_02-47-41/Versandprotokoll.txt';
    $text = TeachingWorkDispatchFixture::teacherTestText($subject);
    $url = "/api/admin/teaching/course_works/{$work->id}/import-folder";
    $this->postJson($url, workFolderPayload([], [$path => $text], false))->assertOk();
    $status = $work->fresh()->status;
    expect($status['dispatch_logs'])->toHaveCount(1)
        ->and($status['dispatch_notifications'] ?? [])->toBe([])->and($status['dispatch_attempts'] ?? [])->toBe([]);
    expect(Storage::disk('local')->get($status['dispatch_logs'][0]['file_path']))->toBe($text);
    $this->postJson($url, workFolderPayload([], [$path => $text], false))->assertOk();
    expect($work->fresh()->status['dispatch_logs'])->toHaveCount(1);
    $invalidSubject = 'Andere Nachricht: E-Mails';
    $response = $this->postJson($url, workFolderPayload([], [$path => TeachingWorkDispatchFixture::teacherTestText($invalidSubject)], false))->assertUnprocessable();
    expect(implode(' ', array_merge(...array_values($response->json('errors')))))->toContain($path)->toContain($invalidSubject);
    expect($work->fresh()->status)->toBe($status);
    Mail::assertNothingSent();
    Notification::assertNothingSent();
})->with(['Test der Ergebnisbenachrichtigung: E-Mails', 'Formatierungstest der Ergebnisbenachrichtigung: E-Mails', 'Test der Ergebnisbenachrichtigung: Abweichender Titel']);

test('one folder imports evaluations and result notifications atomically while excluding task tests and rescans changed contents', function () {
    $work = prepareWorkDispatchImport($this);
    Mail::fake();
    Notification::fake();
    $url = "/api/admin/teaching/course_works/{$work->id}/import-folder";
    $payload = workFolderPayload();
    $response = $this->postJson($url, $payload)->assertOk();
    expect($response->json('summary.messages'))->toHaveCount(2)
        ->and($work->fresh()->groups[0]['grades'][0]['grade'])->toBe('4.5')
        ->and($work->fresh()->groups[1]['points'][0]['points'])->toBe(3);
    $status = $work->fresh()->status;
    expect($status['evaluation_pdfs'])->toHaveCount(2)->and($status['dispatch_logs'])->toHaveCount(1)
        ->and($status['dispatch_notifications'])->toHaveCount(1)
        ->and($status['dispatch_notifications'][0]['purpose'])->toBe('results')
        ->and($status['folder_import_sources'])->toHaveCount(6)
        ->and($status['dispatch_attempts'])->toHaveCount(1);
    $this->postJson($url, workFolderPayload())->assertOk();
    expect($work->fresh()->status)->toBe($status);
    $groups = $work->fresh()->groups;
    $groups[0]['grades'][0]['grade'] = '3.5';
    $groups[0]['points'][0]['points'] = 3.5;
    $work->update(['groups' => $groups]);
    app(TeachingCourseWorkEntrySyncService::class)->syncWork($work);
    $this->postJson($url, workFolderPayload())->assertOk();
    expect($work->fresh()->groups[0]['grades'][0]['grade'])->toBe('3.5');
    $changed = workFolderPayload();
    $documents = json_decode($changed['documents'], true);
    foreach ($documents as &$document) {
        if (str_ends_with($document['path'], '.md')) {
            $document['text'] = str_replace(['2,5', '4,5'], ['2,0', '4,0'], $document['text']);
        }
    }
    unset($document);
    $recipients = TeachingWorkDispatchFixture::recipients();
    $recipients[0]['Providerkennung'] = 'aaaaaaaa-aaaa-4aaa-8aaa-aaaaaaaaaaaa';
    $recipients[0]['Providerzeit'] = '2026-10-05T03:15:00+02:00';
    $documents[] = ['path' => $changed['folder'].'/Versand/Ergebnisse/Versand_2026-10-05_03-15-00/Versandprotokoll.txt', 'text' => TeachingWorkDispatchFixture::text($recipients)];
    $changed['documents'] = json_encode($documents, JSON_THROW_ON_ERROR);
    $changed['pdfs'][1] = UploadedFile::fake()->createWithContent('Beurteilung_Van Alpha_Ada.pdf', "%PDF-1.4\n% Updated original\n%%EOF\n");
    $this->postJson($url, $changed)->assertOk();
    $fresh = $work->fresh();
    expect($fresh->groups[0]['grades'][0]['grade'])->toBe('4')
        ->and($fresh->status['dispatch_logs'])->toHaveCount(2)
        ->and($fresh->status['dispatch_notifications'])->toHaveCount(2)
        ->and($fresh->status['evaluation_pdfs'])->toHaveCount(2)
        ->and($fresh->status['evaluation_pdfs'][1]['sha256'])->not->toBe($status['evaluation_pdfs'][1]['sha256']);
    $this->postJson($url, $changed)->assertOk();
    expect($work->fresh()->status)->toBe($fresh->status);
    $this->putJson("/api/admin/teaching/course_works/{$work->id}", ['status' => ['folder_import_sources' => []]])->assertOk();
    expect($work->fresh()->status['folder_import_sources'])->toBe($fresh->status['folder_import_sources']);
    Mail::assertNothingSent();
    Notification::assertNothingSent();
});

test('folder import accepts absent optional types and retains existing history', function (string $part) {
    $work = prepareWorkDispatchImport($this);
    $url = "/api/admin/teaching/course_works/{$work->id}/import-folder";
    $payload = match ($part) {
        'evaluations' => workFolderPayload(null, [], false),
        'tasks' => workFolderPayload([], ['Versand/Aufgaben/Versand_2026-10-02_17-02-40/Versandprotokoll.txt' => TeachingWorkDispatchFixture::tasksText(true)], false),
        'results' => workFolderPayload([], ['Versand/Ergebnisse/Versand_2026-10-04_02-12-33/Versandprotokoll.txt' => TeachingWorkDispatchFixture::text()], false),
        default => workFolderPayload([], [], false),
    };
    $before = $work->groups;
    $response = $this->postJson($url, $payload)->assertOk();
    expect($response->json('summary.missing'))->not->toBe([]);
    if ($part === 'empty') {
        expect($work->fresh()->status)->toBe(['manual' => 'Keep']);
    } elseif ($part !== 'evaluations') {
        expect($work->fresh()->groups)->toEqual($before);
    }
    if ($part === 'tasks') {
        expect($work->fresh()->status)->toBe(['manual' => 'Keep']);
    }
    $this->postJson($url, workFolderPayload())->assertOk();
    $status = $work->fresh()->status;
    $this->postJson($url, $payload)->assertOk();
    expect($work->fresh()->status)->toBe($status);
})->with(['evaluations', 'tasks', 'results', 'empty']);

test('folder imports accept different source dates while preserving work group dates and deadlines', function () {
    $work = prepareWorkDispatchImport($this);
    $groups = array_map(fn (array $group): array => [...$group, 'date' => '2026-09-29'], $work->groups);
    $work->update(['date_for_all_groups' => '2026-09-29', 'finish_until_date' => '2026-10-10', 'groups' => $groups]);
    app(TeachingCourseWorkEntrySyncService::class)->syncWork($work);
    $otherWork = TeachingCourseWork::create(['teaching_course_id' => $work->teaching_course_id, 'type' => $work->type,
        'title' => $work->title, 'date_for_all_groups' => '2026-10-02', 'groups' => [], 'status' => ['other' => 'Keep']]);
    $payload = workFolderPayload();
    $payload['documents'] = str_replace('2026-10-02_IT-Grundlagen_INF1', '2026-10-05_IT-Grundlagen_INF1', $payload['documents']);

    $this->postJson("/api/admin/teaching/course_works/{$work->id}/import-folder", $payload)->assertSuccessful();

    $work->refresh();
    expect($work->date_for_all_groups->format('Y-m-d'))->toBe('2026-09-29')
        ->and($work->finish_until_date->format('Y-m-d'))->toBe('2026-10-10')
        ->and(array_column($work->groups, 'date'))->toBe(['2026-09-29', '2026-09-29'])
        ->and($work->groups[0]['points'][0]['points'])->toBe(4.5)
        ->and($work->status['dispatch_notifications'])->toHaveCount(1)
        ->and($work->status['dispatch_notifications'][0]['sent_at'])->toBe('2026-10-04T00:15:39Z')
        ->and($otherWork->fresh()->status)->toBe(['other' => 'Keep']);
});

test('folder import uses the explicitly selected work despite different titles and another matching work', function (string $title) {
    $work = prepareWorkDispatchImport($this);
    $work->update(['title' => $title]);
    $otherWork = TeachingCourseWork::create(['teaching_course_id' => $this->course->id, 'title' => 'Übung: E-Mails',
        'date_for_all_groups' => '2026-10-02', 'groups' => [], 'status' => ['other' => 'Keep']]);
    $otherBefore = $otherWork->fresh()->getAttributes();
    Mail::fake();
    Notification::fake();

    $this->postJson("/api/admin/teaching/course_works/{$work->id}/import-folder", workFolderPayload())->assertOk();

    $work->refresh();
    expect($work->title)->toBe($title)
        ->and($work->groups[0]['points'][0]['points'])->toBe(4.5)
        ->and($work->status['evaluation_pdfs'])->toHaveCount(2)
        ->and($work->status['dispatch_logs'])->toHaveCount(1)
        ->and($work->status['dispatch_notifications'])->toHaveCount(1)
        ->and($work->status['dispatch_notifications'][0]['student_id'])->toBe($this->student->id)
        ->and($work->status['dispatch_attempts'])->toHaveCount(1)
        ->and($otherWork->fresh()->getAttributes())->toBe($otherBefore);
    Mail::assertNothingSent();
    Notification::assertNothingSent();
})->with(['E-Mail', 'Übung: E-Mail schreiben', 'Übung: E-Mails']);

test('folder errors leave grades entries original files and notification history intact', function (string $case) {
    $work = prepareWorkDispatchImport($this);
    $url = "/api/admin/teaching/course_works/{$work->id}/import-folder";
    $payload = workFolderPayload();
    $documents = json_decode($payload['documents'], true);
    if ($case === 'unmapped result') {
        $documents[4]['text'] = str_replace('ada@example.test', 'other@example.test', $documents[4]['text']);
    }
    if ($case === 'type contradiction') {
        $documents[4]['path'] = str_replace('/Ergebnisse/', '/Aufgaben/', $documents[4]['path']);
    }
    if ($case === 'wrong work') {
        $documents[0]['text'] = str_replace('E-Mails', 'Other work', $documents[0]['text']);
    }
    if ($case === 'unknown assessment person') {
        $payload = workFolderPayload(TeachingWorkEvaluationFixture::reports());
        $documents = json_decode($payload['documents'], true);
    }
    if ($case === 'different roots') {
        $documents[4]['path'] = 'Other/'.$documents[4]['path'];
    }
    if ($case === 'duplicate source') {
        $documents[] = $documents[4];
    }
    if ($case === 'traversal') {
        $documents[4]['path'] = str_replace('/Ergebnisse/', '/../Ergebnisse/', $documents[4]['path']);
    }
    if ($case === 'partial assessment') {
        unset($documents[2]);
        $documents = array_values($documents);
    }
    $payload['documents'] = json_encode($documents, JSON_THROW_ON_ERROR);
    $before = $work->fresh()->getAttributes();
    $entries = TeachingCourseStudentEntry::where('teaching_course_id', $this->course->id)->get()->toArray();
    $this->postJson($url, $payload)->assertUnprocessable();
    expect($work->fresh()->getAttributes())->toBe($before)
        ->and(TeachingCourseStudentEntry::where('teaching_course_id', $this->course->id)->get()->toArray())->toBe($entries)
        ->and(Storage::disk('local')->allFiles())->toBe([]);
})->with(['unmapped result', 'type contradiction', 'wrong work', 'unknown assessment person', 'different roots', 'duplicate source', 'traversal', 'partial assessment']);

test('folder import preserves old files and state when a later protocol fails after new PDF storage', function () {
    $work = prepareWorkDispatchImport($this);
    $url = "/api/admin/teaching/course_works/{$work->id}/import-folder";
    $this->postJson($url, workFolderPayload())->assertOk();
    $before = $work->fresh()->getAttributes();
    $files = Storage::disk('local')->allFiles();
    $payload = workFolderPayload();
    $payload['pdfs'][1] = UploadedFile::fake()->createWithContent('Beurteilung_Van Alpha_Ada.pdf', "%PDF-1.4\n% Changed source\n%%EOF\n");
    $documents = json_decode($payload['documents'], true);
    $documents[] = ['path' => $payload['folder'].'/Versand/Ergebnisse/Versand_2026-10-05_03-15-00/Versandprotokoll.txt',
        'text' => str_replace('ada@example.test', 'other@example.test', TeachingWorkDispatchFixture::text())];
    $payload['documents'] = json_encode($documents, JSON_THROW_ON_ERROR);
    $this->postJson($url, $payload)->assertUnprocessable();
    expect($work->fresh()->getAttributes())->toBe($before)->and(Storage::disk('local')->allFiles())->toBe($files);
});

test('folder import blocks unauthorized roles and foreign school access before mutation', function (string $actor) {
    $work = prepareWorkDispatchImport($this);
    $user = $actor === 'foreign school'
        ? User::factory()->create(['school_id' => $this->otherSchool->id, 'schoolyear_id' => $this->otherSchoolyear->id])->assignRole('teacher')
        : $this->{$actor};
    $this->actingAs($user, 'sanctum')->postJson("/api/admin/teaching/course_works/{$work->id}/import-folder", workFolderPayload())->assertForbidden();
    expect($work->fresh()->status)->toBe(['manual' => 'Keep'])->and(Storage::disk('local')->allFiles())->toBe([]);
})->with(['student', 'regularUser', 'foreign school']);

test('tasks and results remain separate across previews reimports and normal work updates', function (bool $legacy) {
    $work = prepareWorkDispatchImport($this);
    $url = "/api/admin/teaching/course_works/{$work->id}/import-dispatch";
    $file = fn (): UploadedFile => UploadedFile::fake()->createWithContent('Versandprotokoll.txt', TeachingWorkDispatchFixture::tasksText($legacy));
    $this->postJson($url, ['protocol' => $file(), 'purpose' => 'results'])->assertUnprocessable()->assertJsonValidationErrors('protocol');
    $this->postJson($url, ['protocol' => TeachingWorkDispatchFixture::upload(), 'purpose' => 'tasks'])->assertUnprocessable()->assertJsonValidationErrors('protocol');
    $preview = $this->postJson($url, ['protocol' => $file(), 'purpose' => 'tasks'])->assertOk()->json('preview');
    expect($preview['purpose'])->toBe('tasks')->and($preview['can_import'])->toBeTrue();
    $this->postJson($url, ['protocol' => $file(), 'purpose' => 'tasks', 'apply' => true, 'hash' => $preview['hash']])->assertOk();
    $status = $work->fresh()->status;
    expect($status['dispatch_logs'][0]['purpose'])->toBe('tasks');
    if ($legacy) {
        expect($status['dispatch_notifications'])->toBe([])->and($status['dispatch_attempts'])->toHaveCount(2)
            ->and($status['dispatch_attempts'][0]['mode'])->toBe('test')
            ->and($status['dispatch_attempts'][0]['sent_at'])->toBe('2026-10-02T15:02:40Z');
    } else {
        expect($status['dispatch_notifications'])->toHaveCount(1)
            ->and($status['dispatch_notifications'][0]['purpose'])->toBe('tasks')
            ->and($status['dispatch_notifications'][0]['sent_at'])->toBe('2026-10-01T15:02:40Z');
    }
    $again = $this->postJson($url, ['protocol' => $file(), 'purpose' => 'tasks'])->assertOk()->json('preview');
    expect($again['already_imported'])->toBeTrue();
    $this->postJson($url, ['protocol' => $file(), 'purpose' => 'tasks', 'apply' => true, 'hash' => $again['hash']])->assertOk();
    expect($work->fresh()->status)->toBe($status);
    $result = $this->postJson($url, ['protocol' => TeachingWorkDispatchFixture::upload(), 'purpose' => 'results'])->assertOk()->json('preview');
    $this->postJson($url, ['protocol' => TeachingWorkDispatchFixture::upload(), 'purpose' => 'results', 'apply' => true, 'hash' => $result['hash']])->assertOk();
    $combined = $work->fresh()->status;
    expect(array_column($combined['dispatch_logs'], 'purpose'))->toBe(['tasks', 'results'])
        ->and(collect($combined['dispatch_notifications'])->where('purpose', 'results')->count())->toBe(1);
    $this->getJson("/api/admin/teaching/course_works/{$work->id}/dispatch/{$combined['dispatch_logs'][0]['sha256']}")->assertOk()->assertStreamedContent(TeachingWorkDispatchFixture::tasksText($legacy));
    $this->putJson("/api/admin/teaching/course_works/{$work->id}", ['status' => ['dispatch_attempts' => [], 'dispatch_notifications' => []]])->assertOk();
    expect($work->fresh()->status['dispatch_attempts'])->toBe($combined['dispatch_attempts'])
        ->and($work->fresh()->status['dispatch_notifications'])->toBe($combined['dispatch_notifications']);
})->with(['historical Mailpit' => true, 'structured live tasks' => false]);

test('confirmed Mailpit sends advance the local workflow without becoming real student dispatches', function (bool $local, bool $confirmed) {
    $work = prepareWorkDispatchImport($this);
    $work->update(['date_for_all_groups' => '2026-10-04']);
    $this->app['env'] = $local ? 'local' : 'production';
    Mail::fake();
    Notification::fake();
    $text = TeachingWorkDispatchFixture::mailpitTasksText();
    if (! $confirmed) {
        $text = str_replace('lokaler Eingang in Mailpit bestätigt', 'vorbereitet', $text);
    }
    $payload = workFolderPayload([], ['Versand/Aufgaben/Versand_2026-10-04_16-27-31/Versandprotokoll.txt' => $text], false);
    $payload['folder'] = str_replace('2026-10-02', '2026-10-04', $payload['folder']);
    $payload['documents'] = str_replace('2026-10-02_IT-Grundlagen_Test', '2026-10-04_IT-Grundlagen_Test', $payload['documents']);
    $url = "/api/admin/teaching/course_works/{$work->id}/import-folder";
    $this->postJson($url, $payload)->assertOk();
    $work->refresh();
    expect($work->status['dispatch_notifications'] ?? [])->toBe([]);
    $localRecords = collect($work->status['dispatch_attempts'] ?? [])->where('mode', 'mailpit');
    expect($localRecords->isNotEmpty())->toBe($local && $confirmed);
    $sources = app(TeachingWorkFolderImport::class)->availabilitySources($work, [], []);
    expect(count($sources))->toBe($local && $confirmed ? $localRecords->count() : 0);
    if ($local && $confirmed) {
        expect($sources[0]['test_transport'])->toBe('mailpit');
        $this->postJson($url, $payload)->assertOk();
        expect($work->fresh()->status['dispatch_attempts'])->toBe($work->status['dispatch_attempts']);
        $this->app['env'] = 'production';
        expect(app(TeachingWorkFolderImport::class)->availabilitySources($work, [], []))->toBe([]);
    }
    Mail::assertNothingSent();
    Notification::assertNothingSent();
})->with([[true, true], [true, false], [false, true]]);

test('JSON folder excludes Mailpit tasks while preserving assessments and confirmed Office dispatches', function (bool $withOffice) {
    $work = prepareWorkDispatchImport($this);
    $package = jsonAssessmentForWork($this, $work);
    Mail::fake();
    Notification::fake();
    $text = TeachingWorkDispatchFixture::mailpitTasksText();
    $folder = '2026-10-04_Test';
    $documents = [['path' => $folder.'/Versand/Aufgaben/Versand_2026-10-04_16-27-31/Versandprotokoll.txt', 'text' => $text]];
    if ($withOffice) {
        $documents[] = ['path' => $folder.'/Versand/Aufgaben/Versand_2026-10-05_14-43-06/Versandprotokoll.txt', 'text' => TeachingWorkDispatchFixture::combinedTasksText()];
    }
    $payload = ['package' => TeachingWorkJsonFixture::upload($package), 'folder' => $folder, 'documents' => json_encode($documents, JSON_THROW_ON_ERROR)];
    $url = "/api/admin/teaching/course_works/{$work->id}/import-json";

    $preview = $this->postJson($url, $payload)->assertOk()->json('preview');

    expect($preview['can_import'])->toBeTrue()
        ->and($preview['dispatches'])->toHaveCount($withOffice ? 1 : 0)
        ->and($work->fresh()->status['dispatch_logs'] ?? [])->toBe([]);
    $this->postJson($url, $payload + ['apply' => true, 'hash' => $preview['hash']])->assertOk();

    $status = $work->fresh()->status;
    expect($status['dispatch_logs'] ?? [])->toHaveCount($withOffice ? 1 : 0)
        ->and($status['dispatch_notifications'] ?? [])->toHaveCount($withOffice ? 1 : 0)
        ->and($status['dispatch_attempts'] ?? [])->toBe([])
        ->and($status['assessment_json_imports'])->toHaveCount(1)
        ->and(array_keys($status['folder_import_sources'] ?? []))->not->toContain('versand/aufgaben/versand_2026-10-04_16-27-31/versandprotokoll.txt');
    if ($withOffice) {
        expect(Storage::disk('local')->get($status['dispatch_logs'][0]['file_path']))->toBe(TeachingWorkDispatchFixture::combinedTasksText());
    }
    Mail::assertNothingSent();
    Notification::assertNothingSent();
})->with([true, false]);

test('folder import archives stopped Postmark and confirmed Outlook tasks without changing grades or sending mail', function () {
    $work = prepareWorkDispatchImport($this);
    $before = $work->groups;
    Mail::fake();
    Notification::fake();
    $stopped = TeachingWorkDispatchFixture::combinedTasksText('Postmark', true);
    $outlook = TeachingWorkDispatchFixture::combinedTasksText();
    $payload = workFolderPayload([], [
        'Versand/Aufgaben/Versand_2026-10-04_16-41-31/Versandprotokoll.txt' => $stopped,
        'Versand/Aufgaben/Versand_2026-10-04_16-56-40/Versandprotokoll.txt' => $outlook,
    ], false);

    $this->postJson("/api/admin/teaching/course_works/{$work->id}/import-folder", $payload)->assertSuccessful();

    $status = $work->fresh()->status;
    expect($status['dispatch_logs'])->toHaveCount(2)->and($status['dispatch_notifications'])->toHaveCount(1)
        ->and($status['dispatch_notifications'][0]['student_id'])->toBe($this->student->id)
        ->and($status['dispatch_notifications'][0]['purpose'])->toBe('tasks')
        ->and($status['dispatch_notifications'][0]['sent_at'])->toBe('2026-10-04T14:59:41.131Z')
        ->and($status['dispatch_attempts'])->toHaveCount(1)->and($work->fresh()->groups)->toEqual($before);
    expect(Storage::disk('local')->get($status['dispatch_logs'][0]['file_path']))->toBe($stopped);
    expect(Storage::disk('local')->get($status['dispatch_logs'][1]['file_path']))->toBe($outlook);
    $this->postJson("/api/admin/teaching/course_works/{$work->id}/import-folder", $payload)->assertSuccessful();
    expect($work->fresh()->status)->toBe($status);
    Mail::assertNothingSent();
    Notification::assertNothingSent();
});

test('Outlook preview requires consistent sent-folder evidence for a live task marker', function (string $case) {
    $work = prepareWorkDispatchImport($this);
    $text = TeachingWorkDispatchFixture::combinedTasksText();
    $jsonStart = strpos($text, '{');
    $metadata = json_decode(substr($text, $jsonStart), true, 32, JSON_THROW_ON_ERROR);
    $field = ['not confirmed' => 'SentConfirmed', 'attachments not verified' => 'AttachmentsVerified',
        'different recipient' => 'To', 'different subject' => 'Subject', 'different account' => 'Account',
        'different message' => 'InternetMessageID', 'different entry' => 'SentEntryID', 'different store' => 'SentStoreID',
        'different time' => 'SentOn', 'different attachment' => 'Attachments'][$case];
    $metadata['Empfaenger'][0]['Office_Zustand'][$field] = match ($field) {
        'SentConfirmed', 'AttachmentsVerified' => false,
        'Attachments' => [['Name' => 'Tasks.pdf', 'SHA256' => str_repeat('b', 64)]],
        default => 'different',
    };
    $text = substr($text, 0, $jsonStart).json_encode($metadata, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);

    $preview = $this->postJson("/api/admin/teaching/course_works/{$work->id}/import-dispatch", [
        'protocol' => UploadedFile::fake()->createWithContent('Versandprotokoll.txt', $text), 'purpose' => 'tasks',
    ])->assertSuccessful()->json('preview');

    expect($preview['rows'][0]['accepted'])->toBeFalse()->and($preview['rows'][0]['sent_at'])->toBeNull()
        ->and($work->fresh()->status)->toBe(['manual' => 'Keep']);
})->with(['not confirmed', 'attachments not verified', 'different recipient', 'different subject', 'different account',
    'different message', 'different entry', 'different store', 'different time', 'different attachment']);

test('historical task preview enforces the same participant and work assignment checks', function () {
    $work = prepareWorkDispatchImport($this);
    $text = str_replace('ada@example.test', 'other@example.test', TeachingWorkDispatchFixture::tasksText(true));
    $url = "/api/admin/teaching/course_works/{$work->id}/import-dispatch";
    $file = fn (): UploadedFile => UploadedFile::fake()->createWithContent('Versandprotokoll.txt', $text);
    $preview = $this->postJson($url, ['protocol' => $file(), 'purpose' => 'tasks'])->assertOk()->json('preview');
    expect($preview['can_import'])->toBeFalse();
    $this->postJson($url, ['protocol' => $file(), 'purpose' => 'tasks', 'apply' => true, 'hash' => $preview['hash']])->assertUnprocessable();
    expect($work->fresh()->status)->toBe(['manual' => 'Keep']);
});

test('teacher only result logs can be archived without implying any student notification', function () {
    $work = prepareWorkDispatchImport($this);
    $url = "/api/admin/teaching/course_works/{$work->id}/import-dispatch";
    $file = fn (): UploadedFile => TeachingWorkDispatchFixture::upload([TeachingWorkDispatchFixture::recipients()[2]]);
    $preview = $this->postJson($url, ['protocol' => $file(), 'purpose' => 'results'])->assertOk()->json('preview');
    expect($preview['rows'][0]['accepted'])->toBeFalse()->and($preview['rows'][0]['student_id'])->toBeNull();
    $this->postJson($url, ['protocol' => $file(), 'purpose' => 'results', 'apply' => true, 'hash' => $preview['hash']])->assertOk();
    expect($work->fresh()->status['dispatch_notifications'])->toBe([])->and($work->fresh()->status['dispatch_attempts'])->toBe([]);
});

test('dispatch preview imports provider time and private original once while preserving grades and failed recipients', function () {
    $work = prepareWorkDispatchImport($this);
    Mail::fake();
    Notification::fake();
    $before = $work->groups;
    $url = "/api/admin/teaching/course_works/{$work->id}/import-dispatch";
    $preview = $this->postJson($url, ['protocol' => TeachingWorkDispatchFixture::upload()])->assertOk()->json('preview');
    expect($preview['rows'][0]['sent_at'])->toBe('2026-10-04T00:15:39Z')
        ->and($preview['rows'][1]['accepted'])->toBeFalse()
        ->and($preview['rows'][2]['student_id'])->toBeNull()
        ->and($work->fresh()->status)->toBe(['manual' => 'Keep']);
    expect(Storage::disk('local')->allFiles())->toBe([]);

    $this->postJson($url, ['protocol' => TeachingWorkDispatchFixture::upload(), 'apply' => true, 'hash' => $preview['hash']])->assertOk();
    $status = $work->fresh()->status;
    expect($status['dispatch_logs'])->toHaveCount(1)
        ->and($status['dispatch_notifications'])->toHaveCount(1)
        ->and($status['dispatch_notifications'][0]['student_id'])->toBe($this->student->id)
        ->and($status['dispatch_notifications'][0]['sent_at'])->toBe('2026-10-04T00:15:39Z')
        ->and($work->fresh()->groups)->toEqual($before);
    expect(Storage::disk('local')->get($status['dispatch_logs'][0]['file_path']))->toBe(TeachingWorkDispatchFixture::text());
    $this->getJson("/api/admin/teaching/course_works/{$work->id}/dispatch/{$status['dispatch_logs'][0]['sha256']}")
        ->assertOk()->assertHeader('Content-Type', 'text/plain; charset=UTF-8')->assertStreamedContent(TeachingWorkDispatchFixture::text());
    $this->getJson("/api/admin/teaching/course_works/{$work->id}/dispatch/".str_repeat('f', 64))->assertNotFound();

    $second = $this->postJson($url, ['protocol' => TeachingWorkDispatchFixture::upload()])->assertOk()->json('preview');
    expect($second['already_imported'])->toBeTrue();
    $this->postJson($url, ['protocol' => TeachingWorkDispatchFixture::upload(), 'apply' => true, 'hash' => $second['hash']])->assertOk();
    expect($work->fresh()->status)->toBe($status);
    $this->putJson("/api/admin/teaching/course_works/{$work->id}", ['status' => ['dispatch_logs' => [], 'dispatch_notifications' => []]])->assertOk();
    expect($work->fresh()->status['dispatch_notifications'])->toBe($status['dispatch_notifications'])
        ->and($work->fresh()->status['dispatch_logs'])->toBe($status['dispatch_logs']);
    $failed = TeachingWorkDispatchFixture::recipients();
    $failed[0]['HTTPStatus'] = '500';
    $failedPreview = $this->postJson($url, ['protocol' => TeachingWorkDispatchFixture::upload($failed)])->assertOk()->json('preview');
    $this->postJson($url, ['protocol' => TeachingWorkDispatchFixture::upload($failed), 'apply' => true, 'hash' => $failedPreview['hash']])->assertOk();
    expect($work->fresh()->status['dispatch_notifications'])->toBe($status['dispatch_notifications'])
        ->and($work->fresh()->status['dispatch_logs'])->toHaveCount(2);
    Mail::assertNothingSent();
    Notification::assertNothingSent();
});

test('dispatch archives unsuccessful and test sends without creating successful notification markers', function (array $recipient, array $metadata) {
    $work = prepareWorkDispatchImport($this);
    $recipients = TeachingWorkDispatchFixture::recipients();
    $recipients[0] = array_replace($recipients[0], $recipient);
    $url = "/api/admin/teaching/course_works/{$work->id}/import-dispatch";
    $preview = $this->postJson($url, ['protocol' => TeachingWorkDispatchFixture::upload($recipients, $metadata)])->assertOk()->json('preview');

    $this->postJson($url, ['protocol' => TeachingWorkDispatchFixture::upload($recipients, $metadata), 'apply' => true, 'hash' => $preview['hash']])->assertOk();

    expect($work->fresh()->status['dispatch_notifications'])->toBe([])
        ->and($work->fresh()->status['dispatch_logs'])->toHaveCount(1);
})->with([
    'mailpit recipient' => [['Modus' => 'Testversand (Mailpit)'], []],
    'test metadata' => [[], ['Modus' => 'Testversand (Mailpit)']],
    'sandbox server' => [[], ['AktuelleServerpruefung' => ['DeliveryType' => 'Sandbox']]],
    'rejected status' => [['Status' => 'Fehlgeschlagen'], []],
    'queued provider' => [['Providerstatus' => 'Queued'], []],
    'http failure' => [['HTTPStatus' => 422], []],
    'provider failure' => [['PostmarkFehlercode' => 10], []],
    'error text' => [['Fehler' => 'Failed'], []],
    'missing provider identifier' => [['Providerkennung' => ''], []],
    'missing provider time' => [['Providerzeit' => ''], []],
    'timezone missing' => [['Providerzeit' => '2026-10-04T02:15:39'], []],
    'invalid calendar date' => [['Providerzeit' => '2026-02-30T02:15:39+01:00'], []],
    'before assessment' => [['Providerzeit' => '2026-10-01T02:15:39+02:00'], []],
]);

test('dispatch preview blocks unknown ambiguous canceled foreign course and wrong email recipients without writing', function (string $case) {
    $work = prepareWorkDispatchImport($this);
    $recipients = TeachingWorkDispatchFixture::recipients();
    if ($case === 'unknown') {
        $recipients[0]['Nachname'] = 'Unknown';
    }
    if ($case === 'wrong email') {
        $recipients[0]['To'] = 'other@example.test';
    }
    if ($case === 'wrong course') {
        $recipients[0]['Kurs'] = 'INF 2';
    }
    if ($case === 'canceled') {
        $this->course->teachingCourseStudents()->where('user_id', $this->student->id)->update(['canceled_at' => now()]);
    }
    if ($case === 'no work assignment') {
        $work->update(['groups' => [$work->groups[1]]]);
        app(TeachingCourseWorkEntrySyncService::class)->syncGroupStudentIndex($work->fresh());
    }
    if ($case === 'ambiguous') {
        $duplicate = User::factory()->create(['school_id' => $this->school->id, 'first_name' => 'Ada', 'last_name' => 'Van Alpha', 'schoolclass' => '1A']);
        $this->course->teachingCourseStudents()->create(['user_id' => $duplicate->id]);
    }
    if ($case === 'provider collision') {
        $recipients[1] = array_replace($recipients[0], ['Vorname' => 'Bea', 'Nachname' => 'Beta', 'To' => 'bea@example.test']);
    }
    if ($case === 'teacher provider collision') {
        $recipients[2]['Providerkennung'] = $recipients[0]['Providerkennung'];
    }
    $url = "/api/admin/teaching/course_works/{$work->id}/import-dispatch";
    $preview = $this->postJson($url, ['protocol' => TeachingWorkDispatchFixture::upload($recipients)])->assertOk()->json('preview');

    expect($preview['can_import'])->toBeFalse();
    $this->postJson($url, ['protocol' => TeachingWorkDispatchFixture::upload($recipients), 'apply' => true, 'hash' => $preview['hash']])->assertUnprocessable();
    expect($work->fresh()->status)->toBe(['manual' => 'Keep'])
        ->and(Storage::disk('local')->allFiles())->toBe([]);
})->with(['unknown', 'wrong email', 'wrong course', 'canceled', 'no work assignment', 'ambiguous', 'provider collision', 'teacher provider collision']);

test('dispatch rejects malformed uploads and ambiguous work titles without changing the database', function () {
    $work = prepareWorkDispatchImport($this);
    $url = "/api/admin/teaching/course_works/{$work->id}/import-dispatch";
    $this->postJson($url, [])->assertUnprocessable()->assertJsonValidationErrors('protocol');
    $this->postJson($url, ['protocol' => UploadedFile::fake()->createWithContent('Versandprotokoll.txt', 'Invalid protocol')])->assertUnprocessable()->assertJsonValidationErrors('protocol');
    TeachingCourseWork::create(['teaching_course_id' => $this->course->id, 'title' => 'E-Mails', 'date_for_all_groups' => '2026-10-02']);
    $this->postJson($url, ['protocol' => TeachingWorkDispatchFixture::upload()])->assertUnprocessable()->assertJsonValidationErrors('protocol');
    expect($work->fresh()->status)->toBe(['manual' => 'Keep'])
        ->and(Storage::disk('local')->allFiles())->toBe([]);
});

test('a test dispatch heading never creates live markers even with inconsistent live metadata', function () {
    $work = prepareWorkDispatchImport($this);
    $text = str_replace('LIVE-VERSAND (POSTMARK)', 'TESTVERSAND (MAILPIT)', TeachingWorkDispatchFixture::text());
    $url = "/api/admin/teaching/course_works/{$work->id}/import-dispatch";
    $file = fn (): UploadedFile => UploadedFile::fake()->createWithContent('Versandprotokoll.txt', $text);
    $preview = $this->postJson($url, ['protocol' => $file()])->assertOk()->json('preview');

    $this->postJson($url, ['protocol' => $file(), 'apply' => true, 'hash' => $preview['hash']])->assertOk();

    expect($work->fresh()->status['dispatch_notifications'])->toBe([]);
});

test('dispatch apply rejects a stale preview and mismatched work identity without files or notification writes', function () {
    $work = prepareWorkDispatchImport($this);
    $url = "/api/admin/teaching/course_works/{$work->id}/import-dispatch";
    $preview = $this->postJson($url, ['protocol' => TeachingWorkDispatchFixture::upload()])->assertOk()->json('preview');
    $work->update(['description' => 'Changed']);
    $this->postJson($url, ['protocol' => TeachingWorkDispatchFixture::upload(), 'apply' => true, 'hash' => $preview['hash']])->assertConflict();
    $this->postJson($url, ['protocol' => TeachingWorkDispatchFixture::upload(null, ['Leistungsfeststellung' => 'C:/source/2026-02-30_wrong'])])->assertUnprocessable()->assertJsonValidationErrors('protocol');
    $work->update(['title' => 'Other assignment']);
    $this->postJson($url, ['protocol' => TeachingWorkDispatchFixture::upload()])->assertUnprocessable()->assertJsonValidationErrors('protocol');
    expect($work->fresh()->status)->toBe(['manual' => 'Keep'])
        ->and(Storage::disk('local')->allFiles())->toBe([]);
});

test('dispatch rejects import and download for unauthorized users and foreign schools', function (string $actor) {
    $work = prepareWorkDispatchImport($this);
    $user = $actor === 'foreign school'
        ? User::factory()->create(['school_id' => $this->otherSchool->id, 'schoolyear_id' => $this->otherSchoolyear->id])->assignRole('teacher')
        : $this->{$actor};
    $this->actingAs($user, 'sanctum');

    $this->postJson("/api/admin/teaching/course_works/{$work->id}/import-dispatch", ['protocol' => TeachingWorkDispatchFixture::upload()])->assertForbidden();
    $this->getJson("/api/admin/teaching/course_works/{$work->id}/dispatch/".str_repeat('a', 64))->assertForbidden();
    expect($work->fresh()->status)->toBe(['manual' => 'Keep']);
})->with(['student', 'regularUser', 'foreign school']);

function prepareWorkEvaluationImport(object $context): TeachingCourseWork
{
    $definition = enableCourseWorkMaximumPlus($context);
    $definition->update(['properties_mode' => 'points', 'maximum_points' => 5]);
    $context->student->update(['first_name' => 'Ada', 'last_name' => 'VAN Alpha', 'schoolclass' => '1A']);
    $context->course->teachingCourseStudents()->create(['user_id' => $context->student->id]);
    $context->openStudent = User::factory()->create(['school_id' => $context->school->id, 'first_name' => 'Bea', 'last_name' => 'Beta', 'schoolclass' => '1A']);
    $context->course->teachingCourseStudents()->create(['user_id' => $context->openStudent->id]);
    $work = TeachingCourseWork::create(['teaching_course_id' => $context->course->id, 'type' => 'MA', 'title' => 'E-Mails', 'date_for_all_groups' => '2026-10-02',
        'groups' => [['student_ids' => [$context->student->id], 'grade' => '2', 'points' => [['student_id' => $context->student->id, 'points' => 2]], 'comments' => [['student_id' => $context->student->id, 'comment' => 'Vorher']]],
            ['student_ids' => [$context->openStudent->id], 'grade' => '3', 'points' => [['student_id' => $context->openStudent->id, 'points' => 3]], 'comments' => [['student_id' => $context->openStudent->id, 'comment' => 'Offen vorher']]]]]);
    app(TeachingCourseWorkEntrySyncService::class)->syncWork($work);
    Storage::fake('local');

    return $work;
}

function workEvaluationPdf(string $name): UploadedFile
{
    return UploadedFile::fake()->createWithContent($name, "%PDF-1.4\n% {$name}\n1 0 obj << /Type /Catalog >> endobj\n%%EOF\n");
}

test('work evaluation folder preview and apply import points comments and private paired PDFs without touching open or foreign students', function () {
    $work = prepareWorkEvaluationImport($this);
    $pdfs = [workEvaluationPdf('Gesamtuebersicht_Beurteilungen_Test.pdf'), workEvaluationPdf('Beurteilung_Van Alpha_Ada.pdf')];
    $payload = ['reports' => TeachingWorkEvaluationFixture::payload(), 'pdfs' => $pdfs];
    $url = "/api/admin/teaching/course_works/{$work->id}/import-evaluations";
    $preview = $this->postJson($url, $payload)->assertOk()->json('preview');
    expect($work->fresh()->groups[0]['comments'][0]['comment'])->toBe('Vorher')
        ->and($preview['rows'][2]['status'])->toBe('Nicht im Kurs – übersprungen');
    $this->postJson($url, $payload + ['apply' => true, 'hash' => $preview['hash']])->assertOk();
    $fresh = $work->fresh();
    expect($fresh->groups[0]['grades'][0]['grade'])->toBe('4.5')
        ->and($fresh->groups[0]['points'][0]['points'])->toBe(4.5)
        ->and($fresh->groups[0]['comments'][0]['comment'])->toBe('**Gesamt: 4,5 von 5,0 Punkten.** MC: 2,0 von 2,0; E-Mail: 2,5 von 3,0.')
        ->and($fresh->groups[1]['points'][0]['points'])->toBe(3)
        ->and($fresh->groups[1]['comments'][0]['comment'])->toBe('Offen vorher')
        ->and($fresh->status['evaluation_pdfs'])->toHaveCount(2);
    foreach ($fresh->status['evaluation_pdfs'] as $pdf) {
        Storage::disk('local')->assertExists($pdf['file_path']);
    }
    $sha = $fresh->status['evaluation_pdfs'][0]['sha256'];
    $this->getJson("/api/admin/teaching/course_works/{$work->id}/evaluations/{$sha}")->assertOk();
    $second = $this->postJson($url, $payload)->assertOk()->json('preview');
    $this->postJson($url, $payload + ['apply' => true, 'hash' => $second['hash']])->assertOk();
    expect($work->fresh()->status['evaluation_pdfs'])->toHaveCount(2);
    $oldPdf = $work->fresh()->status['evaluation_pdfs'][1];
    $changed = array_map(fn (string $text): string => str_replace(['2,5', '4,5', 'Die Begründung bleibt vollständig.'], ['2,05', '4,05', 'Neue Detailbeurteilung.'], $text), TeachingWorkEvaluationFixture::reports());
    $newPdf = UploadedFile::fake()->createWithContent('Beurteilung_Van Alpha_Ada.pdf', "%PDF-1.4\n% Aktualisierte Auswertung\n%%EOF\n");
    $newPayload = ['reports' => TeachingWorkEvaluationFixture::payload($changed), 'pdfs' => [$pdfs[0], $newPdf]];
    $changedPreview = $this->postJson($url, $newPayload)->assertOk()->json('preview');
    $this->postJson($url, $newPayload + ['apply' => true, 'hash' => $changedPreview['hash']])->assertOk();
    expect($work->fresh()->groups[0]['grades'][0]['grade'])->toBe('4.05')
        ->and($work->fresh()->groups[0]['comments'][0]['comment'])->toBe('**Gesamt: 4,05 von 5,0 Punkten.** MC: 2,0 von 2,0; E-Mail: 2,05 von 3,0.')
        ->and($work->fresh()->status['evaluation_pdfs'])->toHaveCount(2)
        ->and($work->fresh()->status['evaluation_pdfs'][1]['sha256'])->not->toBe($oldPdf['sha256']);
    Storage::disk('local')->assertExists($oldPdf['file_path']);
    $this->putJson("/api/admin/teaching/course_works/{$work->id}", ['status' => []])->assertOk();
    expect($work->fresh()->status['evaluation_pdfs'])->toHaveCount(2);
});

test('surname first evaluations preview and import paired overall and personal PDFs while retaining open values', function () {
    $work = prepareWorkEvaluationImport($this);
    $reports = TeachingWorkEvaluationFixture::surnameFirstReports();
    $pdfs = array_map(fn (string $name): UploadedFile => workEvaluationPdf(str_replace('.md', '.pdf', $name)), array_keys($reports));
    $payload = ['reports' => TeachingWorkEvaluationFixture::payload($reports), 'pdfs' => $pdfs];
    $url = "/api/admin/teaching/course_works/{$work->id}/import-evaluations";
    $preview = $this->postJson($url, $payload)->assertOk()->json('preview');

    expect($preview['pdf']['name'])->toBe('Gesamtübersicht.pdf')
        ->and($preview['rows'][0]['student_id'])->toBe($this->student->id)
        ->and($preview['rows'][0]['status'])->toBe('Übernehmen')
        ->and($preview['rows'][1]['status'])->toBe('Offen – unverändert')
        ->and($preview['rows'][2]['status'])->toBe('Nicht im Kurs – übersprungen')
        ->and($work->fresh()->groups[0]['points'][0]['points'])->toBe(2);

    $this->postJson($url, $payload + ['apply' => true, 'hash' => $preview['hash']])->assertOk();
    $fresh = $work->fresh();
    expect($fresh->groups[0]['points'][0]['points'])->toBe(4.5)
        ->and($fresh->groups[0]['comments'][0]['comment'])->toBe('**Gesamt: 4,50 von 5,0 Punkten.** MC: 2,00 von 2,0; E-Mail: 2,50 von 3,0.')
        ->and($fresh->groups[1]['points'][0]['points'])->toBe(3)
        ->and($fresh->groups[1]['comments'][0]['comment'])->toBe('Offen vorher')
        ->and($fresh->status['evaluation_pdfs'])->toHaveCount(3)
        ->and(array_column($fresh->status['evaluation_pdfs'], 'student_id'))->toEqual([null, $this->student->id, $this->openStudent->id]);

    $attachments = $fresh->status['evaluation_pdfs'];
    $this->getJson("/api/admin/teaching/course_works?course_id={$this->course->id}")->assertOk()
        ->assertJsonPath('data.0.status.evaluation_pdfs.0.name', 'Gesamtübersicht.pdf')
        ->assertJsonCount(3, 'data.0.status.evaluation_pdfs');
    $this->getJson("/api/admin/teaching/course_works/{$work->id}")->assertOk()
        ->assertJsonPath('data.status.evaluation_pdfs.1.student_id', $this->student->id);
    $teacherUrl = "/api/admin/teaching/course_works/{$work->id}/evaluations/{$attachments[0]['sha256']}";
    expect($this->get($teacherUrl.'?inline=1')->assertOk()->headers->get('Content-Disposition'))->toStartWith('inline;');
    expect($this->get($teacherUrl)->assertOk()->headers->get('Content-Disposition'))->toStartWith('attachment;');

    SchoolTool::where('school_id', $this->school->id)->update(['active_schoolyear_id' => $this->schoolyear->id]);
    foreach ([$this->student, $this->openStudent] as $index => $student) {
        $student->assignRole('student');
        $this->actingAs($student, 'sanctum')->actingAs($student, 'web');
        $pdf = $attachments[$index + 1];
        $this->getJson("/api/homepage/student/courses/{$this->course->id}/entries")->assertOk()
            ->assertJsonPath('entries.0.work.evaluation_pdf.sha256', $pdf['sha256'])
            ->assertJsonMissing(['sha256' => $attachments[0]['sha256']])
            ->assertJsonMissing(['sha256' => $attachments[$index === 0 ? 2 : 1]['sha256']]);
        $studentUrl = "/api/homepage/student/courses/{$this->course->id}/works/{$work->id}/evaluations/";
        $response = $this->get($studentUrl.$pdf['sha256'])->assertOk()->assertHeader('Content-Type', 'application/pdf');
        expect($response->streamedContent())->toBe(Storage::disk('local')->get($pdf['file_path']));
        $this->get($studentUrl.$attachments[0]['sha256'])->assertNotFound();
        $this->get($studentUrl.$attachments[$index === 0 ? 2 : 1]['sha256'])->assertNotFound();
        $this->get($teacherUrl.'?inline=1')->assertForbidden();
    }
});

test('work evaluation uses the linked current student import identity and class without modifying accounts', function (bool $surnameFirst) {
    $work = prepareWorkEvaluationImport($this);
    $this->student->update(['first_name' => 'Registered name', 'schoolclass' => null]);
    $import = Import116::factory()->create([
        'school_id' => $this->school->id, 'schoolyear_id' => $this->schoolyear->id,
        'user_id' => $this->student->id, 'first_name' => 'Ada', 'last_name' => 'Van Alpha', 'class' => '1A',
        'import_user_id' => $this->admin->id,
    ]);
    $membership = $this->course->teachingCourseStudents()->where('user_id', $this->student->id)->firstOrFail();
    $membership->update(['import116_id' => $import->id]);
    $url = "/api/admin/teaching/course_works/{$work->id}/import-evaluations";
    $payload = ['reports' => TeachingWorkEvaluationFixture::payload($surnameFirst ? TeachingWorkEvaluationFixture::surnameFirstReports() : null)];
    $count = User::count();
    $preview = $this->postJson($url, $payload)->assertOk()->json('preview');
    expect($preview['rows'][0]['status'])->toBe('Übernehmen')
        ->and($preview['rows'][0]['student_id'])->toBe($this->student->id)
        ->and($this->student->fresh()->schoolclass)->toBeNull()
        ->and(User::count())->toBe($count);
    $this->postJson($url, $payload + ['apply' => true, 'hash' => $preview['hash']])->assertOk();
    expect($work->fresh()->groups[0]['points'][0]['points'])->toBe(4.5);

    $import->update(['schoolyear_id' => $this->otherSchoolyear->id]);
    expect($this->postJson($url, $payload)->assertOk()->json('preview.rows.0.status'))->toBe('Nicht im Kurs – übersprungen');
    $import->update(['schoolyear_id' => $this->schoolyear->id, 'school_id' => $this->otherSchool->id]);
    expect($this->postJson($url, $payload)->assertOk()->json('preview.rows.0.status'))->toBe('Nicht im Kurs – übersprungen');
    $import->update(['school_id' => $this->school->id, 'user_id' => $this->openStudent->id]);
    expect($this->postJson($url, $payload)->assertOk()->json('preview.rows.0.status'))->toBe('Nicht im Kurs – übersprungen');
})->with(['legacy' => false, 'surname first' => true]);

test('assessment reports require an available file in the exact overall or student slot', function () {
    $work = prepareWorkEvaluationImport($this);
    $disk = Storage::fake('local');
    $directory = "teaching/work_evaluations/{$this->school->id}/{$work->id}";
    $attachments = collect([null, $this->student->id, $this->openStudent->id])
        ->map(function (?int $studentId) use ($directory): array {
            $name = ($studentId ?? 'gesamt').'.pdf';

            return ['student_id' => $studentId, 'name' => $name, 'sha256' => hash('sha256', $name),
                'file_path' => "{$directory}/{$name}", 'storage_disk' => 'local', 'origin' => 'evaluation_import'];
        })->all();
    $work->update(['status' => ['evaluation_pdfs' => $attachments]]);
    [$overall, $personal, $missing] = $attachments;
    $disk->put($overall['file_path'], 'Gesamtbeurteilung');
    $disk->put($personal['file_path'], 'Individuelle Beurteilung');
    $url = "/api/admin/teaching/course_works/{$work->id}";
    $availability = $url.'?evaluation_pdf_availability=1';
    $this->getJson($availability)->assertOk()->assertExactJson(['data' => [
        ['student_id' => null, 'sha256' => $overall['sha256']],
        ['student_id' => $this->student->id, 'sha256' => $personal['sha256']],
    ]]);
    $this->get($url."/evaluations/{$overall['sha256']}?overall=1&inline=1")->assertOk()->assertStreamedContent('Gesamtbeurteilung');
    $result = $this->get($url."/evaluations/{$personal['sha256']}?student_id={$this->student->id}")
        ->assertOk()->assertStreamedContent('Individuelle Beurteilung');
    expect($result->headers->get('Content-Disposition'))->toStartWith('attachment;');
    $this->get($url."/evaluations/{$overall['sha256']}?student_id={$this->student->id}")->assertNotFound();
    $this->get($url."/evaluations/{$personal['sha256']}?student_id={$this->openStudent->id}")->assertNotFound();
    $this->get($url."/evaluations/{$personal['sha256']}?overall=1")->assertNotFound();
    $this->get($url."/evaluations/{$missing['sha256']}?student_id={$this->openStudent->id}")->assertNotFound();
    $this->student->assignRole('student');
    $this->actingAs($this->student, 'sanctum')->actingAs($this->student, 'web');
    $this->getJson($availability)->assertForbidden();
    $this->get($url."/evaluations/{$personal['sha256']}?student_id={$this->student->id}")->assertForbidden();
});

test('work evaluation imports enforce school ownership maximum points and unchanged preview', function () {
    $work = prepareWorkEvaluationImport($this);
    $payload = ['reports' => TeachingWorkEvaluationFixture::payload()];
    $url = "/api/admin/teaching/course_works/{$work->id}/import-evaluations";
    $preview = $this->postJson($url, $payload)->assertOk()->json('preview');
    $work->update(['title' => 'Geändert']);
    $this->postJson($url, $payload + ['apply' => true, 'hash' => $preview['hash']])->assertConflict();
    $this->course->teachingEntryArea->entryDefinitions()->update(['maximum_points' => 10]);
    $this->postJson($url, $payload)->assertUnprocessable();
    $this->actingAs(User::factory()->create(['school_id' => $this->otherSchool->id, 'schoolyear_id' => $this->otherSchoolyear->id])->assignRole('teacher'), 'sanctum');
    $this->postJson($url, $payload)->assertForbidden();
});

test('work evaluation imports reject ambiguous PDF pairs and roll back a failed PDF write', function () {
    $work = prepareWorkEvaluationImport($this);
    $url = "/api/admin/teaching/course_works/{$work->id}/import-evaluations";
    $name = 'Beurteilung_Van Alpha_Ada.pdf';
    $this->postJson($url, ['reports' => TeachingWorkEvaluationFixture::payload(), 'pdfs' => [workEvaluationPdf($name), workEvaluationPdf($name)]])->assertUnprocessable();
    $payload = ['reports' => TeachingWorkEvaluationFixture::payload(), 'pdfs' => [workEvaluationPdf($name)]];
    $preview = $this->postJson($url, $payload)->assertOk()->json('preview');
    $disk = Storage::disk('local');
    Storage::shouldReceive('disk')->with('local')->andReturn($mock = Mockery::mock($disk)->makePartial());
    $mock->shouldReceive('putFileAs')->once()->andReturn(false);
    $this->postJson($url, $payload + ['apply' => true, 'hash' => $preview['hash']])->assertUnprocessable();
    expect($work->fresh()->groups[0]['comments'][0]['comment'])->toBe('Vorher')
        ->and($work->fresh()->status['evaluation_pdfs'] ?? [])->toBeEmpty()
        ->and($disk->allFiles())->toBeEmpty();
});

function enableCourseWorkMaximumPlus(object $context): TeachingEntryDefinition
{
    $context->schoolyear->update(['name' => '2026/27', 'concerns' => '2026/27']);
    $area = TeachingEntryArea::factory()->create([
        'school_id' => $context->school->id, 'schoolyear_id' => $context->schoolyear->id, 'user_id' => $context->admin->id,
    ]);
    $context->course->update(['teaching_entry_area_id' => $area->id]);
    $context->actingAs($context->admin, 'sanctum');

    return TeachingEntryDefinition::factory()->create([
        'school_id' => $context->school->id, 'schoolyear_id' => $context->schoolyear->id, 'user_id' => $context->admin->id,
        'teaching_entry_area_id' => $area->id, 'short_name' => 'MA', 'category' => 'Benotung',
        'has_properties' => true, 'properties_mode' => 'plus', 'allows_maximum_plus' => true,
    ]);
}

test('work metadata type validates grades without rewriting assignments, receipts or entry identities', function (): void {
    $this->course->update(['user_id' => $this->admin->id]);
    $definition = enableCourseWorkMaximumPlus($this);
    $definition->replicate()->fill(['short_name' => 'MB'])->save();
    $this->course->teachingCourseStudents()->create(['user_id' => $this->student->id]);
    $created = $this->postJson('/api/admin/teaching/course_works', [
        'teaching_course_id' => $this->course->id, 'type' => 'MA', 'maximum_plus' => 5,
        'title' => 'Fiktive Arbeit', 'finish_until_date' => '2026-11-30', 'finish_until_time' => '16:00',
        'groups' => [['student_ids' => [$this->student->id], 'grade' => '+++']],
    ])->assertCreated();
    $work = TeachingCourseWork::findOrFail($created->json('data.id'));
    $work->update(['status' => ['portal_submissions' => [['student_id' => $this->student->id, 'name' => 'Fiktiv.pdf']]]]);
    $url = "/api/admin/teaching/course_works/{$work->id}";
    $portalSubmissions = $work->fresh()->status['portal_submissions'];
    $groups = $work->fresh()->groups;
    $entry = $work->teachingCourseStudentEntries()->firstOrFail();
    $groupRows = $work->teachingCourseWorkGroupStudents()->pluck('id')->all();

    $this->putJson($url, ['type' => 'MB', 'expected_type' => 'MA', 'maximum_plus' => 2])->assertUnprocessable();
    $this->putJson($url, ['type' => 'MB', 'expected_type' => 'veraltet', 'maximum_plus' => 5])->assertConflict();
    $this->putJson($url, ['type' => 'MB', 'expected_type' => 'MA', 'maximum_plus' => 5])->assertOk()
        ->assertJsonPath('data.type', 'MB')->assertJsonPath('data.title', 'Fiktive Arbeit')
        ->assertJsonPath('data.finish_until_time', '16:00')->assertJsonPath('data.status.portal_submissions', $portalSubmissions);

    expect($work->fresh()->groups)->toBe($groups)
        ->and($work->teachingCourseWorkGroupStudents()->pluck('id')->all())->toBe($groupRows)
        ->and($entry->fresh()->type)->toBe('MB')->and($entry->fresh()->grade)->toBe('+++');
});

test('work metadata mode uses the usual group setup and protects releases and real assignments', function (): void {
    $this->actingAs($this->admin, 'sanctum');
    $this->course->teachingCourseStudents()->create(['user_id' => $this->student->id]);
    $work = TeachingCourseWork::factory()->create([
        'teaching_course_id' => $this->course->id, 'is_group_work' => false, 'status' => [],
        'groups' => [['student_ids' => [$this->student->id], 'grade' => null]],
    ]);
    $url = "/api/admin/teaching/course_works/{$work->id}";
    $toGroups = ['expected_is_group_work' => false, 'is_group_work' => true];
    $toIndividual = ['expected_is_group_work' => true, 'is_group_work' => false];

    $work->update(['status' => ['portal_submissions' => [['student_id' => $this->student->id]]]]);
    $groups = $work->fresh()->groups;
    $this->putJson($url, $toGroups)->assertConflict();
    expect($work->fresh()->groups)->toBe($groups);
    $work->update(['status' => []]);

    $this->putJson($url, $toGroups)->assertOk()->assertJsonPath('data.is_group_work', true)->assertJsonPath('data.groups', []);
    $this->putJson($url, $toGroups)->assertConflict();
    $assigned = [['name' => 'Gruppe 1', 'student_ids' => [$this->student->id]]];
    $work->update(['groups' => $assigned]);
    $this->putJson($url, $toIndividual)->assertConflict();
    expect($work->fresh()->groups)->toEqual($assigned);

    $work->update(['groups' => [], 'is_random_groups' => true, 'group_size' => 2]);
    $this->putJson($url, $toIndividual)->assertOk()
        ->assertJsonPath('data.is_group_work', false)->assertJsonPath('data.is_random_groups', false)
        ->assertJsonPath('data.group_size', null)->assertJsonPath('data.groups.0.student_ids', [$this->student->id]);
});

test('requires a strict positive maximum plus for eligible course works', function (mixed $maximum) {
    enableCourseWorkMaximumPlus($this);
    $this->postJson('/api/admin/teaching/course_works', [
        'teaching_course_id' => $this->course->id, 'type' => 'MA', 'maximum_plus' => $maximum,
    ])->assertUnprocessable()->assertJsonValidationErrors('maximum_plus');
})->with([null, false, true, 0, -1, 1.5, '3']);

test('persists maximum plus on works and validates groups without discarding existing grades', function () {
    enableCourseWorkMaximumPlus($this);
    $this->course->teachingCourseStudents()->create(['user_id' => $this->student->id]);
    $response = $this->postJson('/api/admin/teaching/course_works', [
        'teaching_course_id' => $this->course->id, 'type' => 'MA', 'maximum_plus' => 5,
        'groups' => [['student_ids' => [$this->student->id], 'grade' => '+++']],
    ])->assertCreated()->assertJsonPath('data.maximum_plus', 5);
    $work = TeachingCourseWork::findOrFail($response->json('data.id'));
    $this->getJson("/api/admin/teaching/course_works/{$work->id}")->assertOk()->assertJsonPath('data.maximum_plus', 5);
    $this->putJson("/api/admin/teaching/course_works/{$work->id}", ['maximum_plus' => 2])
        ->assertUnprocessable();
    expect($work->fresh()->maximum_plus)->toBe(5);
    $this->putJson("/api/admin/teaching/course_works/{$work->id}", ['title' => 'Renamed'])
        ->assertOk()->assertJsonPath('data.maximum_plus', 5);
    expect($work->fresh()->teachingCourseStudentEntries()->first()->grade)->toBe('+++');
    $this->putJson("/api/admin/teaching/course_works/{$work->id}", [
        'groups' => [['student_ids' => [$this->student->id], 'grades' => [['student_id' => $this->student->id, 'grade' => '++++++']]]],
    ])->assertUnprocessable()->assertJsonValidationErrors('groups.0.grades.0.grade');
});

test('allows missing legacy maximum plus to be read and repaired', function () {
    $definition = enableCourseWorkMaximumPlus($this);
    $work = TeachingCourseWork::create(['teaching_course_id' => $this->course->id, 'type' => 'MA', 'groups' => []]);
    $this->getJson("/api/admin/teaching/course_works/{$work->id}")->assertOk()->assertJsonPath('data.maximum_plus', null);
    $this->putJson("/api/admin/teaching/course_works/{$work->id}", ['title' => 'Repair'])
        ->assertUnprocessable()->assertJsonValidationErrors('maximum_plus');
    $this->putJson("/api/admin/teaching/course_works/{$work->id}", ['maximum_plus' => 4])
        ->assertOk()->assertJsonPath('data.maximum_plus', 4);
    $definition->update(['allows_maximum_plus' => false]);
    $this->putJson("/api/admin/teaching/course_works/{$work->id}", ['maximum_plus' => 8])
        ->assertOk()->assertJsonPath('data.maximum_plus', null);
});

test('validates repeated sign grades for work groups and students on create and update', function (string $mode, ?string $grade, bool $valid) {
    $this->schoolyear->update(['name' => '2026/27', 'concerns' => '2026/27']);
    $area = TeachingEntryArea::factory()->create([
        'school_id' => $this->school->id, 'schoolyear_id' => $this->schoolyear->id, 'user_id' => $this->admin->id,
    ]);
    TeachingEntryDefinition::factory()->create([
        'school_id' => $this->school->id, 'schoolyear_id' => $this->schoolyear->id, 'user_id' => $this->admin->id,
        'teaching_entry_area_id' => $area->id, 'short_name' => 'MA', 'category' => 'Benotung',
        'has_properties' => true, 'properties_mode' => $mode,
        'maximum_points' => $mode === 'points' ? 10.5 : null,
    ]);
    $this->course->update(['teaching_entry_area_id' => $area->id]);
    $this->actingAs($this->admin, 'sanctum');
    $groups = [['student_ids' => [$this->student->id], 'grade' => $grade, 'grades' => [['student_id' => $this->student->id, 'grade' => $grade]]]];
    $response = $this->postJson('/api/admin/teaching/course_works', [
        'teaching_course_id' => $this->course->id, 'type' => 'MA', 'groups' => $groups,
    ]);
    if ($valid) {
        $response->assertCreated();
    } else {
        $response->assertUnprocessable()->assertJsonValidationErrors(['groups.0.grade', 'groups.0.grades.0.grade']);
    }
    $work = TeachingCourseWork::query()->create(['teaching_course_id' => $this->course->id, 'type' => 'MA', 'groups' => []]);
    if (! $valid) {
        $work->update(['type' => 'OLD', 'groups' => $groups]);
        $this->putJson("/api/admin/teaching/course_works/{$work->id}", ['type' => 'MA'])
            ->assertUnprocessable()->assertJsonValidationErrors(['groups.0.grade', 'groups.0.grades.0.grade']);
        $work->update(['type' => 'MA', 'groups' => []]);
    }
    $response = $this->putJson("/api/admin/teaching/course_works/{$work->id}", ['groups' => $groups]);
    if ($valid) {
        $response->assertOk();
    } else {
        $response->assertUnprocessable()->assertJsonValidationErrors(['groups.0.grade', 'groups.0.grades.0.grade']);
        expect($work->fresh()->groups)->toBe([]);
    }
})->with([
    ['points', '0', true], ['points', '10.5', true], ['points', 'NA', true],
    ['points', '-1', false], ['points', '10.6', false], ['points', 'abc', false], ['points', '1e999', false],
    ['plus', '+++', true], ['plus', '--', false], ['plus_minus', '---', true],
    ['plus_minus', '+-', false], ['plus_minus', '', true], ['plus', null, true],
    ['plus', 'NA', true], ['plus_minus', 'F', true],
]);

beforeEach(function () {
    collect([
        'super_admin',
        'admin',
        'teaching_admin',
        'teacher',
        'student',
        'user',
    ])->each(fn (string $role) => Role::firstOrCreate([
        'name' => $role,
        'guard_name' => 'web',
    ]));

    $this->school = School::factory()->create();
    enableSchoolToolModuleForTests($this->school, 'teaching');
    $this->schoolyear = Schoolyear::factory()->create([
        'school_id' => $this->school->id,
    ]);

    $teachingLicence = Licence::firstOrCreate(
        ['name' => 'Lehrertool'],
        ['long_name' => 'Lehrertool', 'is_selectable' => true]
    );
    $this->school->licences()->attach($teachingLicence->id, [
        'valid_until' => now()->addYear()->toDateString(),
    ]);

    SchoolTool::factory()->create([
        'school_id' => $this->school->id,
        'teaching_visible_admin' => true,
        'teaching_visible_user' => true,
    ]);

    $this->admin = User::factory()->create([
        'school_id' => $this->school->id,
        'schoolyear_id' => $this->schoolyear->id,
    ]);
    $this->admin->assignRole('admin');

    $this->teachingAdmin = User::factory()->create([
        'school_id' => $this->school->id,
        'schoolyear_id' => $this->schoolyear->id,
    ]);
    $this->teachingAdmin->assignRole('teaching_admin');

    $this->teacher = User::factory()->create([
        'school_id' => $this->school->id,
        'schoolyear_id' => $this->schoolyear->id,
    ]);
    $this->teacher->assignRole('teacher');

    $this->regularUser = User::factory()->create([
        'school_id' => $this->school->id,
        'schoolyear_id' => $this->schoolyear->id,
    ]);
    $this->regularUser->assignRole('user');

    $this->student = User::factory()->create([
        'school_id' => $this->school->id,
        'schoolyear_id' => $this->schoolyear->id,
    ]);
    $this->student->assignRole('student');

    $this->otherSchool = School::factory()->create();
    $this->otherSchoolyear = Schoolyear::factory()->create([
        'school_id' => $this->otherSchool->id,
    ]);

    $this->schemaId = 'schema-work';
    $schemaWorks = [
        [
            'short_name' => 'MA',
            'name' => 'Mitarbeit',
            'calculation' => 'average',
            'grades' => [
                ['grade' => '1', 'value' => '1'],
                ['grade' => '2', 'value' => '2'],
                ['grade' => '3', 'value' => '3'],
                ['grade' => 'NA', 'value' => ''],
            ],
            'default_grade' => null,
        ],
        [
            'short_name' => 'SA',
            'name' => 'Schularbeit',
            'calculation' => 'average',
            'grades' => [
                ['grade' => '1', 'value' => '1'],
                ['grade' => '2', 'value' => '2'],
                ['grade' => '3', 'value' => '3'],
                ['grade' => 'NA', 'value' => ''],
            ],
            'default_grade' => null,
        ],
    ];

    foreach ([$this->admin, $this->teachingAdmin, $this->teacher] as $schemaOwner) {
        TeachingSchema::query()->create([
            'school_id' => $this->school->id,
            'schoolyear_id' => $this->schoolyear->id,
            'user_id' => $schemaOwner->id,
            'schema_id' => $this->schemaId,
            'name' => 'Standard',
            'works' => $schemaWorks,
            'grading' => [],
        ]);
    }

    $this->course = TeachingCourse::factory()->create([
        'school_id' => $this->school->id,
        'schoolyear_id' => $this->schoolyear->id,
        'user_id' => $this->admin->id,
        'teaching_schema_id' => $this->schemaId,
        'classes' => ['1A'],
    ]);

    $this->otherCourse = TeachingCourse::factory()->create([
        'school_id' => $this->otherSchool->id,
        'schoolyear_id' => $this->otherSchoolyear->id,
        'teaching_schema_id' => $this->schemaId,
        'classes' => ['9Z'],
    ]);
});

describe('authorization', function () {
    test('index returns 401 when unauthenticated', function () {
        $this->getJson('/api/admin/teaching/course_works?course_id='.$this->course->id)->assertStatus(401);
    });

    test('returns 403 for users without allowed role', function () {
        $this->actingAs($this->regularUser, 'sanctum');

        $this->getJson('/api/admin/teaching/course_works?course_id='.$this->course->id)->assertStatus(403);
    });
});

describe('index', function () {
    test('returns empty array when no course_id is given', function () {
        $this->actingAs($this->admin, 'sanctum');

        $this->getJson('/api/admin/teaching/course_works')
            ->assertOk()
            ->assertJson(['data' => []]);
    });

    test('returns works for course sorted by date descending', function () {
        $this->actingAs($this->admin, 'sanctum');

        $older = TeachingCourseWork::query()->create([
            'teaching_course_id' => $this->course->id,
            'type' => 'MA',
            'title' => 'Older',
            'date_for_all_groups' => '2026-02-01',
            'groups' => [],
        ]);

        $newer = TeachingCourseWork::query()->create([
            'teaching_course_id' => $this->course->id,
            'type' => 'MA',
            'title' => 'Newer',
            'date_for_all_groups' => '2026-03-01',
            'groups' => [],
        ]);

        $response = $this->getJson('/api/admin/teaching/course_works?course_id='.$this->course->id);

        $response->assertOk()->assertJsonCount(2, 'data');
        expect($response->json('data.0.id'))->toBe($newer->id)
            ->and($response->json('data.1.id'))->toBe($older->id);
    });

    test('returns 403 for course from other school', function () {
        $this->actingAs($this->admin, 'sanctum');

        $this->getJson('/api/admin/teaching/course_works?course_id='.$this->otherCourse->id)
            ->assertStatus(403);
    });

    test('teacher cannot access another teachers course or another schoolyear', function () {
        $this->actingAs($this->teacher, 'sanctum');

        $sameSchoolOtherYear = Schoolyear::factory()->create([
            'school_id' => $this->school->id,
        ]);
        $otherYearCourse = TeachingCourse::factory()->create([
            'school_id' => $this->school->id,
            'schoolyear_id' => $sameSchoolOtherYear->id,
            'user_id' => $this->teacher->id,
            'teaching_schema_id' => $this->schemaId,
            'classes' => ['2B'],
        ]);

        $this->getJson('/api/admin/teaching/course_works?course_id='.$this->course->id)
            ->assertStatus(403);

        $this->getJson('/api/admin/teaching/course_works?course_id='.$otherYearCourse->id)
            ->assertStatus(403);
    });
});

describe('store', function () {
    test('creates work and syncs derived student entry', function () {
        $this->actingAs($this->admin, 'sanctum');

        $payload = [
            'teaching_course_id' => $this->course->id,
            'type' => 'MA',
            'title' => 'Mitarbeit Woche 1',
            'description' => 'Lernzielkontrolle',
            'is_group_work' => true,
            'date_for_all_groups' => '2026-03-10',
            'finish_until_date' => '2026-03-17',
            'finish_until_time' => '14:30',
            'groups' => [[
                'student_ids' => [$this->student->id],
                'grade' => '2',
                'comment' => 'Gute Leistung',
                'date' => '2026-03-10',
            ]],
        ];

        $response = $this->postJson('/api/admin/teaching/course_works', $payload);

        $response->assertCreated()
            ->assertJsonPath('data.type', 'MA')
            ->assertJsonPath('data.finish_until_date', '2026-03-17')
            ->assertJsonPath('data.finish_until_time', '14:30');

        $workId = $response->json('data.id');
        $this->assertDatabaseHas('teaching_course_works', [
            'id' => $workId,
            'teaching_course_id' => $this->course->id,
            'type' => 'MA',
            'finish_until_date' => '2026-03-17',
        ]);

        $this->assertDatabaseHas('teaching_course_student_entries', [
            'teaching_course_work_id' => $workId,
            'teaching_course_id' => $this->course->id,
            'user_id' => $this->student->id,
            'date' => '2026-03-10',
            'type' => 'MA',
            'grade' => '2',
            'source' => 'course_work',
        ]);

        $this->assertDatabaseHas('teaching_course_work_group_students', [
            'teaching_course_work_id' => $workId,
            'teaching_course_id' => $this->course->id,
            'user_id' => $this->student->id,
        ]);
    });

    test('validates work type against schema', function () {
        $this->actingAs($this->admin, 'sanctum');

        $this->postJson('/api/admin/teaching/course_works', [
            'teaching_course_id' => $this->course->id,
            'type' => 'INVALID',
            'groups' => [],
        ])->assertStatus(422)->assertJsonValidationErrors(['type']);
    });

    test('validates finish until date', function () {
        $this->actingAs($this->admin, 'sanctum');

        $this->postJson('/api/admin/teaching/course_works', [
            'teaching_course_id' => $this->course->id,
            'type' => 'MA',
            'finish_until_date' => 'not-a-date',
            'groups' => [],
        ])->assertUnprocessable()->assertJsonValidationErrors('finish_until_date');
    });

    test('validates finish until time', function () {
        $this->actingAs($this->admin, 'sanctum');

        $this->postJson('/api/admin/teaching/course_works', [
            'teaching_course_id' => $this->course->id,
            'type' => 'MA',
            'finish_until_time' => '25:70',
            'groups' => [],
        ])->assertUnprocessable()->assertJsonValidationErrors('finish_until_time');
    });

    test('defaults finish until date to the work date', function () {
        $this->actingAs($this->admin, 'sanctum');

        $response = $this->postJson('/api/admin/teaching/course_works', [
            'teaching_course_id' => $this->course->id,
            'type' => 'MA',
            'date_for_all_groups' => '2026-03-10',
            'groups' => [],
        ]);

        $response->assertCreated()
            ->assertJsonPath('data.finish_until_date', '2026-03-10');

        $this->assertDatabaseHas('teaching_course_works', [
            'id' => $response->json('data.id'),
            'date_for_all_groups' => '2026-03-10',
            'finish_until_date' => '2026-03-10',
        ]);
    });

    test('limits random group size to the number of active course students', function () {
        $this->actingAs($this->admin, 'sanctum');

        $courseStudents = User::factory()->count(3)->create([
            'school_id' => $this->school->id,
            'schoolyear_id' => $this->schoolyear->id,
        ]);

        $courseStudents->each(fn (User $student) => $this->course->teachingCourseStudents()->create([
            'user_id' => $student->id,
        ]));
        $courseStudents->first()->forceFill(['is_active' => null])->save();
        $inactive = User::factory()->create(['school_id' => $this->school->id, 'is_active' => false]);
        $inactiveImportUser = User::factory()->create(['school_id' => $this->school->id, 'is_active' => false]);
        $import = Import116::factory()->create(['school_id' => $this->school->id, 'schoolyear_id' => $this->schoolyear->id,
            'user_id' => $inactiveImportUser->id]);
        $this->course->teachingCourseStudents()->create(['user_id' => $inactive->id]);
        $this->course->teachingCourseStudents()->create(['import116_id' => $import->id]);

        $this->postJson('/api/admin/teaching/course_works', [
            'teaching_course_id' => $this->course->id,
            'type' => 'MA',
            'is_group_work' => true,
            'is_random_groups' => true,
            'group_size' => 4,
            'groups' => [],
        ])->assertUnprocessable()->assertJsonValidationErrors('group_size');

        $this->postJson('/api/admin/teaching/course_works', [
            'teaching_course_id' => $this->course->id,
            'type' => 'MA',
            'is_group_work' => true,
            'is_random_groups' => true,
            'group_size' => 3,
            'groups' => [],
        ])->assertCreated()->assertJsonPath('data.group_size', 3);
    });

    test('uses grading entries from the area assigned to courses from 2026/27 onward', function (string $schoolyearLabel) {
        $this->actingAs($this->admin, 'sanctum');
        $this->schoolyear->update(['name' => $schoolyearLabel, 'concerns' => $schoolyearLabel]);

        $entryArea = TeachingEntryArea::factory()->create([
            'school_id' => $this->school->id,
            'schoolyear_id' => $this->schoolyear->id,
            'user_id' => $this->admin->id,
            'name' => 'Digitale Grundbildung',
        ]);
        TeachingEntryDefinition::factory()->create([
            'school_id' => $this->school->id,
            'schoolyear_id' => $this->schoolyear->id,
            'user_id' => $this->admin->id,
            'teaching_entry_area_id' => $entryArea->id,
            'short_name' => 'A',
            'name' => 'Auftrag',
            'category' => 'Benotung',
        ]);
        TeachingEntryDefinition::factory()->create([
            'school_id' => $this->school->id,
            'schoolyear_id' => $this->schoolyear->id,
            'user_id' => $this->admin->id,
            'teaching_entry_area_id' => $entryArea->id,
            'short_name' => 'E',
            'name' => 'Ermahnung',
            'category' => 'Verhalten',
        ]);
        $this->course->update(['teaching_entry_area_id' => $entryArea->id]);

        $this->postJson('/api/admin/teaching/course_works', [
            'teaching_course_id' => $this->course->id,
            'type' => 'A',
            'groups' => [],
        ])->assertCreated()->assertJsonPath('data.type', 'A');

        $this->postJson('/api/admin/teaching/course_works', [
            'teaching_course_id' => $this->course->id,
            'type' => 'E',
            'groups' => [],
        ])->assertUnprocessable()->assertJsonValidationErrors('type');
    })->with(['2026/27', '2027/28']);

    test('returns 403 when trying to store on course of other school', function () {
        $this->actingAs($this->admin, 'sanctum');

        $this->postJson('/api/admin/teaching/course_works', [
            'teaching_course_id' => $this->otherCourse->id,
            'type' => 'MA',
            'groups' => [],
        ])->assertStatus(403);
    });

    test('store uses the course owner schema definitions for admins', function () {
        $this->actingAs($this->admin, 'sanctum');

        TeachingSchema::query()
            ->where('user_id', $this->teacher->id)
            ->where('schoolyear_id', $this->schoolyear->id)
            ->where('schema_id', $this->schemaId)
            ->update([
                'works' => [[
                    'short_name' => 'TE',
                    'name' => 'Teacher Work',
                    'calculation' => 'average',
                    'grades' => [
                        ['grade' => '1', 'value' => '1'],
                        ['grade' => '2', 'value' => '2'],
                    ],
                    'default_grade' => null,
                ]],
            ]);

        $teacherCourse = TeachingCourse::factory()->create([
            'school_id' => $this->school->id,
            'schoolyear_id' => $this->schoolyear->id,
            'user_id' => $this->teacher->id,
            'teaching_schema_id' => $this->schemaId,
            'classes' => ['2A'],
        ]);

        $this->postJson('/api/admin/teaching/course_works', [
            'teaching_course_id' => $teacherCourse->id,
            'type' => 'TE',
            'groups' => [],
        ])->assertCreated()->assertJsonPath('data.type', 'TE');
    });
});

describe('show update destroy', function () {
    test('show returns work for own school', function () {
        $this->actingAs($this->admin, 'sanctum');

        $work = TeachingCourseWork::query()->create([
            'teaching_course_id' => $this->course->id,
            'type' => 'MA',
            'title' => 'Show me',
            'groups' => [],
        ]);

        $this->getJson('/api/admin/teaching/course_works/'.$work->id)
            ->assertOk()
            ->assertJsonPath('data.id', $work->id);
    });

    test('update re-syncs derived entries', function () {
        $this->actingAs($this->admin, 'sanctum');

        $work = TeachingCourseWork::query()->create([
            'teaching_course_id' => $this->course->id,
            'type' => 'MA',
            'title' => 'Sync me',
            'groups' => [[
                'student_ids' => [$this->student->id],
                'grade' => '2',
                'comment' => 'Initial',
                'date' => '2026-03-01',
            ]],
        ]);
        app(TeachingCourseWorkEntrySyncService::class)->syncWork($work);

        $this->putJson('/api/admin/teaching/course_works/'.$work->id, [
            'type' => 'MA',
            'title' => 'Sync me updated',
            'is_group_work' => true,
            'finish_until_date' => '2026-03-09',
            'groups' => [[
                'student_ids' => [$this->student->id],
                'grade' => '1',
                'comment' => 'Updated',
                'date' => '2026-03-02',
            ]],
        ])->assertOk();

        $work->refresh();
        expect($work->title)->toBe('Sync me updated')
            ->and($work->finish_until_date?->toDateString())->toBe('2026-03-09');

        $entry = TeachingCourseStudentEntry::query()
            ->where('teaching_course_work_id', $work->id)
            ->where('user_id', $this->student->id)
            ->where('source', 'course_work')
            ->first();

        expect($entry)->not->toBeNull()
            ->and($entry->grade)->toBe('1')
            ->and($entry->description)->toBe('Updated');

        $this->assertDatabaseHas('teaching_course_work_group_students', [
            'teaching_course_work_id' => $work->id,
            'teaching_course_id' => $this->course->id,
            'user_id' => $this->student->id,
        ]);
    });

    test('update persists an individual students grade and comment', function () {
        $this->actingAs($this->admin, 'sanctum');
        $this->course->teachingCourseStudents()->create(['user_id' => $this->student->id]);

        $work = TeachingCourseWork::query()->create([
            'teaching_course_id' => $this->course->id,
            'type' => 'MA',
            'title' => 'Individual work',
            'is_group_work' => false,
            'date_for_all_groups' => '2026-09-21',
            'groups' => [],
        ]);

        $this->putJson('/api/admin/teaching/course_works/'.$work->id, [
            'type' => 'MA',
            'title' => 'Individual work',
            'is_group_work' => false,
            'date_for_all_groups' => '2026-09-21',
            'finish_until_date' => '2026-10-12',
            'finish_until_time' => '16:45',
            'groups' => [[
                'student_ids' => [$this->student->id],
                'date' => '2026-09-21',
                'comment' => null,
                'grade' => null,
                'grades' => [[
                    'student_id' => $this->student->id,
                    'grade' => '1',
                ]],
                'comments' => [[
                    'student_id' => $this->student->id,
                    'comment' => 'Sehr sauber gearbeitet',
                ]],
                'points' => [],
            ]],
        ])->assertOk()
            ->assertJsonPath('data.groups.0.student_ids.0', $this->student->id)
            ->assertJsonPath('data.groups.0.date', '2026-09-21')
            ->assertJsonPath('data.groups.0.grades.0.grade', '1')
            ->assertJsonPath('data.groups.0.comments.0.comment', 'Sehr sauber gearbeitet')
            ->assertJsonPath('data.finish_until_time', '16:45');

        $this->putJson('/api/admin/teaching/course_works/'.$work->id, [
            'finish_until_time' => null,
        ])->assertOk()->assertJsonPath('data.finish_until_time', null);

        $this->assertDatabaseHas('teaching_course_work_group_students', [
            'teaching_course_work_id' => $work->id,
            'user_id' => $this->student->id,
            'student_grade' => '1',
            'student_comment' => 'Sehr sauber gearbeitet',
        ]);
        $this->assertDatabaseHas('teaching_course_student_entries', [
            'teaching_course_work_id' => $work->id,
            'user_id' => $this->student->id,
            'date' => '2026-09-21',
            'grade' => '1',
            'description' => 'Sehr sauber gearbeitet',
            'source' => 'course_work',
        ]);
    });

    test('updates a deadline while retaining imported feedback longer than 1024 characters', function (int $length) {
        $this->actingAs($this->admin, 'sanctum');
        $this->course->teachingCourseStudents()->create(['user_id' => $this->student->id]);
        $feedback = str_repeat('R', $length);
        $groups = [[
            'student_ids' => [$this->student->id],
            'date' => '2026-10-06',
            'comment' => $feedback,
            'grade' => null,
            'grades' => [['student_id' => $this->student->id, 'grade' => '2']],
            'comments' => [['student_id' => $this->student->id, 'comment' => $feedback]],
        ]];
        $work = TeachingCourseWork::query()->create([
            'teaching_course_id' => $this->course->id,
            'type' => 'MA',
            'is_group_work' => false,
            'date_for_all_groups' => '2026-10-06',
            'groups' => $groups,
        ]);

        $this->putJson('/api/admin/teaching/course_works/'.$work->id, [
            'finish_until_date' => '2026-10-13',
            'finish_until_time' => '12:00',
            'groups' => $groups,
        ])->assertOk()
            ->assertJsonPath('data.finish_until_time', '12:00')
            ->assertJsonPath('data.groups.0.comments.0.comment', $feedback);

        expect($work->fresh()->finish_until_time)->toBe('12:00');
        $this->assertDatabaseHas('teaching_course_student_entries', [
            'teaching_course_work_id' => $work->id,
            'user_id' => $this->student->id,
            'description' => $feedback,
            'grade' => '2',
        ]);
    })->with([1090, 1109, 2048]);

    test('rejects feedback longer than 2048 characters', function (string $field) {
        $this->actingAs($this->admin, 'sanctum');
        $this->course->teachingCourseStudents()->create(['user_id' => $this->student->id]);
        $work = TeachingCourseWork::query()->create([
            'teaching_course_id' => $this->course->id,
            'type' => 'MA',
            'groups' => [],
        ]);
        $groups = [['student_ids' => [$this->student->id]]];
        if ($field === 'groups.0.comment') {
            $groups[0]['comment'] = str_repeat('R', 2049);
        } else {
            $groups[0]['comments'] = [['student_id' => $this->student->id, 'comment' => str_repeat('R', 2049)]];
        }

        $this->putJson('/api/admin/teaching/course_works/'.$work->id, [
            'finish_until_time' => '12:00',
            'groups' => $groups,
        ])->assertUnprocessable()->assertJsonValidationErrors($field);

        expect($work->fresh()->finish_until_time)->toBeNull();
    })->with(['groups.0.comment', 'groups.0.comments.0.comment']);

    test('preserves unchanged historical feedback beyond the input limit when saving work details', function (int $length) {
        $this->actingAs($this->admin, 'sanctum');
        $this->course->teachingCourseStudents()->create(['user_id' => $this->student->id]);
        $feedback = str_repeat('R', $length);
        $groups = [[
            'student_ids' => [$this->student->id],
            'date' => '2026-10-06',
            'comment' => $feedback,
            'grade' => '2',
            'comments' => [['student_id' => $this->student->id, 'comment' => $feedback]],
        ]];
        $work = TeachingCourseWork::query()->create([
            'teaching_course_id' => $this->course->id, 'type' => 'MA', 'groups' => $groups,
            'finish_until_date' => '2026-10-13',
            'status' => ['manual' => 'Keep'],
        ]);

        $this->putJson('/api/admin/teaching/course_works/'.$work->id, [
            'title' => 'Updated details', 'finish_until_time' => '20:00', 'groups' => $groups,
        ])->assertOk()
            ->assertJsonPath('data.title', 'Updated details')
            ->assertJsonPath('data.finish_until_date', '2026-10-13')
            ->assertJsonPath('data.finish_until_time', '20:00')
            ->assertJsonPath('data.groups.0.comments.0.comment', $feedback);
        expect($work->fresh()->status)->toBe(['manual' => 'Keep', 'final_deadline_saved' => true]);
        $this->assertDatabaseHas('teaching_course_student_entries', [
            'teaching_course_work_id' => $work->id, 'user_id' => $this->student->id,
            'description' => $feedback, 'grade' => '2',
        ]);
    })->with([3493, 4544]);

    test('does not allow historical long feedback to be changed or assigned to another person', function (string $change) {
        $this->actingAs($this->admin, 'sanctum');
        $this->course->teachingCourseStudents()->create(['user_id' => $this->student->id]);
        $feedback = str_repeat('R', 4500);
        $groups = [['student_ids' => [$this->student->id], 'comment' => $feedback,
            'comments' => [['student_id' => $this->student->id, 'comment' => $feedback]]]];
        $work = TeachingCourseWork::query()->create([
            'teaching_course_id' => $this->course->id, 'type' => 'MA', 'groups' => $groups,
        ]);
        if ($change === 'text') {
            $groups[0]['comment'] .= 'changed';
            $groups[0]['comments'][0]['comment'] .= 'changed';
        } else {
            $other = User::factory()->create(['school_id' => $this->school->id]);
            $this->course->teachingCourseStudents()->create(['user_id' => $other->id]);
            $groups[0]['student_ids'] = [$other->id];
            $groups[0]['comments'][0]['student_id'] = $other->id;
        }
        $this->putJson('/api/admin/teaching/course_works/'.$work->id, [
            'finish_until_time' => '20:00', 'groups' => $groups,
        ])->assertUnprocessable()->assertJsonValidationErrors(['groups.0.comment', 'groups.0.comments.0.comment']);
        expect($work->fresh()->finish_until_time)->toBeNull();
        expect($work->fresh()->groups[0]['comments'][0]['comment'])->toBe($feedback);
    })->with(['text', 'person']);

    test('destroy deletes work and derived entries', function () {
        $this->actingAs($this->admin, 'sanctum');
        $secondStudent = User::factory()->create(['school_id' => $this->school->id]);

        $work = TeachingCourseWork::query()->create([
            'teaching_course_id' => $this->course->id,
            'type' => 'MA',
            'title' => 'Delete me',
            'is_group_work' => true,
            'groups' => [[
                'student_ids' => [$this->student->id, $secondStudent->id],
                'grade' => '3',
                'comment' => 'Remove',
            ]],
        ]);
        app(TeachingCourseWorkEntrySyncService::class)->syncWork($work);

        expect(TeachingCourseStudentEntry::where('teaching_course_work_id', $work->id)->where('source', 'course_work')->count())->toBe(2);

        $this->deleteJson('/api/admin/teaching/course_works/'.$work->id)->assertNoContent();

        $this->assertDatabaseMissing('teaching_course_works', ['id' => $work->id]);
        $this->assertDatabaseMissing('teaching_course_student_entries', [
            'teaching_course_work_id' => $work->id,
            'source' => 'course_work',
        ]);
        $this->assertDatabaseMissing('teaching_course_work_group_students', [
            'teaching_course_work_id' => $work->id,
        ]);
    });

    test('streams real deletion steps and confirms only after deleting the test work', function () {
        $this->actingAs($this->admin, 'sanctum');
        $work = TeachingCourseWork::factory()->create(['teaching_course_id' => $this->course->id]);
        $response = $this->deleteJson('/api/admin/teaching/course_works/'.$work->id.'?stream_progress=1')->assertOk();
        $events = array_map(fn ($line) => json_decode($line, true), array_filter(explode("\n", $response->streamedContent())));
        expect(array_column($events, 'type'))->toContain('progress', 'result');
        $progress = array_values(array_filter($events, fn ($event) => $event['type'] === 'progress'));
        expect($progress[0]['data']['active'])->toBe('delete_check');
        expect($progress[count($progress) - 1]['data'])->toMatchArray(['state' => 'done', 'active' => null,
            'completed' => ['delete_check', 'delete_records'], 'skipped' => ['delete_folders', 'delete_mc_files']]);
        expect(end($events)['data']['deleted'])->toBeTrue();
        $this->assertDatabaseMissing('teaching_course_works', ['id' => $work->id]);
    });

    test('streams an interrupted deletion without claiming success', function () {
        $this->actingAs($this->admin, 'sanctum');
        $work = TeachingCourseWork::factory()->create(['teaching_course_id' => $this->course->id]);
        $deletion = Mockery::mock(TeachingWorkDeletion::class);
        $deletion->shouldReceive('prepare')->once()->andThrow(new HttpException(409, 'Zuordnung unklar.'));
        app()->instance(TeachingWorkDeletion::class, $deletion);
        $response = $this->deleteJson('/api/admin/teaching/course_works/'.$work->id.'?stream_progress=1')->assertOk();
        $events = array_map(fn ($line) => json_decode($line, true), array_filter(explode("\n", $response->streamedContent())));
        $progress = array_values(array_filter($events, fn ($event) => $event['type'] === 'progress'));
        expect($progress[count($progress) - 1]['data']['state'])->toBe('failed');
        expect(end($events)['type'])->toBe('error');
        $this->assertDatabaseHas('teaching_course_works', ['id' => $work->id]);
    });

    test('syncWork rebuilds non-group work groups to current course students and preserves existing grade data', function () {
        $studentA = User::factory()->create([
            'school_id' => $this->school->id,
            'schoolyear_id' => $this->schoolyear->id,
        ]);
        $studentA->assignRole('student');

        $studentB = User::factory()->create([
            'school_id' => $this->school->id,
            'schoolyear_id' => $this->schoolyear->id,
        ]);
        $studentB->assignRole('student');

        $staleStudent = User::factory()->create([
            'school_id' => $this->school->id,
            'schoolyear_id' => $this->schoolyear->id,
        ]);
        $staleStudent->assignRole('student');

        $this->course->teachingCourseStudents()->create(['user_id' => $studentA->id]);
        $this->course->teachingCourseStudents()->create(['user_id' => $studentB->id]);

        $work = TeachingCourseWork::query()->create([
            'teaching_course_id' => $this->course->id,
            'type' => 'MA',
            'title' => 'Legacy non-group list',
            'is_group_work' => false,
            'date_for_all_groups' => '2026-03-09',
            'groups' => [[
                'student_ids' => [$studentA->id],
                'date' => '2026-03-09',
                'grade' => null,
                'comment' => null,
                'grades' => [[
                    'student_id' => $studentA->id,
                    'grade' => '2',
                ]],
                'points' => [[
                    'student_id' => $studentA->id,
                    'points' => 37.5,
                ]],
                'comments' => [[
                    'student_id' => $studentA->id,
                    'comment' => 'already graded',
                ]],
            ], [
                'student_ids' => [$staleStudent->id],
                'date' => '2026-03-09',
                'grade' => null,
                'comment' => null,
                'grades' => [[
                    'student_id' => $staleStudent->id,
                    'grade' => '',
                ]],
                'comments' => [[
                    'student_id' => $staleStudent->id,
                    'comment' => '',
                ]],
            ]],
        ]);

        app(TeachingCourseWorkEntrySyncService::class)->syncWork($work);

        $work->refresh();
        $groupStudentIds = collect($work->groups)
            ->flatMap(fn ($group) => (array) ($group['student_ids'] ?? []))
            ->unique()
            ->values()
            ->all();

        expect($groupStudentIds)->toContain($studentA->id, $studentB->id)
            ->and($groupStudentIds)->not->toContain($staleStudent->id);

        $groupForStudentA = collect($work->groups)
            ->first(fn ($group) => in_array($studentA->id, (array) ($group['student_ids'] ?? []), true));

        expect($groupForStudentA)->not->toBeNull()
            ->and($groupForStudentA['grades'][0]['grade'] ?? null)->toBe('2')
            ->and($groupForStudentA['points'][0]['points'] ?? null)->toBe(37.5)
            ->and($groupForStudentA['comments'][0]['comment'] ?? null)->toBe('already graded');

        $this->assertDatabaseHas('teaching_course_student_entries', [
            'teaching_course_work_id' => $work->id,
            'user_id' => $studentA->id,
            'source' => 'course_work',
        ]);

        $this->assertDatabaseHas('teaching_course_student_entries', [
            'teaching_course_work_id' => $work->id,
            'user_id' => $studentB->id,
            'source' => 'course_work',
        ]);

        $this->assertDatabaseHas('teaching_course_work_group_students', [
            'teaching_course_work_id' => $work->id,
            'user_id' => $studentA->id,
        ]);

        $this->assertDatabaseHas('teaching_course_work_group_students', [
            'teaching_course_work_id' => $work->id,
            'user_id' => $studentB->id,
        ]);

        $this->assertDatabaseMissing('teaching_course_student_entries', [
            'teaching_course_work_id' => $work->id,
            'user_id' => $staleStudent->id,
            'source' => 'course_work',
        ]);

        $this->assertDatabaseMissing('teaching_course_work_group_students', [
            'teaching_course_work_id' => $work->id,
            'user_id' => $staleStudent->id,
        ]);
    });

    test('syncWork resolves collided import course students to placeholder users', function () {
        $collisionId = 880001;

        $collidingUser = User::factory()->create([
            'id' => $collisionId,
            'school_id' => $this->school->id,
            'schoolyear_id' => $this->schoolyear->id,
            'email' => 'clara.work-collision@test.invalid',
            'first_name' => 'Clara',
            'last_name' => 'Foetschl',
            'schoolclass' => '4T',
        ]);

        $import = Import116::factory()->create([
            'id' => $collisionId,
            'school_id' => $this->school->id,
            'schoolyear_id' => $this->schoolyear->id,
            'student_code' => 'WORK-COLLISION-001',
            'import_user_id' => $this->admin->id,
            'first_name' => 'Alina',
            'last_name' => 'Husic',
            'class' => '5A',
            'email' => null,
        ]);

        $courseStudent = $this->course->teachingCourseStudents()->create([
            'user_id' => $collidingUser->id,
            'import116_id' => $import->id,
        ]);

        $work = TeachingCourseWork::query()->create([
            'teaching_course_id' => $this->course->id,
            'type' => 'MA',
            'title' => 'Import collision work',
            'is_group_work' => false,
            'date_for_all_groups' => '2026-06-03',
            'groups' => [[
                'student_ids' => [$import->id],
                'date' => '2026-06-03',
                'grade' => null,
                'comment' => null,
                'grades' => [[
                    'student_id' => $import->id,
                    'grade' => '0',
                ]],
                'comments' => [[
                    'student_id' => $import->id,
                    'comment' => 'Preserve me',
                ]],
            ]],
        ]);

        app(TeachingCourseWorkEntrySyncService::class)->syncWork($work);

        $placeholderUserId = $import->fresh()->user_id;

        expect($placeholderUserId)->not->toBeNull()
            ->and($placeholderUserId)->not->toBe($collidingUser->id)
            ->and($courseStudent->fresh()->user_id)->toBe($placeholderUserId)
            ->and($courseStudent->fresh()->import116_id)->toBe($import->id);

        $work->refresh();
        $group = collect($work->groups)->first();

        expect($group['student_ids'] ?? [])->toBe([$placeholderUserId])
            ->and($group['grades'][0]['student_id'] ?? null)->toBe($placeholderUserId)
            ->and($group['grades'][0]['grade'] ?? null)->toBe('0')
            ->and($group['comments'][0]['comment'] ?? null)->toBe('Preserve me');

        $this->assertDatabaseHas('teaching_course_student_entries', [
            'teaching_course_id' => $this->course->id,
            'teaching_course_work_id' => $work->id,
            'user_id' => $placeholderUserId,
            'grade' => '0',
            'source' => 'course_work',
        ]);

        $this->assertDatabaseMissing('teaching_course_student_entries', [
            'teaching_course_id' => $this->course->id,
            'teaching_course_work_id' => $work->id,
            'user_id' => $collidingUser->id,
            'source' => 'course_work',
        ]);
    });

    test('syncWork indexes nested group student references', function () {
        $this->actingAs($this->admin, 'sanctum');

        $studentA = User::factory()->create([
            'school_id' => $this->school->id,
            'schoolyear_id' => $this->schoolyear->id,
        ]);
        $studentA->assignRole('student');

        $studentB = User::factory()->create([
            'school_id' => $this->school->id,
            'schoolyear_id' => $this->schoolyear->id,
        ]);
        $studentB->assignRole('student');

        $studentC = User::factory()->create([
            'school_id' => $this->school->id,
            'schoolyear_id' => $this->schoolyear->id,
        ]);
        $studentC->assignRole('student');

        $work = TeachingCourseWork::query()->create([
            'teaching_course_id' => $this->course->id,
            'type' => 'MA',
            'is_group_work' => true,
            'groups' => [[
                'student_ids' => [$studentA->id],
                'date' => '2026-03-11',
                'name' => 'Gruppe Alpha',
                'comment' => 'Gemeinsame Gruppenrückmeldung',
                'grades' => [[
                    'student_id' => $studentB->id,
                    'grade' => '2',
                ]],
                'points' => [[
                    'student_id' => $studentC->id,
                    'points' => 12,
                ]],
                'comments' => [[
                    'student_id' => $this->student->id,
                    'comment' => 'OK',
                ]],
            ]],
        ]);

        app(TeachingCourseWorkEntrySyncService::class)->syncWork($work);

        foreach ([$studentA, $studentB, $studentC, $this->student] as $student) {
            $this->assertDatabaseHas('teaching_course_work_group_students', [
                'teaching_course_work_id' => $work->id,
                'teaching_course_id' => $this->course->id,
                'user_id' => $student->id,
            ]);
        }

        $this->assertDatabaseHas('teaching_course_work_group_students', [
            'teaching_course_work_id' => $work->id,
            'user_id' => $studentB->id,
            'group_index' => 0,
            'group_name' => 'Gruppe Alpha',
            'group_date' => '2026-03-11',
            'group_comment' => 'Gemeinsame Gruppenrückmeldung',
            'uses_individual_grades' => true,
            'student_grade' => '2',
        ]);

        $this->assertDatabaseHas('teaching_course_work_group_students', [
            'teaching_course_work_id' => $work->id,
            'user_id' => $studentC->id,
            'student_points' => 12,
        ]);

        $work->forceFill(['groups' => []])->save();

        $response = $this->getJson('/api/admin/teaching/course_works/'.$work->id);

        $response->assertOk()
            ->assertJsonPath('data.groups.0.name', 'Gruppe Alpha')
            ->assertJsonPath('data.groups.0.comment', 'Gemeinsame Gruppenrückmeldung')
            ->assertJsonPath('data.groups.0.student_ids.0', $studentA->id)
            ->assertJsonPath('data.groups.0.grades.0.student_id', $studentA->id)
            ->assertJsonPath('data.groups.0.grades.1.student_id', $studentB->id)
            ->assertJsonPath('data.groups.0.grades.1.grade', '2')
            ->assertJsonPath('data.groups.0.points.0.student_id', $studentC->id)
            ->assertJsonPath('data.groups.0.points.0.points', 12)
            ->assertJsonPath('data.groups.0.comments.2.student_id', $this->student->id)
            ->assertJsonPath('data.groups.0.comments.2.comment', 'OK');
    });

    test('backfill command indexes existing legacy work groups', function () {
        $work = TeachingCourseWork::query()->create([
            'teaching_course_id' => $this->course->id,
            'type' => 'MA',
            'is_group_work' => true,
            'groups' => [[
                'student_ids' => [$this->student->id],
                'grade' => '2',
            ]],
        ]);

        $this->artisan('schooltool:backfill-teaching-course-work-group-students', ['--dry-run' => true])
            ->assertSuccessful();

        $this->assertDatabaseMissing('teaching_course_work_group_students', [
            'teaching_course_work_id' => $work->id,
            'user_id' => $this->student->id,
        ]);

        $this->artisan('schooltool:backfill-teaching-course-work-group-students')
            ->assertSuccessful();

        $this->assertDatabaseHas('teaching_course_work_group_students', [
            'teaching_course_work_id' => $work->id,
            'teaching_course_id' => $this->course->id,
            'user_id' => $this->student->id,
        ]);
    });
});
describe('configured plus minus grade scale for course works', function () {
    beforeEach(function () {
        $this->schoolyear->update(['name' => '2026/27', 'concerns' => '2026/27']);
        $scope = ['school_id' => $this->school->id, 'schoolyear_id' => $this->schoolyear->id, 'user_id' => $this->admin->id];
        $this->workArea = TeachingEntryArea::factory()->create($scope);
        $this->course->update(['teaching_entry_area_id' => $this->workArea->id]);
        $this->workScaleScope = [...$scope, 'teaching_entry_area_id' => $this->workArea->id,
            'category' => 'Benotung', 'has_properties' => true, 'properties_mode' => 'plus_minus'];
        $this->course->teachingCourseStudents()->firstOrCreate(['user_id' => $this->student->id]);
        $this->peerStudent = User::factory()->create([
            'school_id' => $this->school->id, 'schoolyear_id' => $this->schoolyear->id,
        ]);
        $this->peerStudent->assignRole('student');
        $this->course->teachingCourseStudents()->create(['user_id' => $this->peerStudent->id]);
        $this->actingAs($this->admin, 'sanctum');
    });

    test('work post restricts group and student grades to configured scale and keeps legacy unchanged', function (array $definitionAttributes, array $validGrades, array $invalidGrades) {
        TeachingEntryDefinition::factory()->create([
            ...$this->workScaleScope, 'short_name' => 'MA', ...$definitionAttributes,
        ]);
        $url = '/api/admin/teaching/course_works';

        foreach ($validGrades as $grade) {
            $groups = [['student_ids' => [$this->student->id], 'grade' => $grade,
                'grades' => [['student_id' => $this->student->id, 'grade' => $grade]]]];
            $this->postJson($url, ['teaching_course_id' => $this->course->id, 'type' => 'MA', 'groups' => $groups])
                ->assertCreated();
        }

        foreach ($invalidGrades as $grade) {
            $groups = [['student_ids' => [$this->student->id], 'grade' => $grade,
                'grades' => [['student_id' => $this->student->id, 'grade' => $grade]]]];
            $this->postJson($url, ['teaching_course_id' => $this->course->id, 'type' => 'MA', 'groups' => $groups])
                ->assertUnprocessable()->assertJsonValidationErrors(['groups.0.grade', 'groups.0.grades.0.grade']);
        }
    })->with([
        'legacy unchanged' => [
            ['fixed_properties' => []],
            ['+', '-', '++', '--', '0', '~', 'NA', 'VL', 'F'],
            ['+-', '~~'],
        ],
        'configured scale with tilde only' => [
            ['fixed_properties' => ['+', '-', '~'], 'property_evaluations' => [['property' => '~', 'evaluation' => 0.5]]],
            ['+', '-', '~', 'NA', 'VL', 'F', null, ''],
            ['0', '++', '--', '+-'],
        ],
        'anchor only scale' => [
            ['fixed_properties' => ['+', '-'], 'property_evaluations' => []],
            ['+', '-', 'NA', 'VL', 'F', null],
            ['0', '~', '++'],
        ],
    ]);

    test('work put preserves unchanged historical individual and group grades only for original person and group', function () {
        TeachingEntryDefinition::factory()->create([
            ...$this->workScaleScope, 'short_name' => 'MA',
            'fixed_properties' => ['+', '-', '~'], 'property_evaluations' => [['property' => '~', 'evaluation' => 0.5]],
        ]);
        TeachingEntryDefinition::factory()->create([
            ...$this->workScaleScope, 'short_name' => 'MB',
            'fixed_properties' => ['+', '-'], 'property_evaluations' => [],
        ]);

        $s1 = $this->student->id;
        $s2 = $this->peerStudent->id;
        $individualGroups = [[
            'student_ids' => [$s1, $s2], 'date' => '2026-10-06', 'grade' => null,
            'grades' => [['student_id' => $s1, 'grade' => '++'], ['student_id' => $s2, 'grade' => '~']],
            'comments' => [], 'points' => [],
        ]];
        $work = TeachingCourseWork::query()->create([
            'teaching_course_id' => $this->course->id, 'type' => 'MA', 'title' => 'Synthetische Arbeit',
            'is_group_work' => true, 'date_for_all_groups' => '2026-10-06',
            'finish_until_date' => '2026-10-13', 'groups' => $individualGroups, 'status' => [],
        ]);
        app(TeachingCourseWorkEntrySyncService::class)->syncWork($work);
        $url = "/api/admin/teaching/course_works/{$work->id}";

        $this->putJson($url, ['groups' => $individualGroups])->assertOk();
        $this->putJson($url, ['title' => 'Umbenannt ohne Gruppen'])->assertOk()
            ->assertJsonPath('data.title', 'Umbenannt ohne Gruppen');
        $this->putJson($url, ['finish_until_time' => '11:45'])->assertOk()
            ->assertJsonPath('data.finish_until_time', '11:45');
        expect($work->fresh()->teachingCourseStudentEntries()->where('user_id', $s1)->value('grade'))->toBe('++');

        $transferredToPeer = $individualGroups;
        $transferredToPeer[0]['grades'][1]['grade'] = '++';
        $this->putJson($url, ['groups' => $transferredToPeer])
            ->assertUnprocessable()->assertJsonValidationErrors('groups.0.grades.1.grade');

        $changedValue = $individualGroups;
        $changedValue[0]['grades'][0]['grade'] = '--';
        $this->putJson($url, ['groups' => $changedValue])
            ->assertUnprocessable()->assertJsonValidationErrors('groups.0.grades.0.grade');

        $this->putJson($url, ['type' => 'MB', 'groups' => $individualGroups])
            ->assertUnprocessable()->assertJsonValidationErrors('groups.0.grades.0.grade');
        $this->putJson($url, ['type' => 'MB'])
            ->assertUnprocessable()->assertJsonValidationErrors('groups.0.grades.0.grade');
        $this->putJson($url, ['type' => 'MB', 'expected_type' => 'MA'])
            ->assertUnprocessable();
        expect($work->fresh()->type)->toBe('MA');

        $groupGradeGroups = [['student_ids' => [$s1], 'date' => '2026-10-06', 'grade' => '++']];
        $groupWork = TeachingCourseWork::query()->create([
            'teaching_course_id' => $this->course->id, 'type' => 'MA', 'title' => 'Gruppennote Alt',
            'is_group_work' => true, 'date_for_all_groups' => '2026-10-06',
            'finish_until_date' => '2026-10-13', 'groups' => $groupGradeGroups, 'status' => [],
        ]);
        app(TeachingCourseWorkEntrySyncService::class)->syncWork($groupWork);
        $groupUrl = "/api/admin/teaching/course_works/{$groupWork->id}";

        $this->putJson($groupUrl, ['groups' => $groupGradeGroups])->assertOk();
        $this->putJson($groupUrl, ['description' => 'Metadaten ohne Gruppen'])->assertOk();

        $this->putJson($groupUrl, ['groups' => [['student_ids' => [$s2], 'grade' => '++']]])
            ->assertUnprocessable()->assertJsonValidationErrors('groups.0.grade');
        $this->putJson($groupUrl, ['groups' => [['student_ids' => [$s1, $s2], 'grade' => '++']]])
            ->assertUnprocessable()->assertJsonValidationErrors('groups.0.grade');
        expect($groupWork->fresh()->groups[0]['grade'])->toBe('++');
    });

    test('work put rejects cleared or removed individual override receiving historical group grade', function () {
        TeachingEntryDefinition::factory()->create([
            ...$this->workScaleScope, 'short_name' => 'MA',
            'fixed_properties' => ['+', '-', '~'], 'property_evaluations' => [['property' => '~', 'evaluation' => 0.5]],
        ]);
        $s1 = $this->student->id;
        $s2 = $this->peerStudent->id;
        $groups = [[
            'student_ids' => [$s1, $s2], 'date' => '2026-10-06', 'grade' => '++',
            'grades' => [['student_id' => $s2, 'grade' => '~']], 'comment' => 'Gruppe mit Override',
        ]];
        $work = TeachingCourseWork::query()->create([
            'teaching_course_id' => $this->course->id, 'type' => 'MA', 'title' => 'Override Schutz',
            'is_group_work' => true, 'date_for_all_groups' => '2026-10-06',
            'finish_until_date' => '2026-10-13', 'groups' => $groups, 'status' => [],
        ]);
        app(TeachingCourseWorkEntrySyncService::class)->syncWork($work);
        $url = "/api/admin/teaching/course_works/{$work->id}";

        $this->putJson($url, ['groups' => $groups])->assertOk();

        $commentAdjusted = $groups;
        $commentAdjusted[0]['comment'] = 'Kommentar geändert, Override bleibt';
        $this->putJson($url, ['groups' => $commentAdjusted])->assertOk();

        $persisted = $work->fresh()->groups;
        expect($persisted[0]['grade'])->toBe('++')
            ->and($persisted[0]['grades'][0]['grade'])->toBe('~');

        $clearedToNull = $persisted;
        $clearedToNull[0]['grades'][0]['grade'] = null;
        $this->putJson($url, ['groups' => $clearedToNull])
            ->assertUnprocessable()->assertJsonValidationErrors('groups.0.grade');

        $clearedToEmpty = $persisted;
        $clearedToEmpty[0]['grades'][0]['grade'] = '';
        $this->putJson($url, ['groups' => $clearedToEmpty])
            ->assertUnprocessable()->assertJsonValidationErrors('groups.0.grade');

        $rowRemoved = $persisted;
        $rowRemoved[0]['grades'] = [];
        $this->putJson($url, ['groups' => $rowRemoved])
            ->assertUnprocessable()->assertJsonValidationErrors('groups.0.grade');

        expect($work->fresh()->groups)->toEqual($persisted);
    });

    test('work put keeps identical stored groups without student ids on metadata updates but not new assignments', function () {
        TeachingEntryDefinition::factory()->create([
            ...$this->workScaleScope, 'short_name' => 'MA',
            'fixed_properties' => ['+', '-', '~'], 'property_evaluations' => [['property' => '~', 'evaluation' => 0.5]],
        ]);
        $legacyGroups = [[
            'grade' => '++', 'name' => 'Altgruppe', 'date' => '2026-10-06', 'comment' => 'Historische Sammelgruppe',
        ]];
        $makeLegacyWork = fn (string $title): TeachingCourseWork => TeachingCourseWork::query()->create([
            'teaching_course_id' => $this->course->id, 'type' => 'MA', 'title' => $title,
            'is_group_work' => true, 'date_for_all_groups' => '2026-10-06',
            'finish_until_date' => '2026-10-13', 'groups' => $legacyGroups, 'status' => [],
        ]);

        $work = $makeLegacyWork('Altbestand ohne Studenten');
        $url = "/api/admin/teaching/course_works/{$work->id}";

        $this->putJson($url, ['title' => 'Nur Titel geändert'])->assertOk()
            ->assertJsonPath('data.groups.0.grade', '++');
        $storedGroups = $work->fresh()->groups;
        $this->putJson($url, ['title' => 'Titel mit identischer Altgruppe', 'groups' => $storedGroups])
            ->assertOk();

        $workMissingGroups = $makeLegacyWork('Altbestand fehlende Gruppen im PUT');
        $this->putJson("/api/admin/teaching/course_works/{$workMissingGroups->id}", ['finish_until_time' => '10:15'])
            ->assertOk();

        $workStrict = $makeLegacyWork('Altbestand Neuzuweisung verboten');
        $strictUrl = "/api/admin/teaching/course_works/{$workStrict->id}";
        $this->putJson($strictUrl, ['groups' => [$legacyGroups[0], ['grade' => '++', 'name' => 'Neugruppe']]])
            ->assertUnprocessable()->assertJsonValidationErrors('groups.1.grade');

        $assignedToPerson = $legacyGroups;
        $assignedToPerson[0]['student_ids'] = [$this->student->id];
        $this->putJson($strictUrl, ['groups' => $assignedToPerson])
            ->assertUnprocessable()->assertJsonValidationErrors('groups.0.grade');

        expect($workStrict->fresh()->groups)->toEqual($legacyGroups);
    });
});
