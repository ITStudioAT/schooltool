<?php

use App\Models\NumberSystemGameGuest;
use App\Models\NumberSystemGameRun;
use App\Models\NumberSystemGameSession;
use App\Models\School;
use App\Models\SchoolTool;
use App\Models\Schoolyear;
use App\Models\TeachingCourse;
use App\Models\TeachingCourseDate;
use App\Models\TeachingCourseStudent;
use App\Models\TeachingCourseStudentEntry;
use App\Models\User;
use App\Services\NumberSystems\NumberSystemEngine;
use App\Services\NumberSystems\NumberSystemGameResults;
use App\Services\NumberSystems\NumberSystemGameService;
use App\Services\NumberSystems\NumberSystemInvitation;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\URL;
use Spatie\LaravelPdf\Facades\Pdf;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

require_once dirname(__DIR__).'/Support/MultipleChoiceTestDatabase.php';
requireMultipleChoiceTestDatabase();

uses(RefreshDatabase::class);

test('new course rounds retain their selected lesson without changing existing rounds', function () {
    $date = TeachingCourseDate::create(['teaching_course_id' => $this->course->id, 'date' => '2026-11-02', 'hours' => [3]]);
    $before = $this->session->fresh()->getAttributes();
    $data = ['title' => 'Terminrunde', 'course_id' => $this->course->id, 'course_date_id' => $date->id, 'planned_minutes' => 40, 'difficulty' => 2, 'mode' => 'solo'];
    $response = nsGameAs($this, $this->teacher)->postJson('/api/admin/number-systems/sessions', $data)
        ->assertCreated()->assertJsonPath('session.teaching_course_date_id', $date->id)->assertJsonPath('session.started_at', null);
    $this->assertDatabaseHas('number_system_game_sessions', ['id' => $response->json('session.id'), 'teaching_course_date_id' => $date->id, 'teaching_course_id' => $this->course->id]);
    expect($this->session->fresh()->getAttributes())->toBe($before);
    $foreign = TeachingCourseDate::create(['teaching_course_id' => TeachingCourse::factory()->create()->id, 'date' => '2026-11-02', 'hours' => [3]]);
    $this->postJson('/api/admin/number-systems/sessions', [...$data, 'course_date_id' => $foreign->id])->assertNotFound();
    $this->postJson('/api/admin/number-systems/sessions', [...$data, 'audience' => 'external'])->assertUnprocessable();
});

beforeEach(function () {
    config(['app.key' => 'base64:'.base64_encode(str_repeat('n', 32))]);
    foreach (['teacher', 'student', 'user', 'parent'] as $role) {
        Role::findOrCreate($role, 'web');
    }
    $this->school = School::factory()->create();
    $this->year = Schoolyear::factory()->create(['school_id' => $this->school->id]);
    SchoolTool::factory()->create(['school_id' => $this->school->id, 'teaching_visible_admin' => true, 'teaching_visible_user' => true]);
    grantSchoolToolLicenceForTests($this->school, 'Lehrertool');
    $this->teacher = User::factory()->create(['school_id' => $this->school->id, 'schoolyear_id' => $this->year->id, 'is_active' => true]);
    $this->teacher->assignRole('teacher');
    $this->course = TeachingCourse::factory()->create(['school_id' => $this->school->id, 'schoolyear_id' => $this->year->id, 'user_id' => $this->teacher->id]);
    $this->students = collect(range(0, 4))->map(function () {
        $student = User::factory()->create(['school_id' => $this->school->id, 'schoolyear_id' => $this->year->id, 'is_active' => true]);
        $student->assignRole('student');
        $this->course->teachingCourseStudents()->create(['user_id' => $student->id, 'import116_id' => null, 'canceled_at' => null]);

        return $student;
    });
    $this->engine = new NumberSystemEngine;
    $this->session = NumberSystemGameSession::factory()->create(['teaching_course_id' => $this->course->id, 'school_id' => $this->school->id, 'teacher_id' => $this->teacher->id]);
});

test('teachers rename rounds in every status without changing progress or settings', function (string $status) {
    $this->session->update(['status' => $status]);
    $run = NumberSystemGameRun::factory()->create(['session_id' => $this->session->id]);
    $before = $this->session->fresh()->getAttributes();
    $progress = $run->fresh()->getAttributes();

    nsGameAs($this, $this->teacher)->patchJson('/api/admin/number-systems/sessions/'.$this->session->id, [
        'title' => ' Neues Abenteuer – 3B ', 'status' => 'waiting', 'teaching_course_id' => null,
    ])->assertOk()->assertJsonPath('title', 'Neues Abenteuer – 3B');

    expect($this->session->fresh()->getAttributes())->toMatchArray([...$before, 'title' => 'Neues Abenteuer – 3B', 'updated_at' => $this->session->fresh()->getRawOriginal('updated_at')]);
    expect($run->fresh()->getAttributes())->toBe($progress);
})->with(['waiting', 'running', 'paused', 'ended']);

test('round renaming rejects invalid titles without saving', function (mixed $title) {
    $before = $this->session->fresh()->getAttributes();
    nsGameAs($this, $this->teacher)->patchJson('/api/admin/number-systems/sessions/'.$this->session->id, ['title' => $title])
        ->assertUnprocessable()->assertJsonValidationErrors('title');
    expect($this->session->fresh()->getAttributes())->toBe($before);
})->with(['empty' => [''], 'whitespace' => ['   '], 'too long' => [str_repeat('a', 121)], 'wrong type' => [[]]]);

test('round renaming rejects guests students other teachers and other schools', function () {
    $url = '/api/admin/number-systems/sessions/'.$this->session->id;
    $title = $this->session->title;
    $this->patchJson($url, ['title' => 'Fremder Titel'])->assertUnauthorized();
    nsGameAs($this, $this->students[0])->patchJson($url, ['title' => 'Fremder Titel'])->assertForbidden();
    $other = User::factory()->create(['school_id' => $this->school->id, 'schoolyear_id' => $this->year->id, 'is_active' => true]);
    $other->assignRole('teacher');
    nsGameAs($this, $other)->patchJson($url, ['title' => 'Fremder Titel'])->assertNotFound();
    $this->session->update(['school_id' => School::factory()->create()->id]);
    nsGameAs($this, $this->teacher)->patchJson($url, ['title' => 'Fremder Titel'])->assertNotFound();
    expect($this->session->fresh()->title)->toBe($title);
});

test('round overview and monitor include the course even outside the selected schoolyear', function () {
    $this->course->update(['title' => 'DGB 3B Gruppe 2']);
    $this->teacher->update(['schoolyear_id' => Schoolyear::factory()->create(['school_id' => $this->school->id])->id]);
    $response = nsGameAs($this, $this->teacher)->getJson('/api/admin/number-systems')->assertOk();
    $response->assertJsonCount(0, 'courses')->assertJsonPath('sessions.0.course.title', 'DGB 3B Gruppe 2');
    nsGameAs($this, $this->teacher)->getJson('/api/admin/number-systems/sessions/'.$this->session->id)
        ->assertOk()->assertJsonPath('session.course.title', 'DGB 3B Gruppe 2');
});

test('course game listings return only the selected owned course with actual dates', function () {
    $otherCourse = TeachingCourse::factory()->create(['school_id' => $this->school->id, 'schoolyear_id' => $this->year->id, 'user_id' => $this->teacher->id]);
    NumberSystemGameSession::factory()->create(['school_id' => $this->school->id, 'teacher_id' => $this->teacher->id, 'teaching_course_id' => $otherCourse->id]);
    $this->session->update(['started_at' => '2026-11-01 09:00:00', 'ended_at' => '2026-11-01 09:40:00', 'status' => 'ended']);
    $response = nsGameAs($this, $this->teacher)->getJson('/api/admin/number-systems?course_id='.$this->course->id)
        ->assertOk()->assertJsonCount(1, 'sessions')->assertJsonPath('sessions.0.id', $this->session->id);
    expect($response->json('sessions.0.started_at'))->not->toBeNull();
    expect($response->json('sessions.0.ended_at'))->not->toBeNull();
});

