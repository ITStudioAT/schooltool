<?php

use App\Jobs\RunLocalAbsenceWorkflow;
use App\Models\AbsenceCorrespondence;
use App\Models\Import116;
use App\Models\School;
use App\Models\Schoolyear;
use App\Models\TeachingClassHead;
use App\Models\TeachingCourse;
use App\Models\User;
use App\Models\WebUntisAbsence;
use App\Models\WebUntisInboxCheck;
use App\Services\AbsenceEvidenceReview;
use App\Services\LocalOutlookPilot;
use App\Services\WebUntisAbsenceReasons;
use App\Services\WebUntisInbox;
use App\Services\WebUntisOpenAbsenceImport;
use App\Services\WebUntisStoffService;
use App\Support\LocalAbsenceStartDate;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Spatie\Permission\Models\Role;

uses(RefreshDatabase::class);

function webUntisFixture(): array
{
    $school = School::factory()->create(['short_name' => 'cdgym']);
    $year = Schoolyear::factory()->create(['school_id' => $school->id, 'from' => '2026-09-01', 'until' => '2027-08-31']);
    $scope = ['school_id' => $school->id, 'schoolyear_id' => $year->id];
    $head = User::factory()->create([...$scope, 'is_active' => true]);
    $administrator = User::factory()->create([...$scope, 'is_active' => true]);
    $ordinaryTeacher = User::factory()->create([...$scope, 'is_active' => true]);
    $teacherRole = Role::findOrCreate('teacher', 'web');
    $head->assignRole($teacherRole);
    $ordinaryTeacher->assignRole($teacherRole);
    $administrator->assignRole(Role::findOrCreate('admin', 'web'));
    TeachingClassHead::create([...$scope, 'user_id' => $head->id, 'class_name' => '3A']);
    TeachingCourse::factory()->create([...$scope, 'user_id' => $head->id, 'classes' => ['3A', '3B']]);
    TeachingCourse::factory()->create([...$scope, 'user_id' => $ordinaryTeacher->id, 'classes' => ['3B', '3C']]);

    $ownStudent = Import116::factory()->create([
        ...$scope, 'class' => '3A', 'mother_name' => 'Kontakt A', 'mother_email' => 'kontakt-a@example.test',
        'father_name' => null, 'father_email' => null, 'first_name' => 'Ava', 'last_name' => 'Beispiel',
    ]);
    $otherStudent = Import116::factory()->create([
        ...$scope, 'class' => '3B', 'mother_name' => 'Kontakt B', 'mother_email' => 'kontakt-b@example.test',
        'father_name' => null, 'father_email' => null,
    ]);

    return [$head, $administrator, $ordinaryTeacher, $ownStudent, $otherStudent];
}

it('opens WebUntis for a class head and keeps other administration functions and unrelated contacts private', function () {
    [$head, , $ordinaryTeacher, $ownStudent] = webUntisFixture();
    $this->actingAs($head, 'web');

    $this->get('/admin/verwaltung?panel=webuntis')->assertOk();
    $this->get('/admin/verwaltung?panel=contacts')->assertOk();
    $this->get('/admin/verwaltung?panel=absences')->assertOk();
    $this->get('/admin/verwaltung?panel=messages')->assertOk();
    $this->get('/admin/verwaltung?panel=outlook')->assertForbidden();
    $this->get('/admin/verwaltung?panel=emails')->assertForbidden();
    $this->getJson('/api/admin/config')->assertOk()
        ->assertJsonPath('capabilities.administration', true)
        ->assertJsonPath('capabilities.webuntis_class_head', true)
        ->assertJsonPath('capabilities.administration_tools', false);

    $this->getJson('/admin/verwaltung/webuntis')->assertOk()
        ->assertJsonPath('head_classes', ['3A'])
        ->assertJsonPath('contact_classes', ['3A', '3B'])
        ->assertJsonPath('students.0.id', $ownStudent->id)
        ->assertJsonPath('students.0.contacts.0.email', 'kontakt-a@example.test')
        ->assertJsonMissing(['email' => 'kontakt-b@example.test']);

    $this->getJson('/admin/verwaltung/webuntis?class_name=3C')->assertNotFound();

    app('auth')->forgetGuards();
    $this->actingAs($ordinaryTeacher, 'web');
    $this->get('/admin/verwaltung?panel=webuntis')->assertForbidden();
    $this->getJson('/admin/verwaltung/webuntis?class_name=3B')->assertForbidden();
});

