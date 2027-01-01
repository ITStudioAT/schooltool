<?php

use App\Models\Import116;
use App\Models\School;
use App\Models\Schoolyear;
use App\Models\TeachingClassHead;
use App\Models\TeachingCourse;
use App\Models\User;
use App\Models\WebUntisAbsence;
use App\Models\WebUntisInboxCheck;
use App\Services\WebUntisInbox;
use App\Services\WebUntisStoffService;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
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
    $this->get('/admin/verwaltung?panel=outlook')->assertForbidden();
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
    config(['app.url' => 'http://localhost:8000']);
    $this->actingAs($head, 'web')->withServerVariables(['REMOTE_ADDR' => '127.0.0.1', 'SERVER_ADDR' => '127.0.0.1']);
    $url = 'http://localhost:8000/admin/verwaltung/webuntis/fehlzeiten';
    $header = "\xEF\xBB\xBF"."Langname\tVorname\tID\tKlasse\tBeginndatum\tBeginnzeit\tEnddatum\tEndzeit\tStatus\r\n";
    $row = "Beispiel\tAva\t42\t3A\t1.12.2026\t09:00\t2.12.2026\t08:00\t\r\n";
    $unmatched = "Muster\tUnbekannt\t43\t3A\t1.12.2026\t09:00\t1.12.2026\t10:00\t[offen]\r\n";
    $closed = "Beispiel\tAva\t42\t3A\t5.12.2026\t09:00\t5.12.2026\t10:00\tEntschuldigt\r\n";
    $this->mock(WebUntisStoffService::class)
        ->shouldReceive('readAbsences')->times(4)
        ->withArgs(fn (User $actor, string $school, array $scope): bool => $actor->is($head)
            && $school === config('services.webuntis.schools.cdgym')
            && $scope === ['className' => '3A', 'from' => '2026-09-01', 'until' => '2027-08-31'])
        ->andReturn(
            ['ok' => true, 'csv' => $header.$row.$row.$closed],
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

it('lists new WebUntis messages relative to the last successful inbox check', function () {
    [$head, , $other] = webUntisFixture();
    $this->travelTo(now('Europe/Vienna')->setDate(2027, 1, 5));
    config(['app.url' => 'http://localhost:8000']);
    $this->actingAs($head, 'web')->withServerVariables(['REMOTE_ADDR' => '127.0.0.1', 'SERVER_ADDR' => '127.0.0.1']);
    $overview = 'http://localhost:8000/admin/verwaltung/webuntis';
    $url = $overview.'/fehlzeiten/importieren';
    $csv = "Langname\tVorname\tKlasse\tBeginndatum\tBeginnzeit\tEnddatum\tEndzeit\tStatus\n";
    $message = fn (string $id, string $sentAt): array => [
        'id' => $id, 'sent_at' => $sentAt, 'subject' => 'Fiktiver Betreff '.$id, 'sender' => 'Testkontakt',
    ];
    $report = fn (?array $inbox): array => ['ok' => true, 'csv' => $csv, 'inbox' => $inbox];
    $old = $message('1', '2026-12-01T10:00:00+01:00');
    $first = $message('2', '2027-01-04T15:00:00+01:00');
    $second = $message('3', '2027-01-05T12:05:00+01:00');
    $this->mock(WebUntisStoffService::class)->shouldReceive('readAbsences')->times(4)->andReturn(
        $report(['checked_at' => '2027-01-05T12:00:00+01:00', 'items' => [$old, $first]]),
        $report(null),
        $report(['checked_at' => '2027-01-05T12:10:00+01:00', 'items' => [$old, $first, $second]]),
        $report(['checked_at' => '2027-01-05T12:15:00+01:00', 'items' => [$old, $first, $second]]),
    );

    $this->postJson($url, ['class_name' => '3A'])->assertOk()->assertJsonPath('inbox_checked', true);
    $this->getJson($overview)->assertOk()->assertJsonCount(1, 'inbox.messages')
        ->assertJsonPath('inbox.messages.0.id', '2');
    expect(WebUntisInboxCheck::query()->sole()->getRawOriginal('snapshot'))->not->toContain('Fiktiver Betreff');

    $this->postJson($url, ['class_name' => '3A'])->assertOk()->assertJsonPath('inbox_checked', false);
    $this->getJson($overview)->assertOk()->assertJsonPath('inbox.checked_at', '2027-01-05T11:00:00.000000Z');

    $this->postJson($url, ['class_name' => '3A'])->assertOk()->assertJsonPath('inbox_checked', true);
    $this->getJson($overview)->assertOk()->assertJsonCount(1, 'inbox.messages')
        ->assertJsonPath('inbox.messages.0.id', '3')
        ->assertJsonPath('inbox.since', '2027-01-05T11:00:00.000000Z');
    $this->getJson($overview.'?class_name=3B')->assertOk()->assertJsonPath('inbox', null);

    $this->postJson($url, ['class_name' => '3A'])->assertOk()->assertJsonPath('inbox_checked', true);
    $this->getJson($overview)->assertOk()->assertJsonPath('inbox.messages', []);

    TeachingClassHead::create(['school_id' => $other->school_id, 'schoolyear_id' => $other->schoolyear_id,
        'user_id' => $other->id, 'class_name' => '3A']);
    app('auth')->forgetGuards();
    $this->actingAs($other, 'web');
    $this->getJson($overview)->assertOk()->assertJsonPath('inbox', null);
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
    [$head] = webUntisFixture();
    $inbox = app(WebUntisInbox::class);
    $school = config('services.webuntis.schools.cdgym');
    $message = ['id' => '1', 'sent_at' => '2026-12-20T08:00:00+01:00', 'subject' => 'Testmeldung', 'sender' => 'Testkontakt'];
    $inbox->record($head, $school, ['checked_at' => '2026-12-22T12:00:00+01:00', 'items' => [$message]]);
    $inbox->recheckFrom($head, $school, CarbonImmutable::parse('2026-12-20 00:00:00', 'Europe/Vienna'));

    expect($inbox->latest($head, $school))
        ->toMatchArray(['checked_at' => '2026-12-22T11:00:00.000000Z', 'next_since' => '2026-12-19T23:00:00.000000Z']);
    $inbox->record($head, $school, ['checked_at' => '2027-01-05T12:10:00+01:00', 'items' => [$message]]);
    $latest = $inbox->latest($head, $school);
    expect($latest['next_since'])->toBeNull()
        ->and($latest['messages'][0]['subject'] ?? null)->toBe('Testmeldung');
});