test('course game listings reject another teachers course another school and invalid course IDs', function () {
    $otherCourse = TeachingCourse::factory()->create(['school_id' => $this->school->id]);
    nsGameAs($this, $this->teacher)->getJson('/api/admin/number-systems?course_id='.$otherCourse->id)->assertNotFound();
    $otherCourse->update(['user_id' => $this->teacher->id, 'school_id' => School::factory()->create()->id]);
    nsGameAs($this, $this->teacher)->getJson('/api/admin/number-systems?course_id='.$otherCourse->id)->assertNotFound();
    nsGameAs($this, $this->teacher)->getJson('/api/admin/number-systems?course_id=invalid')->assertUnprocessable();
});

test('teachers download a real private PDF of an empty round without changing the round', function () {
    config(['laravel-pdf.driver' => 'dompdf']);
    $before = $this->session->fresh()->getAttributes();
    $response = nsGameAs($this, $this->teacher)->get('/api/admin/number-systems/sessions/'.$this->session->id.'/results/pdf')
        ->assertOk()->assertHeader('Content-Type', 'application/pdf')
        ->assertDownload('Signal_Null_Auswertung_'.$this->session->id.'.pdf');

    expect($response->getContent())->toStartWith('%PDF-');
    expect($response->headers->get('Cache-Control'))->toContain('private')->toContain('no-store');
    expect($this->session->fresh()->getAttributes())->toBe($before);
    expect(NumberSystemGameRun::query()->count())->toBe(0);
});

test('PDF snapshots preserve personal progress helpers and the configured final ranking', function (string $status, string $timer) {
    Pdf::fake();
    $this->freezeTime();
    $this->session->update(['audience' => 'mixed', 'mode' => 'teams', 'timer_mode' => $timer, 'ranking_enabled' => true]);
    $games = app(NumberSystemGameService::class);
    $run = $games->join($this->students[0], $this->session->join_code, 'Team <script>Grün</script>', null);
    $games->join($this->students[1], $this->session->join_code, null, $run->team_code);
    $this->postJson('/api/number-systems/join', ['code' => $this->session->join_code, 'display_name' => 'Gast Černý', 'team_code' => $run->team_code])->assertOk();
    $run->update(['history' => [['hints' => 1], ['hints' => 0]], 'position' => 2]);
    $this->session->update(['status' => $status, 'active_seconds' => 123]);
    $before = $run->fresh()->getAttributes();
    $expectedRanking = app(NumberSystemGameResults::class)->ranking($this->session, showParticipantNames: true);

    nsGameAs($this, $this->teacher)->get('/api/admin/number-systems/sessions/'.$this->session->id.'/results/pdf')->assertOk();

    Pdf::assertRespondedWithPdf(function ($pdf) use ($status, $timer, $expectedRanking): bool {
        $report = $pdf->viewData['report'];
        expect($report['runs'][0])->toMatchArray(['solved' => 2, 'with_help' => 1, 'completed' => false]);
        expect($report['runs'][0]['members'])->toContain('Gast Černý')
            ->toContain($this->students[0]->first_name.' '.$this->students[0]->last_name)
            ->toContain($this->students[1]->first_name.' '.$this->students[1]->last_name);
        expect($report['ranking'])->toBe($expectedRanking);
        $html = $pdf->getHtml();
        expect($html)->toContain('Gast Černý')->toContain('Team &lt;script&gt;Grün&lt;/script&gt;')
            ->toContain($status === 'ended' ? 'Abschlussauswertung' : 'Zwischenstand')
            ->not->toContain('<script>')->not->toContain($this->session->join_code)->not->toContain($this->students[0]->email);
        expect(str_contains($html, '<th>Aktive Zeit</th>'))->toBe($timer !== 'none');
        expect(str_contains($html, '>Rang</th>'))->toBe($status === 'ended');

        return $pdf->isDownload();
    });
    expect($run->fresh()->getAttributes())->toBe($before);
})->with([['running', 'elapsed'], ['ended', 'none']]);

test('game PDF exports reject students other teachers and other schools', function () {
    $url = '/api/admin/number-systems/sessions/'.$this->session->id.'/results/pdf';
    $this->getJson($url)->assertUnauthorized();
    nsGameAs($this, $this->students[0])->getJson($url)->assertForbidden();
    $other = User::factory()->create(['school_id' => $this->school->id, 'schoolyear_id' => $this->year->id, 'is_active' => true]);
    $other->assignRole('teacher');
    nsGameAs($this, $other)->getJson($url)->assertNotFound();
    $this->session->update(['school_id' => School::factory()->create()->id]);
    nsGameAs($this, $this->teacher)->getJson($url)->assertNotFound();
    $this->getJson('/api/admin/number-systems/sessions/99999999/results/pdf')->assertNotFound();
});

function nsGameDraft(array $mission): array
{
    $engine = new NumberSystemEngine;
    $draft = [];
    foreach ($mission['solution'] as $key => $spec) {
        $draft[$key] = match ($spec['type']) {
            'number' => $engine->notation($spec['value'], $spec['base'], $spec['width'] ?? null),
            'bytes' => implode(' ', array_map(fn (int $value): string => str_replace(' (dual)', '', $engine->notation($value, $spec['base'], $spec['base'] === 2 ? 8 : 2)), $spec['value'])),
            default => $spec['value'],
        };
    }

    return $draft;
}

test('teachers can choose course mixed or external participation and external rounds need no course', function () {
    nsGameAs($this, $this->teacher);
    $data = ['title' => 'Offene Runde', 'planned_minutes' => 30, 'difficulty' => 1, 'mode' => 'solo'];
    $response = $this->postJson('/api/admin/number-systems/sessions', [...$data, 'audience' => 'external', 'course_id' => $this->course->id])
        ->assertCreated()->assertJsonPath('session.audience', 'external')->assertJsonPath('session.teaching_course_id', null);
    $this->assertDatabaseHas('number_system_game_sessions', ['id' => $response->json('session.id'), 'audience' => 'external', 'teaching_course_id' => null]);
    $this->postJson('/api/admin/number-systems/sessions', [...$data, 'audience' => 'mixed'])->assertUnprocessable()->assertJsonValidationErrors('course_id');
    $this->postJson('/api/admin/number-systems/sessions', [...$data, 'audience' => 'mixed', 'course_id' => $this->course->id])->assertCreated()->assertJsonPath('session.audience', 'mixed');
    $this->postJson('/api/admin/number-systems/sessions', [...$data, 'audience' => 'unknown'])->assertUnprocessable();
    $otherCourse = TeachingCourse::factory()->create();
    $this->postJson('/api/admin/number-systems/sessions', [...$data, 'audience' => 'mixed', 'course_id' => $otherCourse->id])->assertNotFound();
});