it('shows all active contacts for an own teaching class and limits absence writes to the official head classes', function () {
    [$head, $administrator, , , $otherStudent] = webUntisFixture();
    $scope = ['school_id' => $head->school_id, 'schoolyear_id' => $head->schoolyear_id];
    $secondStudent = Import116::factory()->create([
        ...$scope, 'class' => '3B', 'mother_email' => 'kontakt-zwei@example.test',
    ]);
    Import116::factory()->deleted()->create([
        ...$scope, 'class' => '3B', 'mother_email' => 'inaktiv@example.test',
    ]);
    Import116::factory()->create(['class' => '3B', 'mother_email' => 'fremde-schule@example.test']);
    $previousYear = Schoolyear::factory()->create(['school_id' => $head->school_id]);
    $previousScope = [...$scope, 'schoolyear_id' => $previousYear->id];
    TeachingCourse::factory()->create([...$previousScope, 'user_id' => $head->id, 'classes' => ['2A']]);
    Import116::factory()->create([...$previousScope, 'class' => '3B', 'mother_email' => 'vorjahr@example.test']);

    $this->actingAs($head, 'web');
    $this->getJson('/admin/verwaltung/webuntis?class_name=3B')->assertOk()
        ->assertJsonPath('contact_classes', ['3A', '3B'])
        ->assertJsonPath('class_name', '3B')
        ->assertJsonCount(2, 'students')
        ->assertJsonFragment(['id' => $otherStudent->id])
        ->assertJsonFragment(['id' => $secondStudent->id, 'email' => 'kontakt-zwei@example.test'])
        ->assertJsonFragment(['email' => 'kontakt-b@example.test'])
        ->assertJsonPath('absences', []);

    $this->postJson('/admin/verwaltung/webuntis/fehlzeiten', [
        'student_id' => $otherStudent->id, 'request_id' => (string) Str::uuid(), 'absence_date' => '2026-12-01', 'status' => 'open',
    ])->assertNotFound();

    app('auth')->forgetGuards();
    $this->actingAs($administrator, 'web');
    $this->getJson('/admin/verwaltung/webuntis')->assertForbidden();
    $this->putJson('/api/admin/teachers/'.$head->id.'/class-head', ['class_names' => []])->assertOk();

    app('auth')->forgetGuards();
    $this->actingAs($head, 'web');
    $this->getJson('/admin/verwaltung/webuntis?class_name=3B')->assertForbidden();
});

it('stores an absence once, encrypts the note, and detects concurrent edits', function () {
    [$head, , , $student] = webUntisFixture();
    $this->actingAs($head, 'web');

    $payload = [
        'student_id' => $student->id, 'request_id' => (string) Str::uuid(), 'absence_date' => '2026-12-01',
        'starts_at' => '08:00', 'ends_at' => '10:00', 'status' => 'open', 'note' => 'Fiktive Notiz',
    ];
    $endpoint = '/admin/verwaltung/webuntis/fehlzeiten';
    $response = $this->postJson($endpoint, $payload)->assertCreated()->assertJsonPath('absence.status', 'open');
    $id = $response->json('absence.id');
    $this->postJson($endpoint, $payload)->assertOk()->assertJsonPath('absence.id', $id);
    expect(WebUntisAbsence::query()->count())->toBe(1);
    expect(WebUntisAbsence::findOrFail($id)->getRawOriginal('note'))->not->toBe('Fiktive Notiz');

    $changes = ['absence_date' => '2026-12-01', 'status' => 'excused', 'version' => 1];
    $this->putJson($endpoint.'/'.$id, $changes)->assertOk()->assertJsonPath('absence.version', 2);
    $this->putJson($endpoint.'/'.$id, $changes)->assertConflict();
    $this->getJson('/admin/verwaltung/webuntis')->assertOk()->assertJsonPath('absences.0.status', 'excused');
});

it('imports open WebUntis absences once and keeps local edits when the WebUntis report changes', function () {
    [$head, , , $student] = webUntisFixture();
    $this->travelTo(now('Europe/Vienna')->setDate(2027, 1, 5));
    config(['app.url' => 'http://localhost:8000', 'cache.stores.file' => ['driver' => 'array']]);
    $this->actingAs($head, 'web')->withServerVariables(['REMOTE_ADDR' => '127.0.0.1', 'SERVER_ADDR' => '127.0.0.1']);
    $url = 'http://localhost:8000/admin/verwaltung/webuntis/fehlzeiten';
    $header = "\xEF\xBB\xBF"."Langname\tVorname\tID\tKlasse\tBeginndatum\tBeginnzeit\tEnddatum\tEndzeit\tStatus\r\n";
    $row = "Beispiel\tAva\t42\t3A\t1.12.2026\t09:00\t2.12.2026\t08:00\t\r\n";
    $unmatched = "Muster\tUnbekannt\t43\t3A\t1.12.2026\t09:00\t1.12.2026\t10:00\t[offen]\r\n";
    $closed = "Beispiel\tAva\t42\t3A\t5.12.2026\t09:00\t5.12.2026\t10:00\tEntschuldigt\r\n";
    $scope = ['className' => '3A', 'from' => '2026-09-01', 'until' => '2027-08-31'];
    $browser = $this->mock(WebUntisStoffService::class);
    $browser->shouldReceive('readAbsences')->once()
        ->withArgs(fn (User $actor, string $school, array $parameters): bool => $actor->is($head)
            && $school === config('services.webuntis.schools.cdgym')
            && $parameters === [...$scope, 'loadReasons' => true])
        ->andReturn(['ok' => true, 'csv' => $header.$row.$row.$closed, 'reasons' => [['id' => '21', 'label' => 'Krankheit']]]);
    $browser->shouldReceive('readAbsences')->times(3)
        ->withArgs(fn (User $actor, string $school, array $parameters): bool => $actor->is($head)
            && $school === config('services.webuntis.schools.cdgym')
            && $parameters === $scope)
        ->andReturn(
            ['ok' => true, 'csv' => $header.$row],
            ['ok' => true, 'csv' => $header.$unmatched],
            ['ok' => true, 'csv' => $header],
        );

    $this->postJson($url.'/importieren', ['class_name' => '3B'])->assertForbidden();
    $this->postJson($url.'/importieren', ['class_name' => '3A'], ['X-Forwarded-For' => '127.0.0.1'])->assertNotFound();
    $this->postJson($url.'/importieren', ['class_name' => '3A'])->assertOk()
        ->assertExactJson(['found' => 1, 'added' => 1, 'unmatched' => 0, 'inbox_checked' => false]);
    $absence = WebUntisAbsence::query()->sole();
    expect($absence->student_code)->toBe($student->student_code)
        ->and($absence->ends_on->format('Y-m-d'))->toBe('2026-12-02');

    $this->putJson($url.'/'.$absence->id, ['status' => 'excused', 'note' => 'Fiktive Notiz', 'version' => 1])
        ->assertOk()->assertJsonPath('absence.status', 'excused');
    $this->postJson($url.'/importieren', ['class_name' => '3A'])->assertOk()
        ->assertExactJson(['found' => 1, 'added' => 0, 'unmatched' => 0, 'inbox_checked' => false]);
    $this->postJson($url.'/importieren', ['class_name' => '3A'])->assertOk()
        ->assertExactJson(['found' => 0, 'added' => 0, 'unmatched' => 1, 'inbox_checked' => false]);
    expect($absence->refresh()->webuntis_open)->toBeTrue();
    $this->postJson($url.'/importieren', ['class_name' => '3A'])->assertOk()
        ->assertExactJson(['found' => 0, 'added' => 0, 'unmatched' => 0, 'inbox_checked' => false]);
    expect(WebUntisAbsence::query()->count())->toBe(1)
        ->and($absence->refresh()->webuntis_open)->toBeFalse()
        ->and($absence->status)->toBe('excused')
        ->and($absence->note)->toBe('Fiktive Notiz');
    $this->getJson('/admin/verwaltung/webuntis')->assertOk()
        ->assertJsonCount(0, 'current_absences')
        ->assertJsonPath('completed_absences.0.id', $absence->id);
});