test('guests join only explicitly open rounds without creating user accounts and resume their saved run', function () {
    $users = User::query()->count();
    $this->postJson('/api/number-systems/lookup', ['code' => $this->session->join_code])->assertUnauthorized();
    $this->session->update(['audience' => 'external', 'teaching_course_id' => null]);
    $this->postJson('/api/number-systems/lookup', ['code' => $this->session->join_code])->assertOk()->assertJsonPath('session.guest', true);
    $this->postJson('/api/number-systems/join', ['code' => $this->session->join_code])->assertUnprocessable();
    $run = $this->postJson('/api/number-systems/join', ['code' => $this->session->join_code, 'display_name' => ' Gast Eins '])->assertOk()->json('run');
    $this->assertDatabaseHas('number_system_game_guests', ['session_id' => $this->session->id, 'run_id' => $run['id'], 'first_name' => 'Gast Eins']);
    expect(User::query()->count())->toBe($users);
    $this->getJson('/api/number-systems')->assertOk()->assertJsonCount(1, 'runs');
    $this->getJson('/api/number-systems/runs/'.$run['id'])->assertOk()->assertJsonPath('run.members.0', 'Gast Eins');
    $this->postJson('/api/number-systems/join', ['code' => $this->session->join_code, 'display_name' => 'Gast Eins'])->assertOk()->assertJsonPath('run.id', $run['id']);
    expect(NumberSystemGameRun::query()->count())->toBe(1);
    $games = app(NumberSystemGameService::class);
    $games->control($this->session, 'start');
    $model = NumberSystemGameRun::findOrFail($run['id']);
    $this->postJson('/api/number-systems/runs/'.$run['id'], nsGameUpdate($model, 'answer', ['draft' => nsGameDraft($model->puzzles[0])]))->assertOk()->assertJsonPath('run.solved', true);
    $this->withSession(['number_systems' => ['guest_token' => str_repeat('x', 64)]])->getJson('/api/number-systems/runs/'.$run['id'])->assertNotFound();
    $this->postJson('/api/number-systems/runs/'.$run['id'].'/presence')->assertNotFound();
    $this->postJson('/api/number-systems/runs/'.$run['id'], nsGameUpdate($model, 'hint'))->assertNotFound();
    $this->getJson('/api/number-systems')->assertOk()->assertJsonCount(0, 'runs');
    nsGameAs($this, $this->students[0])->postJson('/api/number-systems/lookup', ['code' => $this->session->join_code])->assertNotFound();
    $this->postJson('/api/number-systems/join', ['code' => $this->session->join_code, 'display_name' => 'Umgehung'])->assertNotFound();
});

test('mixed teams include guests in capacity cooperative clues presence and teacher monitoring', function () {
    $this->session->update(['audience' => 'mixed', 'mode' => 'teams']);
    $games = app(NumberSystemGameService::class);
    $team = $games->join($this->students[0], $this->session->join_code, 'Gemischtes Team', null);
    $payload = ['code' => $this->session->join_code, 'display_name' => 'Gast', 'team_code' => $team->team_code];
    $guestRun = $this->postJson('/api/number-systems/join', $payload)->assertOk()->assertJsonPath('run.id', $team->id)->json('run');
    $guest = NumberSystemGameGuest::query()->sole();
    $this->postJson('/api/number-systems/runs/'.$team->id.'/presence')->assertOk()->assertJsonPath('recorded', true);
    $vault = collect($team->puzzles)->firstWhere('kind', 'vault');
    $team->update(['puzzles' => [$vault], 'draft' => []]);
    $games->control($this->session, 'start');
    $first = $games->state($team->fresh(), $this->students[0]);
    $second = $games->state($team->fresh(), $guest);
    expect(array_intersect($first['mission']['role_cards'], $second['mission']['role_cards']))->toBe([]);
    expect(count($first['mission']['role_cards']) + count($second['mission']['role_cards']))->toBe(4);
    $this->postJson('/api/number-systems/runs/'.$team->id, nsGameUpdate($team, 'answer', ['draft' => nsGameDraft($vault)]))->assertOk()->assertJsonPath('run.solved', true);
    $games->join($this->students[1], $this->session->join_code, null, $team->team_code);
    $games->join($this->students[2], $this->session->join_code, null, $team->team_code);
    $this->withSession(['number_systems' => ['guest_token' => str_repeat('z', 64)]])->postJson('/api/number-systems/join', $payload)->assertUnprocessable();
    expect(NumberSystemGameGuest::query()->count())->toBe(1);
    nsGameAs($this, $this->teacher)->getJson('/api/admin/number-systems/sessions/'.$this->session->id)->assertOk()
        ->assertJsonPath('runs.0.course_members', 3)->assertJsonPath('runs.0.external_members', 1);
    $games->control($this->session, 'end');
    $this->deleteJson('/api/admin/number-systems/sessions/'.$this->session->id, ['confirmation' => $this->session->title])->assertOk();
    $this->assertDatabaseMissing('number_system_game_guests', ['id' => $guest->id]);
});

test('external access still respects school module availability and ended rounds reject new guests', function () {
    $this->session->update(['audience' => 'external', 'teaching_course_id' => null]);
    SchoolTool::query()->where('school_id', $this->school->id)->update(['teaching_visible_user' => false]);
    $payload = ['code' => $this->session->join_code, 'display_name' => 'Besuch'];
    $this->postJson('/api/number-systems/lookup', $payload)->assertForbidden();
    $this->postJson('/api/number-systems/join', $payload)->assertForbidden();
    expect(NumberSystemGameGuest::query()->count())->toBe(0);
    SchoolTool::query()->where('school_id', $this->school->id)->update(['teaching_visible_user' => true]);
    app(NumberSystemGameService::class)->control($this->session, 'end');
    $this->postJson('/api/number-systems/join', $payload)->assertUnprocessable();
    expect(NumberSystemGameGuest::query()->count())->toBe(0);
});

function nsGameAs(TestCase $case, User $user): TestCase
{
    app('auth')->forgetGuards();

    return $case->actingAs($user, 'web');
}

function nsGameUpdate(NumberSystemGameRun $run, string $action, array $extra = []): array
{
    $run->refresh();

    return ['action' => $action, 'revision' => $run->revision, 'mission_id' => $run->puzzles[$run->position]['id'], ...$extra];
}

test('timing and ranking are independent opt ins and invalid timing options are rejected', function () {
    nsGameAs($this, $this->teacher);
    $data = ['title' => 'Zeitprobe', 'course_id' => $this->course->id, 'planned_minutes' => 40, 'difficulty' => 1, 'mode' => 'solo'];
    $this->postJson('/api/admin/number-systems/sessions', $data)->assertCreated()->assertJsonPath('session.timer_mode', 'none')->assertJsonPath('session.ranking_enabled', false);
    $this->postJson('/api/admin/number-systems/sessions', [...$data, 'timer_mode' => 'countdown'])->assertCreated()->assertJsonPath('session.countdown_seconds', 2400)->assertJsonPath('session.ranking_enabled', false);
    $this->postJson('/api/admin/number-systems/sessions', [...$data, 'ranking_enabled' => true])->assertCreated()->assertJsonPath('session.timer_mode', 'none')->assertJsonPath('session.ranking_enabled', true);
    $this->postJson('/api/admin/number-systems/sessions', [...$data, 'timer_mode' => 'invalid'])->assertUnprocessable();
    $this->postJson('/api/admin/number-systems/sessions', [...$data, 'timer_mode' => 'countdown', 'countdown_minutes' => 0])->assertUnprocessable();
});

test('server time survives pause reload overtime and completion with a shared team clock', function () {
    $games = app(NumberSystemGameService::class);
    $results = app(NumberSystemGameResults::class);
    $this->freezeTime();
    $this->session->update(['timer_mode' => 'countdown', 'countdown_seconds' => 60, 'mode' => 'teams']);
    $run = $games->join($this->students[0], $this->session->join_code, 'Gemeinsame Uhr', null);
    $games->join($this->students[1], $this->session->join_code, null, $run->team_code);
    $games->control($this->session, 'start');
    $this->travel(25)->seconds();
    $paused = $games->control($this->session, 'pause');
    $this->travel(120)->seconds();
    expect($results->clock($paused)['elapsed_seconds'])->toBe(25);
    $games->control($this->session, 'resume');
    $this->travel(40)->seconds();
    $a = $games->state($run->fresh(), $this->students[0]);
    $b = $games->state($run->fresh(), $this->students[1]);
    expect($a['clock'])->toBe($b['clock'])->and($a['clock']['elapsed_seconds'])->toBe(65)->and($a['clock']['expired'])->toBeTrue()->and($a['session']['status'])->toBe('running')->and($a['ranking'])->toBeNull();
    $mission = $run->puzzles[0];
    $run->update(['puzzles' => [$mission]]);
    $solved = $games->mutate($run, $this->students[0], 'answer', nsGameUpdate($run, 'answer', ['draft' => nsGameDraft($mission)]));
    expect($solved['solved'])->toBeTrue();
    $finished = $games->mutate($run, $this->students[0], 'advance', nsGameUpdate($run, 'advance'));
    $this->travel(15)->seconds();
    expect($finished['clock']['elapsed_seconds'])->toBe(65)->and($games->state($run->fresh(), $this->students[1])['clock']['elapsed_seconds'])->toBe(65)->and($finished['clock']['ticking'])->toBeFalse();
    $ended = $games->control($this->session, 'end');
    $this->travel(80)->seconds();
    expect($results->clock($ended)['elapsed_seconds'])->toBe(80);
});