it('rejects a WebUntis report for another class before saving any row', function () {
    [$head] = webUntisFixture();
    $this->travelTo(now('Europe/Vienna')->setDate(2027, 1, 5));
    config(['app.url' => 'http://localhost:8000']);
    $this->actingAs($head, 'web')->withServerVariables(['REMOTE_ADDR' => '127.0.0.1', 'SERVER_ADDR' => '127.0.0.1']);
    $this->mock(WebUntisStoffService::class)->shouldReceive('readAbsences')->once()->andReturn([
        'ok' => true,
        'csv' => "Langname\tVorname\tKlasse\tBeginndatum\tBeginnzeit\tEnddatum\tEndzeit\tStatus\n"
            ."Beispiel\tAva\t3A\t1.12.2026\t09:00\t1.12.2026\t10:00\t\n"
            ."Beispiel\tAva\t3B\t1.12.2026\t09:00\t1.12.2026\t10:00\t\n",
    ]);

    $this->postJson('http://localhost:8000/admin/verwaltung/webuntis/fehlzeiten/importieren', ['class_name' => '3A'])
        ->assertStatus(502);
    expect(WebUntisAbsence::query()->count())->toBe(0);
});

it('archives only messages assigned to a pupil with open absences and retains the inbox checkpoint', function () {
    [$head, , $other] = webUntisFixture();
    Import116::factory()->create([
        'school_id' => $head->school_id, 'schoolyear_id' => $head->schoolyear_id, 'class' => '3A',
        'first_name' => 'Mira', 'last_name' => 'Muster',
    ]);
    $this->travelTo(now('Europe/Vienna')->setDate(2027, 1, 5));
    config(['app.url' => 'http://localhost:8000']);
    $this->actingAs($head, 'web')->withServerVariables(['REMOTE_ADDR' => '127.0.0.1', 'SERVER_ADDR' => '127.0.0.1']);
    $overview = 'http://localhost:8000/admin/verwaltung/webuntis';
    $url = $overview.'/fehlzeiten/importieren';
    $csv = "Langname\tVorname\tKlasse\tBeginndatum\tBeginnzeit\tEnddatum\tEndzeit\tStatus\n"
        ."Beispiel\tAva\t3A\t1.12.2026\t09:00\t1.12.2026\t10:00\t\n";
    $message = fn (string $id, string $sentAt): array => [
        'id' => $id, 'sent_at' => $sentAt, 'subject' => 'Fiktiver Betreff '.$id, 'sender' => 'Testkontakt',
        'content' => '<p>Vertraulicher Testinhalt zu Ava Beispiel</p>',
    ];
    $report = fn (?array $inbox): array => ['ok' => true, 'csv' => $csv, 'inbox' => $inbox];
    $old = $message('1', '2026-12-01T10:00:00+01:00');
    $first = $message('2', '2027-01-04T15:00:00+01:00');
    $second = $message('3', '2027-01-05T12:05:00+01:00');
    $unrelated = [...$first, 'id' => '4', 'content' => 'Mira Muster'];
    $wrongClass = [...$first, 'id' => '5', 'sender_class' => '3B'];
    $this->mock(WebUntisStoffService::class)->shouldReceive('readAbsences')->times(4)->andReturn(
        $report(['checked_at' => '2027-01-05T12:00:00+01:00', 'items' => [$old, $first, $unrelated, $wrongClass]]),
        $report(null),
        $report(['checked_at' => '2027-01-05T12:10:00+01:00', 'items' => [$old, $first, $second]]),
        $report(['checked_at' => '2027-01-05T12:15:00+01:00', 'items' => [$old, $first, $second]]),
    );

    $this->postJson($url, ['class_name' => '3A'])->assertOk()->assertJsonPath('inbox_checked', true);
    $this->getJson($overview)->assertOk()->assertJsonCount(1, 'inbox.messages')
        ->assertJsonPath('inbox.messages.0.id', '2')
        ->assertJsonPath('archived_messages.0.class_name', '3A')
        ->assertJsonPath('current_absences.0.class_name', '3A')
        ->assertDontSee('Vertraulicher Testinhalt');
    $archived = AbsenceCorrespondence::query()->sole();
    expect($archived->content)->toBe($first['content'])
        ->and($archived->class_name)->toBe('3A')
        ->and($archived->getRawOriginal('content'))->not->toContain('Vertraulicher Testinhalt')
        ->and(WebUntisInboxCheck::query()->sole()->snapshot['seen'])->toBe(['1', '2']);

    $this->postJson($url, ['class_name' => '3A'])->assertOk()->assertJsonPath('inbox_checked', false);
    $this->getJson($overview)->assertOk()->assertJsonPath('inbox.checked_at', '2027-01-05T11:00:00.000000Z');

    $this->postJson($url, ['class_name' => '3A'])->assertOk()->assertJsonPath('inbox_checked', true);
    $this->getJson($overview)->assertOk()->assertJsonCount(1, 'inbox.messages')
        ->assertJsonPath('inbox.messages.0.id', '3')
        ->assertJsonPath('inbox.since', '2027-01-05T11:00:00.000000Z');
    $this->getJson($overview.'?class_name=3B')->assertOk()->assertJsonPath('inbox', null);

    $this->postJson($url, ['class_name' => '3A'])->assertOk()->assertJsonPath('inbox_checked', true);
    $this->getJson($overview)->assertOk()->assertJsonPath('inbox.messages', [])->assertJsonCount(2, 'archived_messages');
    expect(AbsenceCorrespondence::query()->count())->toBe(2);

    TeachingClassHead::create(['school_id' => $other->school_id, 'schoolyear_id' => $other->schoolyear_id,
        'user_id' => $other->id, 'class_name' => '3A']);
    app('auth')->forgetGuards();
    $this->actingAs($other, 'web');
    $this->getJson($overview)->assertOk()->assertJsonPath('inbox', null);
});

it('reviews original intervals with earlier evidence and exposes relevant attachments only to the owner', function () {
    [$head, , $other, $student] = webUntisFixture();
    $head->assignRole(Role::findOrCreate('admin', 'web'));
    $this->travelTo(now('Europe/Vienna')->setDate(2027, 1, 8)->setTime(12, 0));
    $scope = [
        'school_id' => $head->school_id, 'schoolyear_id' => $head->schoolyear_id, 'class_name' => '3A',
        'student_code' => $student->student_code, 'student_name' => 'Ava Beispiel', 'status' => 'open', 'webuntis_open' => true,
        'starts_at' => '08:00', 'ends_at' => '12:00',
    ];
    foreach (['2027-01-05', '2027-01-06', '2027-01-07'] as $date) {
        WebUntisAbsence::query()->create([...$scope, 'absence_date' => $date, 'request_id' => (string) Str::uuid()]);
    }

    $school = config('services.webuntis.schools.cdgym');
    $association = ['class_name' => '3A', 'student_code' => $student->student_code, 'sender' => 'Ava Beispiel'];
    AbsenceCorrespondence::storeMessages($head, AbsenceCorrespondence::WEBUNTIS, $head->email, hash('sha256', $school."\n".$head->email), [
        [
            ...$association, 'id' => 'partial', 'subject' => 'Entschuldigung',
            'message_at' => '2027-01-06T15:00:00Z', 'content' => 'Bitte entschuldigen Sie mich am 6. Januar von 8:00 Uhr bis 10:00 Uhr.',
        ],
        [
            ...$association, 'id' => 'candidate', 'subject' => 'Möglicher Beleg',
            'message_at' => '2027-01-05T13:00:00Z', 'content' => 'Am 07.01.2027 fehle ich eventuell. Beleg im Anhang.',
            'attachments' => [['id' => 'test-attachment', 'name' => 'Beleg.pdf', 'size' => 12, 'content' => base64_encode('SYNTHETIC PDF')]],
        ],
        [
            ...$association, 'id' => 'full', 'subject' => 'Vorabmeldung über WebUntis',
            'message_at' => '2027-01-04T08:00:00Z', 'content' => 'Bitte entschuldigen Sie mich am 05.01.2027 ganztägig.',
        ],
    ]);
    AbsenceCorrespondence::storeMessages($head, AbsenceCorrespondence::OUTLOOK, 'example@cdgym.at', hash('sha256', 'example@cdgym.at'), [[
        'id' => 'advance', 'subject' => 'Vorabmeldung', 'message_at' => '2027-01-04T07:00:00Z',
        'sent_at' => '2027-01-04T06:55:00Z', 'sender' => $student->mother_email,
        'content' => 'Bitte entschuldigen Sie Ava Beispiel morgen ganztägig.',
    ]]);

    $this->actingAs($head, 'web');
    $this->getJson('/admin/verwaltung/webuntis')->assertOk()
        ->assertJsonPath('current_absences.0.review_status', 'unclear')
        ->assertJsonPath('current_absences.1.review_status', 'unclear')
        ->assertJsonPath('current_absences.2.review_status', 'excused')
        ->assertJsonPath('current_absences.2.evidence_review.coverage', 'full')
        ->assertJsonCount(1, 'completed_absences')
        ->assertJsonPath('completed_absences.0.review_status', 'excused')
        ->assertJsonPath('current_absences.0.evidence_review.coverage', 'unclear')
        ->assertJsonPath('current_absences.0.evidence_review.candidates.0.attachments.0.name', 'Beleg.pdf')
        ->assertJsonPath('current_absences.1.evidence_review.coverage', 'partial')
        ->assertJsonPath('current_absences.1.evidence_review.evidence.0.covered_intervals.0.until', '2027-01-06T09:00:00.000000Z')
        ->assertJsonPath('current_absences.1.evidence_review.uncovered_intervals.0.until', '2027-01-06T11:00:00.000000Z')
        ->assertJsonPath('current_absences.1.evidence_review.checked_at', '2027-01-08T11:00:00.000000Z');

    $reviews = app(AbsenceEvidenceReview::class)->check($head, WebUntisAbsence::query()->orderBy('absence_date')->get(), ['3A'], true);
    expect(reset($reviews)['coverage'])->toBe('full')
        ->and(array_column(reset($reviews)['evidence'], 'subject'))->toContain('Vorabmeldung');

    $message = AbsenceCorrespondence::query()->where('message_key', hash('sha256', 'candidate'))->sole();
    $attachment = $message->attachments()->sole();
    $url = route('admin.administration.webuntis.evidence-attachment', [$message, $attachment], false);
    $this->get($url)->assertOk()->assertDownload('Beleg.pdf')->assertSee('SYNTHETIC PDF');
    TeachingClassHead::create(['school_id' => $other->school_id, 'schoolyear_id' => $other->schoolyear_id,
        'user_id' => $other->id, 'class_name' => '3A']);
    app('auth')->forgetGuards();
    $this->actingAs($other, 'web')->get($url)->assertNotFound();
});