test('final ranking is round scoped puts progress before speed and gives ties the same rank', function () {
    $games = app(NumberSystemGameService::class);
    $results = app(NumberSystemGameResults::class);
    $runs = $this->students->take(4)->map(fn ($student) => $games->join($student, $this->session->join_code, null, null));
    $this->session->update(['ranking_enabled' => true, 'timer_mode' => 'elapsed', 'status' => 'running']);
    expect($results->ranking($this->session)['entries'])->toBe([]);
    foreach ([0, 1] as $index) {
        $runs[$index]->update(['completed_at' => now(), 'finished_seconds' => 120, 'history' => [['hints' => $index]]]);
    }
    $runs[2]->update(['history' => [[], [], []], 'finished_seconds' => 1]);
    $runs[3]->update(['history' => [[]], 'finished_seconds' => 0]);
    $this->session->update(['status' => 'ended']);
    $ranking = $results->ranking($this->session, $runs[1]->id);
    expect(array_column($ranking['entries'], 'rank'))->toBe([1, 1, 3, 4])->and(array_column($ranking['entries'], 'id'))->toBe($runs->pluck('id')->all())->and($ranking['entries'][1]['own'])->toBeTrue()->and($ranking['entries'][0]['label'])->toBe('Spielweg 1');
    $this->session->update(['timer_mode' => 'none']);
    $runs[1]->update(['finished_seconds' => 900]);
    $ranking = $results->ranking($this->session);
    expect($ranking['entries'][0]['seconds'])->toBeNull()->and($ranking['entries'][1]['rank'])->toBe(1);
    $this->session->update(['ranking_enabled' => false]);
    expect($results->ranking($this->session))->toBeNull();
});

test('teacher final rankings identify course students and external guests by name', function () {
    $games = app(NumberSystemGameService::class);
    $this->students[0]->update(['first_name' => 'Anna', 'last_name' => 'Muster']);
    $run = $games->join($this->students[0], $this->session->join_code, null, null);
    $this->session->update(['audience' => 'mixed', 'ranking_enabled' => true]);
    $this->postJson('/api/number-systems/join', ['code' => $this->session->join_code, 'display_name' => 'Gast Černý'])->assertOk();
    $this->session->update(['status' => 'ended']);

    $response = nsGameAs($this, $this->teacher)->getJson('/api/admin/number-systems/sessions/'.$this->session->id)->assertOk();
    expect(array_column($response->json('ranking.entries'), 'label'))->toBe(['Anna Muster', 'Gast Černý']);
    expect(app(NumberSystemGameResults::class)->ranking($this->session, $run->id)['entries'][0]['label'])->toBe('Spielweg 1');
});

test('course monitor receives surname-first names without changing guest names or participant order', function () {
    $this->students[0]->update(['first_name' => 'Anna Maria', 'last_name' => 'von Muster']);
    $this->session->update(['audience' => 'mixed', 'mode' => 'teams']);
    $run = app(NumberSystemGameService::class)->join($this->students[0], $this->session->join_code, 'Team A', null);
    $this->postJson('/api/number-systems/join', [
        'code' => $this->session->join_code, 'display_name' => 'Gast Černý', 'team_code' => $run->team_code,
    ])->assertOk();

    $view = nsGameAs($this, $this->teacher)->getJson('/api/admin/number-systems/sessions/'.$this->session->id)
        ->assertOk()->json('runs.0');

    expect($view['members'])->toBe(['Gast Černý', 'Anna Maria von Muster']);
    expect(array_column($view['presence'], 'name'))->toBe($view['members']);
    expect($view['presence'][0])->not->toHaveKey('monitor_name');
    expect($view['presence'][1]['monitor_name'])->toBe('von Muster, Anna Maria');
});

test('connection signals identify each team member and recover without altering the saved run', function () {
    $this->freezeTime();
    $this->session->update(['mode' => 'teams']);
    $run = nsGameAs($this, $this->students[0])->postJson('/api/number-systems/join', ['code' => $this->session->join_code, 'team_name' => 'Kontaktprobe'])->assertOk()->json('run');
    nsGameAs($this, $this->students[1])->postJson('/api/number-systems/join', ['code' => $this->session->join_code, 'team_code' => $run['team_code']])->assertOk();
    $heartbeat = '/api/number-systems/runs/'.$run['id'].'/presence';
    $before = NumberSystemGameRun::findOrFail($run['id'])->getAttributes();
    $this->travel(46)->seconds();
    nsGameAs($this, $this->students[0])->postJson($heartbeat)->assertOk()->assertJsonPath('recorded', true);
    $view = nsGameAs($this, $this->teacher)->getJson('/api/admin/number-systems/sessions/'.$this->session->id)->assertOk()->json('runs.0.presence');
    expect(array_column($view, 'status'))->toBe(['connected', 'delayed']);
    $this->travel(45)->seconds();
    $view = $this->getJson('/api/admin/number-systems/sessions/'.$this->session->id)->assertOk()->json('runs.0.presence');
    expect(array_column($view, 'status'))->toBe(['connected', 'disconnected'])->and($view[1]['last_seen_at'])->not->toBeNull();
    nsGameAs($this, $this->students[1])->postJson($heartbeat)->assertOk();
    $view = nsGameAs($this, $this->teacher)->getJson('/api/admin/number-systems/sessions/'.$this->session->id)->assertOk()->json('runs.0.presence');
    expect(array_column($view, 'status'))->toBe(['connected', 'connected'])->and(NumberSystemGameRun::findOrFail($run['id'])->getAttributes())->toBe($before);
    $this->postJson($heartbeat)->assertUnauthorized();
    nsGameAs($this, $this->students[2])->postJson($heartbeat)->assertNotFound();
});

test('deleting an owned inactive round removes only its linked runs and memberships', function (string $status) {
    $games = app(NumberSystemGameService::class);
    $run = $games->join($this->students[0], $this->session->join_code, null, null);
    $other = NumberSystemGameSession::factory()->create(['teaching_course_id' => $this->course->id, 'school_id' => $this->school->id, 'teacher_id' => $this->teacher->id]);
    $otherRun = $games->join($this->students[0], $other->join_code, null, null);
    $this->session->update(['status' => $status]);
    nsGameAs($this, $this->teacher)->deleteJson('/api/admin/number-systems/sessions/'.$this->session->id, ['confirmation' => $this->session->title])->assertOk()->assertJsonPath('deleted', true);
    expect(NumberSystemGameSession::find($this->session->id))->toBeNull()->and(NumberSystemGameRun::find($run->id))->toBeNull();
    expect(DB::table('number_system_game_members')->where('session_id', $this->session->id)->exists())->toBeFalse();
    expect($other->fresh())->not->toBeNull()->and($otherRun->fresh())->not->toBeNull()->and($otherRun->members()->count())->toBe(1);
    $this->getJson('/api/admin/number-systems/sessions/'.$this->session->id)->assertNotFound();
    nsGameAs($this, $this->students[0])->getJson('/api/number-systems/runs/'.$otherRun->id)->assertOk();
})->with(['waiting', 'ended']);