it('makes the WebUntis categories available after the access check', function () {
    [$head] = webUntisFixture();
    $this->travelTo(now('Europe/Vienna')->setDate(2027, 1, 5));
    config(['cache.stores.file' => ['driver' => 'array']]);
    $categories = [['id' => '21', 'label' => 'Krankheit']];
    $this->mock(WebUntisStoffService::class)->shouldReceive('readAbsences')->once()
        ->withArgs(fn (...$args): bool => ($args[2]['loadReasons'] ?? false) && ($args[5] ?? false))
        ->andReturn(['ok' => true, 'reasons' => $categories]);

    expect(app(WebUntisOpenAbsenceImport::class)->run($head, '3A', checkOnly: true))->toBe(['ok' => true]);
    $this->actingAs($head, 'web')->getJson('/admin/verwaltung/webuntis')
        ->assertOk()->assertJsonPath('webuntis_reasons', $categories);
});

it('retains a manual decision and validates its WebUntis category against the school catalogue', function () {
    config(['cache.stores.file' => ['driver' => 'array']]);
    [$head, , , $student] = webUntisFixture();
    $school = config('services.webuntis.schools.cdgym');
    $reasons = app(WebUntisAbsenceReasons::class);
    $reasons->remember($head, $school, [['id' => '21', 'label' => 'Krankheit']]);
    $reasons->remember($head, $school, [['id' => '22', 'label' => 'Anderer Grund']]);
    $absence = WebUntisAbsence::query()->create([
        'school_id' => $head->school_id, 'schoolyear_id' => $head->schoolyear_id,
        'class_name' => '3A', 'student_code' => $student->student_code, 'student_name' => 'Ava Beispiel',
        'status' => 'open', 'webuntis_open' => true, 'webuntis_key' => str_repeat('a', 64),
        'absence_date' => '2027-01-05', 'request_id' => (string) Str::uuid(),
    ]);

    $this->actingAs($head, 'web');
    $overview = '/admin/verwaltung/webuntis';
    $endpoint = $overview.'/fehlzeiten/'.$absence->id;
    $decision = ['version' => 1, 'status' => 'unexcused', 'note' => 'Rücksprache erfolgt'];
    $this->putJson($endpoint, [...$decision, 'webuntis_reason_id' => '22'])->assertUnprocessable()
        ->assertJsonValidationErrors('webuntis_reason_id');
    $this->putJson($endpoint, [...$decision, 'webuntis_reason_id' => '21'])->assertOk();
    $this->putJson($endpoint, [...$decision, 'webuntis_reason_id' => '21'])->assertConflict();
    $this->getJson($overview)->assertOk()
        ->assertJsonPath('webuntis_reasons', [['id' => '21', 'label' => 'Krankheit']])
        ->assertJsonPath('current_absences.0.review_status', 'unexcused')
        ->assertJsonPath('current_absences.0.webuntis_reason.label', 'Krankheit')
        ->assertJsonPath('current_absences.0.note', 'Rücksprache erfolgt')
        ->assertJsonPath('current_absences.0.webuntis_open', true);
    expect($absence->fresh()->decided_at)->not->toBeNull();
});

it('saves the open WebUntis absence before reporting that Outlook needs a login', function () {
    Queue::fake();
    config(['app.url' => 'http://localhost:8000', 'cache.stores.file' => ['driver' => 'array']]);
    $this->travelTo(CarbonImmutable::parse('2027-01-08 13:15:00', 'Europe/Vienna'));
    [$head, , , $student] = webUntisFixture();
    $head->assignRole(Role::findOrCreate('admin', 'web'));
    $this->actingAs($head, 'web')->withServerVariables(['REMOTE_ADDR' => '127.0.0.1', 'SERVER_ADDR' => '127.0.0.1']);
    $url = 'http://localhost:8000/admin/verwaltung/webuntis/fehlzeiten/importieren';

    $browser = $this->mock(WebUntisStoffService::class);
    $browser->shouldReceive('readAbsences')->once()->withArgs(fn (...$args): bool => $args[5] === true)
        ->andReturn(['ok' => true]);
    $browser->shouldReceive('readAbsences')->once()->withArgs(fn (...$args): bool => $args[5] === false)
        ->andReturnUsing(function ($user, $url, $scope, $login, $progress): array {
            $progress('report');
            $progress('download');

            return [
                'ok' => true,
                'csv' => "Langname\tVorname\tKlasse\tBeginndatum\tBeginnzeit\tEnddatum\tEndzeit\tStatus\n"
                    ."Beispiel\tAva\t3A\t21.10.2026\t07:45\t21.10.2026\t07:52\t[offen]\n",
            ];
        });
    $outlook = $this->mock(LocalOutlookPilot::class);
    $outlook->shouldReceive('accounts')->andReturn(['example@cdgym.at']);
    $outlook->shouldReceive('parentMailForAll')->once()->andReturnUsing(function ($user, $administration, $classes, $progress) use ($student): array {
        $progress('outlook_search');
        expect(WebUntisAbsence::query()->where('student_code', $student->student_code)->where('webuntis_open', true)->exists())->toBeTrue();

        return [['slot' => 2, 'status' => 'opened']];
    });

    $this->postJson($url, ['class_name' => '3A', 'queued' => true, 'all_classes' => true, 'download_started' => true])
        ->assertOk()->assertJsonPath('workflow.stage', 'queued');

    app()->instance('env', 'local');
    try {
        $this->app->call([Queue::pushed(RunLocalAbsenceWorkflow::class)->sole(), 'handle']);
    } finally {
        app()->instance('env', 'testing');
    }
    $this->getJson('http://localhost:8000/admin/verwaltung/webuntis/abrufstatus')->assertOk()
        ->assertJsonPath('workflow.stage', 'done')
        ->assertJsonPath('workflow.import.added', 1)
        ->assertJsonPath('workflow.action', null)
        ->assertJsonPath('workflow.message', 'Offene Fehlzeiten sind gespeichert. Bitte melde dich für Outlook-Postfach 2 im Microsoft-Fenster an und starte den E-Mail-Abruf erneut.');
});