test('round deletion requires ownership exact confirmation and an inactive status', function () {
    $path = '/api/admin/number-systems/sessions/'.$this->session->id;
    $data = ['confirmation' => $this->session->title];
    nsGameAs($this, $this->students[0])->deleteJson($path, $data)->assertForbidden();
    $otherTeacher = User::factory()->create(['school_id' => $this->school->id, 'is_active' => true]);
    $otherTeacher->assignRole('teacher');
    nsGameAs($this, $otherTeacher)->deleteJson($path, $data)->assertNotFound();
    nsGameAs($this, $this->teacher)->deleteJson($path, ['confirmation' => 'Andere Runde'])->assertUnprocessable();
    foreach (['running', 'paused'] as $status) {
        $this->session->update(['status' => $status]);
        $this->deleteJson($path, $data)->assertConflict();
        expect($this->session->fresh()->status)->toBe($status);
    }
});

test('game administration and participation require the matching existing role', function () {
    $this->getJson('/api/admin/number-systems')->assertUnauthorized();
    $this->getJson('/api/number-systems')->assertOk()->assertJsonPath('guest', true)->assertJsonCount(0, 'runs');
    nsGameAs($this, $this->students[0])->getJson('/api/admin/number-systems')->assertForbidden();
    nsGameAs($this, $this->teacher)->getJson('/api/number-systems')->assertUnauthorized();
    $parent = User::factory()->create(['school_id' => $this->school->id, 'is_active' => true]);
    $parent->assignRole('parent');
    nsGameAs($this, $parent)->getJson('/api/number-systems')->assertUnauthorized();
});

test('untouched zero switches and empty weight selections are valid saved answers', function (string $widget) {
    $found = null;
    foreach (range(1, 5000) as $seed) {
        $mission = $this->engine->mission((string) $seed, $this->students[0]->id, 0, 30, 1);
        foreach ($mission['fields'] as $field) {
            if ($field['widget'] === $widget && ($mission['solution'][$field['name']]['value'] ?? null) === ($widget === 'weights' ? [] : 0) && ! isset($field['initial'])) {
                $found = [(string) $seed, $field['name']];
                break 2;
            }
        }
    }
    expect($found)->not->toBeNull();
    $this->session->update(['seed' => $found[0], 'planned_minutes' => 30, 'difficulty' => 1, 'status' => 'running']);
    $joined = nsGameAs($this, $this->students[0])->postJson('/api/number-systems/join', ['code' => $this->session->join_code])->assertOk()->json('run');
    expect($joined['draft'][$found[1]])->toBe($widget === 'weights' ? [] : '00000000');
    $run = NumberSystemGameRun::findOrFail($joined['id']);
    $draft = nsGameDraft($run->puzzles[0]);
    $draft[$found[1]] = $joined['draft'][$found[1]];
    if ($widget === 'weights') {
        $invalid = array_replace($draft, [$found[1] => ['10000']]);
        $this->postJson('/api/number-systems/runs/'.$run->id, nsGameUpdate($run, 'draft', ['draft' => $invalid]))->assertUnprocessable();
        expect($run->fresh()->draft[$found[1]])->toBe([]);
    }
    $this->postJson('/api/number-systems/runs/'.$run->id, nsGameUpdate($run, 'answer', ['draft' => $draft]))->assertOk()->assertJsonPath('run.solved', true);
})->with(['bits', 'weights']);

test('teachers create fresh bounded adventures without trusting student or foreign ownership fields', function () {
    $payload = ['title' => 'Signal', 'course_id' => $this->course->id, 'planned_minutes' => 40, 'difficulty' => 3, 'mode' => 'teams', 'teacher_id' => $this->students[0]->id];
    $first = nsGameAs($this, $this->teacher)->postJson('/api/admin/number-systems/sessions', $payload)->assertCreated()->json('session');
    $second = $this->postJson('/api/admin/number-systems/sessions', $payload)->assertCreated()->json('session');
    expect($first)->not->toHaveKey('seed');
    expect($first['teacher_id'])->toBe($this->teacher->id);
    expect($first['join_code'])->not->toBe($second['join_code']);
    expect(NumberSystemGameSession::find($first['id'])->seed)->not->toBe(NumberSystemGameSession::find($second['id'])->seed);
    $this->postJson('/api/admin/number-systems/sessions', [...$payload, 'planned_minutes' => 150])->assertUnprocessable();
    $this->postJson('/api/admin/number-systems/sessions', [...$payload, 'difficulty' => 4])->assertUnprocessable();
    $foreign = TeachingCourse::factory()->create();
    $this->postJson('/api/admin/number-systems/sessions', [...$payload, 'course_id' => $foreign->id])->assertNotFound();
});

test('join is idempotent course bound and does not expose future puzzles or solutions', function () {
    nsGameAs($this, $this->students[0])->postJson('/api/number-systems/lookup', ['code' => strtolower($this->session->join_code)])
        ->assertOk()->assertJsonPath('session.title', $this->session->title)->assertJsonMissingPath('session.seed');
    expect(NumberSystemGameRun::query()->count())->toBe(0);
    $first = nsGameAs($this, $this->students[0])->postJson('/api/number-systems/join', ['code' => $this->session->join_code])->assertOk();
    $again = $this->postJson('/api/number-systems/join', ['code' => $this->session->join_code])->assertOk();
    expect($first->json('run.id'))->toBe($again->json('run.id'));
    $first->assertJsonPath('run.mission', null);
    expect($first->json('run'))->not->toHaveKeys(['puzzles', 'seed', 'solution']);
    $outsider = User::factory()->create(['school_id' => $this->school->id, 'is_active' => true]);
    $outsider->assignRole('student');
    nsGameAs($this, $outsider)->postJson('/api/number-systems/join', ['code' => $this->session->join_code])->assertNotFound();
    $this->postJson('/api/number-systems/lookup', ['code' => $this->session->join_code])->assertNotFound();
    $this->getJson('/api/number-systems/runs/'.$first->json('run.id'))->assertNotFound();
});