it('keeps the download timestamp separate from confirmed WebUntis decisions', function () {
    config(['app.url' => 'http://localhost:8000', 'cache.stores.file' => ['driver' => 'array']]);
    $this->travelTo(CarbonImmutable::parse('2027-01-08 13:15:00', 'Europe/Vienna'));
    [$head, , , $student] = webUntisFixture();
    $initialDate = '2026-12-19T23:00:00.000000Z';
    app(LocalAbsenceStartDate::class)->setReviewDate($head, CarbonImmutable::parse($initialDate));
    $values = [
        'school_id' => $head->school_id, 'schoolyear_id' => $head->schoolyear_id, 'class_name' => '3A',
        'student_code' => $student->student_code, 'student_name' => 'Ava Beispiel',
        'absence_date' => '2027-01-05', 'webuntis_open' => true,
    ];
    $decided = WebUntisAbsence::query()->create([
        ...$values, 'status' => 'unexcused', 'webuntis_key' => str_repeat('b', 64), 'request_id' => (string) Str::uuid(),
        'decided_at' => now(), 'webuntis_reason' => ['id' => '21', 'label' => 'Krankheit'], 'note' => 'Testtext',
    ]);
    $this->actingAs($head, 'web')->withServerVariables(['REMOTE_ADDR' => '127.0.0.1', 'SERVER_ADDR' => '127.0.0.1']);
    $url = 'http://localhost:8000/admin/verwaltung/webuntis/fehlzeiten/importieren';
    $browser = $this->mock(WebUntisStoffService::class);
    $browser->shouldReceive('readAbsences')->once()->withArgs(fn (...$args): bool => ! isset($args[2]['decisions']))
        ->andReturn(['ok' => true, 'csv' => "Langname\tVorname\tKlasse\tBeginndatum\tBeginnzeit\tEnddatum\tEndzeit\tStatus\n"]);
    $stamp = '2027-01-08T12:15:00.000000Z';
    $this->postJson($url, ['class_name' => '3A', 'download_started' => true])->assertOk()->assertJsonPath('last_download_at', $stamp);
    $this->getJson('/admin/verwaltung/webuntis')->assertJsonPath('review_date', $initialDate);

    $open = WebUntisAbsence::query()->create([
        ...$values, 'status' => 'open', 'webuntis_key' => str_repeat('c', 64), 'request_id' => (string) Str::uuid(),
    ]);
    $browser->shouldReceive('readAbsences')->twice()->withArgs(fn (...$args): bool => array_column($args[2]['decisions'], 'id') === [$decided->id]
        && $args[2]['decisions'][0]['status'] === 'unexcused'
        && $args[2]['decisions'][0]['reason']['id'] === '21'
        && $args[2]['decisions'][0]['note'] === 'Testtext')
        ->andReturn(['ok' => true, 'confirmed' => []], [
            'ok' => true, 'confirmed' => [$decided->id => '42', $open->id => '43'],
            'notifications' => [$decided->id => ['notified' => true, 'at' => '2027-01-08T13:32']],
        ]);
    $this->travel(20)->minutes();
    $this->postJson($url, ['class_name' => '3A', 'apply_decisions' => true])->assertOk()->assertExactJson(['confirmed' => 0, 'remaining' => 1]);
    $this->getJson('/admin/verwaltung/webuntis')->assertJsonPath('review_date', $initialDate)
        ->assertJsonPath('completed_absences.0.id', $decided->id)
        ->assertJsonPath('completed_absences.0.webuntis_status', null);
    $this->postJson($url, ['class_name' => '3A', 'apply_decisions' => true])->assertOk()->assertExactJson(['confirmed' => 1, 'remaining' => 0]);
    $this->postJson($url, ['class_name' => '3A', 'apply_decisions' => true])->assertOk()->assertExactJson(['confirmed' => 0, 'remaining' => 0]);
    $this->getJson('/admin/verwaltung/webuntis')->assertOk()->assertJsonPath('last_download_at', $stamp)
        ->assertJsonPath('review_date', $stamp)
        ->assertJsonPath('completed_absences.0.webuntis_synced', true)
        ->assertJsonPath('completed_absences.0.webuntis_status', 'unexcused')
        ->assertJsonPath('completed_absences.0.webuntis_imported_at', $decided->created_at->toIso8601String())
        ->assertJsonPath('completed_absences.0.webuntis_parent_notification.notified', true)
        ->assertJsonPath('completed_absences.0.webuntis_parent_notification.at', '2027-01-08T13:32:00+01:00')
        ->assertJsonPath('completed_absences.0.id', $decided->id)
        ->assertJsonCount(1, 'current_absences')
        ->assertJsonPath('current_absences.0.id', $open->id);
    expect($decided->fresh()->webuntis_interval_id)->toBe('42')
        ->and($open->fresh()->webuntis_open)->toBeTrue();
});

it('deletes only an unchanged manual absence in the class heads own class', function () {
    [$head, , $other, $student] = webUntisFixture();
    $endpoint = '/admin/verwaltung/webuntis/fehlzeiten';
    $this->actingAs($head, 'web');
    $manualId = $this->postJson($endpoint, [
        'student_id' => $student->id, 'request_id' => (string) Str::uuid(), 'absence_date' => '2026-12-01', 'status' => 'open',
    ])->assertCreated()->json('absence.id');
    $imported = WebUntisAbsence::query()->create([
        ...WebUntisAbsence::query()->findOrFail($manualId)->only(['school_id', 'schoolyear_id', 'class_name', 'student_code', 'student_name', 'absence_date', 'status']),
        'webuntis_key' => str_repeat('a', 64), 'webuntis_open' => true, 'request_id' => (string) Str::uuid(),
    ]);

    $this->deleteJson($endpoint.'/'.$imported->id, ['version' => 1])->assertNotFound();
    $this->deleteJson($endpoint.'/'.$manualId, ['version' => 2])->assertConflict();
    app('auth')->forgetGuards();
    $this->actingAs($other, 'web');
    $this->deleteJson($endpoint.'/'.$manualId, ['version' => 1])->assertForbidden();
    app('auth')->forgetGuards();
    $this->actingAs($head, 'web');
    $this->deleteJson($endpoint.'/'.$manualId, ['version' => 1])->assertOk()->assertJsonPath('deleted', true);
    expect(WebUntisAbsence::query()->sole()->id)->toBe($imported->id);
});

it('streams the actual import steps before reporting the result', function () {
    [$head] = webUntisFixture();
    $this->travelTo(now('Europe/Vienna')->setDate(2027, 1, 5));
    config(['app.url' => 'http://localhost:8000']);
    $this->actingAs($head, 'web')->withServerVariables(['REMOTE_ADDR' => '127.0.0.1', 'SERVER_ADDR' => '127.0.0.1']);
    $this->mock(WebUntisStoffService::class)->shouldReceive('readAbsences')->once()
        ->andReturnUsing(function ($user, $url, $range, $login, Closure $progress): array {
            $progress('connect');
            $progress('download');
            $progress('inbox');

            return ['ok' => true, 'csv' => "Langname\tVorname\tKlasse\tBeginndatum\tBeginnzeit\tEnddatum\tEndzeit\tStatus\n"];
        });

    $response = $this->postJson('http://localhost:8000/admin/verwaltung/webuntis/fehlzeiten/importieren',
        ['class_name' => '3A'], ['Accept' => 'application/json, application/x-ndjson'],
    )->assertOk()->assertHeader('Content-Type', 'application/x-ndjson');
    $events = array_map(fn (string $line): array => json_decode($line, true, flags: JSON_THROW_ON_ERROR),
        explode("\n", trim($response->streamedContent())),
    );

    expect(array_column(array_column($events, 'data'), 'step'))
        ->toBe(['prepare', 'connect', 'download', 'inbox', 'validate', 'save'])
        ->and(end($events))->toBe(['type' => 'result', 'data' => ['found' => 0, 'added' => 0, 'unmatched' => 0, 'inbox_checked' => false]]);
});

it('keeps WebUntis login challenges scoped and uses each private key only once', function () {
    [$head] = webUntisFixture();
    $this->travelTo(now('Europe/Vienna')->setDate(2027, 1, 5));
    config(['app.url' => 'http://localhost:8000']);
    $this->actingAs($head, 'web')->withServerVariables(['REMOTE_ADDR' => '127.0.0.1', 'SERVER_ADDR' => '127.0.0.1']);
    $url = 'http://localhost:8000/admin/verwaltung/webuntis/fehlzeiten/importieren';
    $challenge = [
        'ok' => false, 'status' => 'login_required', 'message' => 'Bitte anmelden.',
        'publicKey' => 'Test-Public-Key', 'privateKey' => 'Test-Private-Key',
    ];
    $cipher = str_repeat('A', 342).'==';
    $browser = $this->mock(WebUntisStoffService::class);
    $browser->shouldReceive('readAbsences')->withArgs(fn (...$args): bool => count($args) === 3)->twice()->andReturn($challenge);
    $browser->shouldReceive('readAbsences')->withArgs(fn (...$args): bool => count($args) === 4 && $args[3] === [
        'privateKey' => $challenge['privateKey'], 'encryptedUsername' => [$cipher], 'encryptedPassword' => [$cipher],
    ])->once()->andReturn([
        'ok' => true,
        'csv' => "Langname\tVorname\tKlasse\tBeginndatum\tBeginnzeit\tEnddatum\tEndzeit\tStatus\n",
    ]);

    $first = $this->postJson($url, ['class_name' => '3A'])->assertOk()
        ->assertJsonPath('login.key', 'Test-Public-Key')
        ->assertDontSee('Test-Private-Key');
    $id = $first->json('login.id');
    $login = ['id' => $id, 'encryptedUsername' => [$cipher], 'encryptedPassword' => [$cipher]];
    $this->postJson($url, ['class_name' => '3B', 'login' => $login])->assertForbidden();
    $this->postJson($url, ['class_name' => '3A', 'login' => ['id' => $id]])->assertUnprocessable();
    $this->postJson($url, ['class_name' => '3A', 'login' => $login])->assertOk()->assertJsonPath('found', 0);
    $retry = $this->postJson($url, ['class_name' => '3A', 'login' => $login])->assertOk()->assertDontSee('Test-Private-Key');
    expect($retry->json('login.id'))->not->toBe($id);
});

it('rechecks the inbox from a selected earlier date without changing the last completed check', function () {
    [$head, , , $student] = webUntisFixture();
    WebUntisAbsence::query()->create([
        'school_id' => $head->school_id, 'schoolyear_id' => $head->schoolyear_id, 'class_name' => '3A',
        'student_code' => $student->student_code, 'student_name' => 'Ava Beispiel',
        'absence_date' => '2026-12-20', 'status' => 'open', 'request_id' => (string) Str::uuid(),
    ]);
    $inbox = app(WebUntisInbox::class);
    $school = config('services.webuntis.schools.cdgym');
    $message = [
        'id' => '1', 'sent_at' => '2026-12-20T08:00:00+01:00', 'subject' => 'Testmeldung',
        'sender' => 'Ava Beispiel', 'content' => 'Text der Testmeldung',
    ];
    $inbox->record($head, $school, ['checked_at' => '2026-12-22T12:00:00+01:00', 'items' => [$message]]);
    $inbox->recheckFrom($head, $school, CarbonImmutable::parse('2026-12-20 00:00:00', 'Europe/Vienna'));

    expect($inbox->latest($head, $school))
        ->toMatchArray(['checked_at' => '2026-12-22T11:00:00.000000Z', 'next_since' => '2026-12-19T23:00:00.000000Z']);
    $inbox->record($head, $school, ['checked_at' => '2027-01-05T12:10:00+01:00', 'items' => [$message]]);
    $latest = $inbox->latest($head, $school);
    expect($latest['next_since'])->toBeNull()
        ->and($latest['messages'][0]['subject'] ?? null)->toBe('Testmeldung')
        ->and(AbsenceCorrespondence::query()->count())->toBe(1);
});