test('round and private team invitations use the named local route and remain behind existing ownership boundaries', function () {
    $teacherView = nsGameAs($this, $this->teacher)->getJson('/api/admin/number-systems/sessions/'.$this->session->id)->assertOk();
    $invitation = $teacherView->json('invitation');
    expect($invitation['url'])->toBe(route('number-systems.entry', ['code' => $this->session->join_code]));
    expect($invitation['local_only'])->toBeTrue();
    expect(base64_decode(substr($invitation['qr_data_url'], strlen('data:image/svg+xml;base64,')), true))->toContain('<svg', 'width="512"', 'height="512"');
    expect($invitation['url'])->not->toContain('team_code');
    $this->session->update(['mode' => 'teams']);
    $joined = nsGameAs($this, $this->students[0])->postJson('/api/number-systems/join', ['code' => $this->session->join_code, 'team_name' => 'QR-Team'])->assertOk()->json('run');
    parse_str((string) parse_url($joined['invitation']['url'], PHP_URL_QUERY), $codes);
    expect($codes)->toBe(['code' => $this->session->join_code, 'team_code' => $joined['team_code']]);
    nsGameAs($this, $this->students[1])->getJson('/api/number-systems/runs/'.$joined['id'])->assertNotFound();
    $partner = $this->postJson('/api/number-systems/join', $codes)->assertOk()->json('run');
    expect($partner['id'])->toBe($joined['id'])->and($partner['invitation']['url'])->toBe($joined['invitation']['url']);
    $this->postJson('/api/number-systems/join', ['code' => $this->session->join_code, 'team_code' => '00000000'])->assertNotFound();
    nsGameAs($this, $this->students[2])->postJson('/api/number-systems/join', ['code' => $this->session->join_code, 'team_code' => '00000000'])->assertNotFound();
    $otherSession = NumberSystemGameSession::factory()->create(['mode' => 'teams', 'teaching_course_id' => $this->course->id, 'school_id' => $this->school->id, 'teacher_id' => $this->teacher->id]);
    $otherTeam = $this->postJson('/api/number-systems/join', ['code' => $otherSession->join_code, 'team_name' => 'Anderes Team'])->assertOk()->json('run');
    $otherInSameRound = $this->postJson('/api/number-systems/join', ['code' => $this->session->join_code, 'team_name' => 'Zweites Team'])->assertOk()->json('run');
    $before = [NumberSystemGameRun::query()->count(), DB::table('number_system_game_members')->count()];
    nsGameAs($this, $this->students[0])->postJson('/api/number-systems/join', ['code' => $this->session->join_code, 'team_code' => $otherTeam['team_code']])->assertNotFound();
    $this->postJson('/api/number-systems/join', ['code' => $this->session->join_code, 'team_code' => $otherInSameRound['team_code']])->assertConflict();
    nsGameAs($this, $this->students[3])->postJson('/api/number-systems/join', ['code' => $this->session->join_code, 'team_code' => $otherTeam['team_code']])->assertNotFound();
    $soloSession = NumberSystemGameSession::factory()->create(['teaching_course_id' => $this->course->id, 'school_id' => $this->school->id, 'teacher_id' => $this->teacher->id]);
    $this->postJson('/api/number-systems/join', ['code' => $soloSession->join_code, 'team_code' => $otherTeam['team_code']])->assertUnprocessable();
    $outsider = User::factory()->create(['school_id' => $this->school->id, 'is_active' => true]);
    $outsider->assignRole('student');
    nsGameAs($this, $outsider)->postJson('/api/number-systems/join', $codes)->assertNotFound();
    nsGameAs($this, $this->teacher)->postJson('/api/number-systems/join', $codes)->assertUnauthorized();
    expect([NumberSystemGameRun::query()->count(), DB::table('number_system_game_members')->count()])->toBe($before);
    nsGameAs($this, $this->students[2]);
    $this->getJson('/api/admin/number-systems/sessions/'.$this->session->id)->assertForbidden();
    $this->session->update(['status' => 'ended']);
    nsGameAs($this, $this->students[0])->getJson('/api/number-systems/runs/'.$joined['id'])->assertOk()->assertJsonPath('run.invitation', null);
});

test('invitation URLs preserve the configured origin and warn for every loopback form', function (string $origin, bool $localOnly) {
    URL::forceRootUrl($origin);
    URL::forceScheme(str_starts_with($origin, 'https:') ? 'https' : 'http');
    try {
        $invite = app(NumberSystemInvitation::class)->make('ABCDEF1234', '1234ABCD');
        expect($invite['url'])->toBe($origin.'/student/games/number-systems?code=ABCDEF1234&team_code=1234ABCD')
            ->and($invite['local_only'])->toBe($localOnly);
    } finally {
        URL::forceRootUrl(null);
        URL::forceScheme(null);
    }
})->with([['http://localhost:8000', true], ['http://127.0.0.1:8000', true], ['http://[::1]:8000', true], ['https://schooltool.example.test', false]]);

test('stored mission snapshots and drafts survive reload independently of the generator seed', function () {
    $this->session->update(['status' => 'running']);
    $joined = nsGameAs($this, $this->students[0])->postJson('/api/number-systems/join', ['code' => $this->session->join_code])->assertOk()->json('run');
    $run = NumberSystemGameRun::find($joined['id']);
    $mission = $joined['mission'];
    $this->postJson('/api/number-systems/runs/'.$run->id, nsGameUpdate($run, 'draft', ['draft' => ['answer' => '00001010', 'position' => 29]]))->assertOk();
    $this->session->update(['seed' => str_repeat('f', 64)]);
    $this->getJson('/api/number-systems/runs/'.$run->id)->assertOk()->assertJsonPath('run.draft.answer', '00001010')
        ->assertJsonPath('run.mission', $mission)->assertJsonMissingPath('run.mission.solution')->assertJsonMissingPath('run.mission.hints');
    expect($run->fresh()->position)->toBe(0);
    expect($run->fresh()->draft)->not->toHaveKey('position');
});

test('pause blocks progression while preserving drafts and soft planned time never discards work', function () {
    $joined = nsGameAs($this, $this->students[0])->postJson('/api/number-systems/join', ['code' => $this->session->join_code])->assertOk()->json('run');
    $run = NumberSystemGameRun::find($joined['id']);
    $this->postJson('/api/number-systems/runs/'.$run->id, nsGameUpdate($run, 'answer', ['draft' => []]))->assertUnprocessable();
    nsGameAs($this, $this->teacher)->postJson('/api/admin/number-systems/sessions/'.$this->session->id.'/control', ['action' => 'start'])->assertOk();
    $this->postJson('/api/admin/number-systems/sessions/'.$this->session->id.'/control', ['action' => 'pause'])->assertOk();
    nsGameAs($this, $this->students[0])->postJson('/api/number-systems/runs/'.$run->id, nsGameUpdate($run, 'draft', ['draft' => ['answer' => '10']]))->assertOk();
    $this->postJson('/api/number-systems/runs/'.$run->id, nsGameUpdate($run, 'hint'))->assertUnprocessable();
    nsGameAs($this, $this->teacher)->postJson('/api/admin/number-systems/sessions/'.$this->session->id.'/control', ['action' => 'resume'])->assertOk();
    $this->travel(2)->days();
    nsGameAs($this, $this->students[0])->getJson('/api/number-systems/runs/'.$run->id)->assertOk()->assertJsonPath('run.session.status', 'running')->assertJsonPath('run.draft.answer', '10');
});

test('stale devices forged mission ids and repeated answers cannot unlock or duplicate progress', function () {
    $this->session->update(['status' => 'running']);
    $joined = nsGameAs($this, $this->students[0])->postJson('/api/number-systems/join', ['code' => $this->session->join_code])->assertOk()->json('run');
    $run = NumberSystemGameRun::find($joined['id']);
    $old = nsGameUpdate($run, 'answer', ['draft' => nsGameDraft($run->puzzles[0])]);
    $this->postJson('/api/number-systems/runs/'.$run->id, nsGameUpdate($run, 'advance'))->assertUnprocessable();
    $this->postJson('/api/number-systems/runs/'.$run->id, [...$old, 'mission_id' => str_repeat('f', 24)])->assertConflict();
    $this->postJson('/api/number-systems/runs/'.$run->id, $old)->assertOk()->assertJsonPath('run.solved', true);
    $this->postJson('/api/number-systems/runs/'.$run->id, $old)->assertConflict();
    $this->postJson('/api/number-systems/runs/'.$run->id, nsGameUpdate($run, 'answer', ['draft' => nsGameDraft($run->puzzles[0])]))->assertUnprocessable();
    expect($run->fresh()->history)->toHaveCount(1);
    $this->postJson('/api/number-systems/runs/'.$run->id, nsGameUpdate($run, 'advance'))->assertOk()->assertJsonPath('run.position', 1);
    nsGameAs($this, $this->students[1])->getJson('/api/number-systems/runs/'.$run->id)->assertNotFound();
});

test('a repeated advance returns saved progress without consuming the next solved mission', function () {
    $this->session->update(['status' => 'running']);
    $joined = nsGameAs($this, $this->students[0])->postJson('/api/number-systems/join', ['code' => $this->session->join_code])->assertOk()->json('run');
    $run = NumberSystemGameRun::findOrFail($joined['id']);
    $url = '/api/number-systems/runs/'.$run->id;
    $this->postJson($url, nsGameUpdate($run, 'answer', ['draft' => nsGameDraft($run->puzzles[0])]))->assertOk();
    $advance = nsGameUpdate($run, 'advance');
    $this->postJson($url, $advance)->assertOk()->assertJsonPath('run.position', 1);
    $this->postJson($url, $advance)->assertOk()->assertJsonPath('run.revision', $advance['revision'] + 1);
    $this->postJson($url, nsGameUpdate($run, 'answer', ['draft' => nsGameDraft($run->puzzles[1])]))->assertOk();

    $this->postJson($url, $advance)->assertOk()->assertJsonPath('run.position', 1)->assertJsonPath('run.solved', true)
        ->assertJsonPath('run.revision', $advance['revision'] + 2);
    $this->postJson($url, [...$advance, 'mission_id' => str_repeat('f', 24)])->assertConflict();
    expect($run->fresh()->history)->toHaveCount(2);
});

test('a new solo adventure avoids the current question from the previous adventure for that student', function () {
    $student = $this->students[0];
    $this->session->update(['seed' => hash('sha256', 'proof-20'), 'difficulty' => 1, 'status' => 'running']);
    $candidate = $this->engine->mission($this->session->seed, $student->id, 0, 30, 1);
    $previousSession = NumberSystemGameSession::factory()->create([
        'teaching_course_id' => $this->course->id, 'started_at' => now()->subHour(), 'status' => 'ended',
    ]);
    $previous = NumberSystemGameRun::factory()->create([
        'session_id' => $previousSession->id, 'user_id' => $student->id, 'position' => 1,
        'puzzles' => [0 => $this->engine->mission('earlier', $student->id, 0, 30, 1), 1 => [
            ...$candidate, 'id' => str_repeat('f', 24), 'position' => 1,
        ]],
    ]);
    $previous->members()->attach($student->id, ['session_id' => $previousSession->id]);
    $before = $previous->fresh()->getAttributes();
    $url = '/api/number-systems/join';
    $payload = ['code' => $this->session->join_code];

    $joined = nsGameAs($this, $student)->postJson($url, $payload)->assertOk()->json('run');
    expect([$joined['mission']['prompt'], array_column($joined['mission']['fields'], 'initial')])
        ->not->toBe([$candidate['prompt'], array_column($candidate['fields'], 'initial')]);
    expect($joined['mission']['directions'])->toBe($candidate['directions']);
    $this->postJson($url, $payload)->assertOk()->assertJsonPath('run.mission', $joined['mission']);
    expect($previous->fresh()->getAttributes())->toBe($before);

    $otherStudent = $this->students[1];
    $otherCandidate = $this->engine->mission($this->session->seed, $otherStudent->id, 0, 30, 1);
    nsGameAs($this, $otherStudent)->postJson($url, $payload)->assertOk()->assertJsonPath('run.mission.prompt', $otherCandidate['prompt']);
});

test('the same browser guest avoids a repeated opening question while a different token with the same name stays independent', function () {
    $this->session->update(['audience' => 'external', 'teaching_course_id' => null, 'status' => 'running']);
    $previousSession = NumberSystemGameSession::factory()->create([
        'school_id' => $this->school->id, 'teacher_id' => $this->teacher->id, 'teaching_course_id' => null,
        'audience' => 'external', 'status' => 'ended', 'started_at' => now()->subHour(),
    ]);
    $token = str_repeat('a', 64);
    $guestData = ['first_name' => 'Gast', 'token_hash' => hash('sha256', $token)];
    $guest = NumberSystemGameGuest::query()->create([...$guestData, 'session_id' => $this->session->id]);
    $candidate = $this->engine->mission($this->session->seed, -$guest->id, 0, 30, 2);
    $previous = NumberSystemGameRun::factory()->create([
        'session_id' => $previousSession->id, 'user_id' => null, 'puzzles' => [[...$candidate, 'id' => str_repeat('f', 24)]],
    ]);
    NumberSystemGameGuest::query()->create([...$guestData, 'session_id' => $previousSession->id, 'run_id' => $previous->id]);
    $before = $previous->fresh()->getAttributes();
    $payload = ['code' => $this->session->join_code, 'display_name' => 'Gast'];

    $joined = $this->withSession(['number_systems.guest_token' => $token])
        ->postJson('/api/number-systems/join', $payload)->assertOk()->json('run');
    expect($joined['mission']['prompt'])->not->toBe($candidate['prompt']);
    $this->postJson('/api/number-systems/join', $payload)->assertOk()->assertJsonPath('run.mission', $joined['mission']);
    expect($previous->fresh()->getAttributes())->toBe($before);

    $otherToken = str_repeat('b', 64);
    $other = NumberSystemGameGuest::query()->create([
        'first_name' => 'Gast', 'token_hash' => hash('sha256', $otherToken), 'session_id' => $this->session->id,
    ]);
    $otherCandidate = $this->engine->mission($this->session->seed, -$other->id, 0, 30, 2);
    $previous->update(['puzzles' => [$otherCandidate]]);
    $this->withSession(['number_systems.guest_token' => $otherToken])->postJson('/api/number-systems/join', $payload)
        ->assertOk()->assertJsonPath('run.mission.prompt', $otherCandidate['prompt']);
});

test('a new team avoids the founders parallel team question while invited members get the existing shared question', function () {
    $student = $this->students[0];
    $teammate = $this->students[1];
    $this->session->update(['mode' => 'teams', 'status' => 'running']);
    $candidate = $this->engine->mission($this->session->seed, $student->id, 0, 30, 2);
    $parallelSession = NumberSystemGameSession::factory()->create([
        'teaching_course_id' => $this->course->id, 'mode' => 'teams', 'status' => 'paused', 'started_at' => now()->subHour(),
    ]);
    $parallel = NumberSystemGameRun::factory()->create([
        'session_id' => $parallelSession->id, 'user_id' => $teammate->id, 'updated_at' => now()->subMinute(),
        'puzzles' => [[...$candidate, 'id' => str_repeat('f', 24)]],
    ]);
    $parallel->members()->attach([$student->id, $teammate->id], ['session_id' => $parallelSession->id]);
    $latestSession = NumberSystemGameSession::factory()->create([
        'teaching_course_id' => $this->course->id, 'status' => 'ended', 'started_at' => now()->subMinutes(30),
    ]);
    $latestMission = $this->engine->mission($this->session->seed, $student->id, 0, 30, 2, 1);
    $latest = NumberSystemGameRun::factory()->create([
        'session_id' => $latestSession->id, 'user_id' => $student->id, 'puzzles' => [$latestMission],
    ]);
    $latest->members()->attach($student->id, ['session_id' => $latestSession->id]);
    $before = $parallel->fresh()->getAttributes();

    $joined = nsGameAs($this, $student)->postJson('/api/number-systems/join', [
        'code' => $this->session->join_code, 'team_name' => 'Neues Team',
    ])->assertOk()->json('run');
    expect($joined['mission']['prompt'])->not->toBe($candidate['prompt'])->not->toBe($latestMission['prompt']);
    expect($parallel->fresh()->getAttributes())->toBe($before);
    $team = NumberSystemGameRun::findOrFail($joined['id']);
    $parallel->update(['puzzles' => [$team->puzzles[0]]]);
    $issuedPuzzles = $team->puzzles;

    nsGameAs($this, $teammate)->postJson('/api/number-systems/join', [
        'code' => $this->session->join_code, 'team_code' => $joined['team_code'],
    ])->assertOk()->assertJsonPath('run.id', $joined['id'])->assertJsonPath('run.mission', $joined['mission']);
    expect($team->fresh()->puzzles)->toBe($issuedPuzzles);
});

test('teams require private codes and deliver genuinely separate clue cards within the course', function () {
    $this->session->update(['status' => 'running', 'mode' => 'teams']);
    $joined = nsGameAs($this, $this->students[0])->postJson('/api/number-systems/join', ['code' => $this->session->join_code, 'team_name' => 'Archiv'])->assertOk()->json('run');
    $run = NumberSystemGameRun::find($joined['id']);
    nsGameAs($this, $this->students[1])->postJson('/api/number-systems/join', ['code' => $this->session->join_code, 'team_name' => 'Archiv'])->assertUnprocessable();
    $this->postJson('/api/number-systems/join', ['code' => $this->session->join_code, 'team_code' => 'FFFFFFFF'])->assertNotFound();
    $this->postJson('/api/number-systems/join', ['code' => $this->session->join_code, 'team_code' => $joined['team_code']])->assertOk()->assertJsonPath('run.id', $run->id);
    $run->update(['position' => 8]);
    $first = nsGameAs($this, $this->students[0])->getJson('/api/number-systems/runs/'.$run->id)->assertOk()->json('run.mission');
    $second = nsGameAs($this, $this->students[1])->getJson('/api/number-systems/runs/'.$run->id)->assertOk()->json('run.mission');
    expect($first['role_cards'])->not->toBeEmpty();
    expect($second['role_cards'])->not->toBeEmpty();
    expect(array_intersect($first['role_cards'], $second['role_cards']))->toBe([]);
    expect(array_merge($first['role_cards'], $second['role_cards']))->toHaveCount(4);
    foreach ($first['fields'] as $field) {
        expect($field['label'])->toStartWith('Schloss');
        expect($field['label'])->not->toContain('→');
    }
    nsGameAs($this, $this->students[2])->getJson('/api/number-systems/runs/'.$run->id)->assertNotFound();
    foreach ([2, 3] as $index) {
        nsGameAs($this, $this->students[$index])->postJson('/api/number-systems/join', ['code' => $this->session->join_code, 'team_code' => $joined['team_code']])->assertOk();
        expect($this->getJson('/api/number-systems/runs/'.$run->id)->assertOk()->json('run.mission.role_cards'))->not->toBeEmpty();
    }
    nsGameAs($this, $this->students[4])->postJson('/api/number-systems/join', ['code' => $this->session->join_code, 'team_code' => $joined['team_code']])->assertUnprocessable();
});

test('a complete adventure stores help and all six directions without changing grade records', function () {
    $this->session->update(['status' => 'running']);
    $gradeEntries = TeachingCourseStudentEntry::count();
    $joined = nsGameAs($this, $this->students[0])->postJson('/api/number-systems/join', ['code' => $this->session->join_code])->assertOk()->json('run');
    $run = NumberSystemGameRun::find($joined['id']);
    $this->postJson('/api/number-systems/runs/'.$run->id, nsGameUpdate($run, 'hint'))->assertOk()->assertJsonPath('run.hints', 1);
    foreach ($run->puzzles as $mission) {
        $this->postJson('/api/number-systems/runs/'.$run->id, nsGameUpdate($run, 'answer', ['draft' => nsGameDraft($mission)]))->assertOk()->assertJsonPath('run.solved', true);
        $this->postJson('/api/number-systems/runs/'.$run->id, nsGameUpdate($run, 'advance'))->assertOk();
    }
    $run->refresh();
    expect($run->completed_at)->not->toBeNull();
    expect($run->history)->toHaveCount(12);
    expect($run->history[0]['hints'])->toBe(1);
    expect(array_diff(NumberSystemEngine::DIRECTIONS, array_merge(...array_column($run->history, 'directions'))))->toBe([]);
    expect(TeachingCourseStudentEntry::count())->toBe($gradeEntries);
    $this->postJson('/api/number-systems/runs/'.$run->id, nsGameUpdate($run, 'advance'))->assertUnprocessable();
    nsGameAs($this, $this->teacher)->getJson('/api/admin/number-systems/sessions/'.$this->session->id)->assertOk()
        ->assertJsonPath('runs.0.completed', true)->assertJsonPath('runs.0.with_help', 1);
});

test('teacher ownership enrolment and ended rounds remain enforced after joining', function () {
    $joined = nsGameAs($this, $this->students[0])->postJson('/api/number-systems/join', ['code' => $this->session->join_code])->assertOk()->json('run');
    $otherTeacher = User::factory()->create(['school_id' => $this->school->id, 'schoolyear_id' => $this->year->id]);
    $otherTeacher->assignRole('teacher');
    nsGameAs($this, $otherTeacher)->getJson('/api/admin/number-systems/sessions/'.$this->session->id)->assertNotFound();
    $this->postJson('/api/admin/number-systems/sessions/'.$this->session->id.'/control', ['action' => 'start'])->assertNotFound();
    nsGameAs($this, $this->teacher)->postJson('/api/admin/number-systems/sessions/'.$this->session->id.'/control', ['action' => 'end'])->assertOk();
    nsGameAs($this, $this->students[1])->postJson('/api/number-systems/join', ['code' => $this->session->join_code])->assertUnprocessable();
    TeachingCourseStudent::where('teaching_course_id', $this->course->id)->where('user_id', $this->students[0]->id)->first()->update(['canceled_at' => now()]);
    nsGameAs($this, $this->students[0])->getJson('/api/number-systems/runs/'.$joined['id'])->assertNotFound();
});

test('inactive guests free a round place and reacquire it without losing their game', function () {
    config(['schooltool.number_system_guest_limit' => 1]);
    $this->freezeTime();
    $this->session->update(['audience' => 'external', 'teaching_course_id' => null]);
    $payload = ['code' => $this->session->join_code, 'display_name' => 'Synthetic guest'];
    $join = '/api/number-systems/join';
    $token = str_repeat('a', 64);
    $second = str_repeat('b', 64);

    $run = $this->withSession(['number_systems.guest_token' => $token])->postJson($join, $payload)->assertOk()->json('run.id');
    $this->withSession(['number_systems.guest_token' => $second])->postJson($join, $payload)->assertTooManyRequests();
    $this->assertDatabaseCount('number_system_game_guests', 1);
    $this->travel(5)->minutes();
    $this->withSession(['number_systems.guest_token' => $second])->postJson($join, $payload)->assertOk();
    $this->withSession(['number_systems.guest_token' => $token])->getJson('/api/number-systems/runs/'.$run)->assertTooManyRequests();
    $this->travel(5)->minutes();
    $this->withSession(['number_systems.guest_token' => $token])->getJson('/api/number-systems/runs/'.$run)
        ->assertOk()->assertJsonPath('run.id', $run);
    $this->assertDatabaseCount('number_system_game_guests', 2);
});

test('a guest team seat expires at five minutes and a replacement can play without losing the previous member history', function (): void {
    $this->freezeSecond();
    $this->session->update(['audience' => 'mixed', 'mode' => 'teams']);
    $games = app(NumberSystemGameService::class);
    $team = $games->join($this->students[0], $this->session->join_code, 'Gastwechsel', null);
    $games->join($this->students[1], $this->session->join_code, null, $team->team_code);
    $games->join($this->students[2], $this->session->join_code, null, $team->team_code);

    $payload = ['code' => $this->session->join_code, 'team_code' => $team->team_code];
    $first = ['number_systems' => ['guest_token' => str_repeat('a', 64)]];
    $next = ['number_systems' => ['guest_token' => str_repeat('b', 64)]];
    $this->withSession($first)->postJson('/api/number-systems/join', ['display_name' => 'Erster Gast'] + $payload)->assertOk();
    $this->travel(299)->seconds();
    $this->withSession($next)->postJson('/api/number-systems/join', ['display_name' => 'Ersatzgast'] + $payload)->assertUnprocessable();

    $this->travel(1)->seconds();
    $this->withSession($next)->postJson('/api/number-systems/join', ['display_name' => 'Ersatzgast'] + $payload)
        ->assertOk()->assertJsonPath('run.id', $team->id)->assertJsonCount(4, 'run.members');
    $this->withSession($first)->postJson('/api/number-systems/runs/'.$team->id.'/presence')->assertUnprocessable();
    expect($team->guests()->pluck('first_name')->all())->toEqualCanonicalizing(['Erster Gast', 'Ersatzgast']);
});
