<?php

use App\Models\McCatalog;
use App\Models\McTest;
use App\Models\NetworkTest;
use App\Models\NetworkTestQuestion;
use App\Models\NumberSystemGameSession;
use App\Models\School;
use App\Models\SchoolTool;
use App\Models\Schoolyear;
use App\Models\TeachingCourse;
use App\Models\TeachingCourseWork;
use App\Models\TeachingExplanationShare;
use App\Models\TeachingHoliday;
use App\Models\TeachingPersonalAppointment;
use App\Models\TeachingSchoolHour;
use App\Models\User;
use App\Services\HopperAuthentication;
use App\Services\ImpersonationSession;
use App\Services\UserHopperService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use PragmaRX\Google2FA\Google2FA;
use Spatie\Permission\Models\Role;

require_once dirname(__DIR__).'/Support/MultipleChoiceTestDatabase.php';
require_once dirname(__DIR__).'/Support/VerifiedHopperAccounts.php';
requireMultipleChoiceTestDatabase();

uses(RefreshDatabase::class);

beforeEach(function (): void {
    config(['app.key' => 'base64:'.base64_encode(str_repeat('s', 32))]);
    Role::findOrCreate('teacher', 'web');
    Role::findOrCreate('teaching_admin', 'web');
    Role::findOrCreate('materials_admin', 'web');
});

function teachingToolsSchoolAccount(string $name, bool $licensed = true, string $role = 'teacher'): User
{
    $school = School::factory()->create(['long_name' => $name]);
    $year = Schoolyear::factory()->create(['school_id' => $school->id, 'name' => "$name Schuljahr"]);
    SchoolTool::factory()->create(['school_id' => $school->id, 'teaching_visible_admin' => true]);
    if ($licensed) {
        grantSchoolToolLicenceForTests($school, 'Lehrertool');
    }

    return User::factory()->create([
        'school_id' => $school->id,
        'schoolyear_id' => $year->id,
        'is_active' => true,
    ])->assignRole($role);
}

function linkTeachingToolsSchools(User $active, User ...$linked): void
{
    $browser = test()->withHeader('Origin', config('app.url'))->withCredentials()->withSession([]);
    $session = app('session.store');
    $authentication = app(HopperAuthentication::class);
    $security = app(ImpersonationSession::class);
    $proofs = [];

    foreach ([...$linked, $active] as $account) {
        if (! $account->is_active || $account->is_2fa) {
            continue;
        }
        if (! $account->hasEnabledTwoFactorAuthentication()) {
            enrollTestAuthenticator($account);
        }
        $account->refresh();
        $security->rememberMfa($session, $account);
        $authentication->recordDirectLogin($session, $account);
        $proofs += $session->get('auth.hopper.proofs', []);
    }

    $session->put('auth.hopper.proofs', $proofs);
    $session->save();
    $browser->withCookie($session->getName(), $session->getId());
    linkVerifiedHopperAccountsForTests($active, ...$linked);
}

function teachingToolsCatalog(User $owner, string $title): McCatalog
{
    return McCatalog::query()->create([
        'school_id' => $owner->school_id, 'owner_id' => $owner->id, 'title' => $title, 'questions' => [],
    ]);
}

test('the personal timetable shows only verified linked teaching accounts with their school hours', function (): void {
    $active = teachingToolsSchoolAccount('Erste Schule');
    $linked = teachingToolsSchoolAccount('Zweite Schule');
    $unlicensed = teachingToolsSchoolAccount('Ohne Lizenz', licensed: false);
    $other = teachingToolsSchoolAccount('Andere Schule');

    foreach ([[$active, 'Informatik', '07:45:00'], [$linked, 'Medien', '07:30:00'], [$unlicensed, 'Gesperrt', '08:10:00'], [$other, 'Fremder Kurs', '08:00:00']] as [$account, $title, $time]) {
        $course = TeachingCourse::factory()->create([
            'school_id' => $account->school_id,
            'schoolyear_id' => $account->schoolyear_id,
            'user_id' => $account->id,
            'title' => $title,
        ]);
        foreach (['2026-09-15', '2026-09-22'] as $date) {
            $course->teachingCourseDates()->create(['date' => $date, 'hours' => [1], 'status' => []]);
        }
        TeachingSchoolHour::query()->create([
            'school_id' => $account->school_id,
            'schoolyear_id' => $account->schoolyear_id,
            'hour' => 1,
            'from' => $time,
            'until' => '08:35:00',
        ]);
    }

    $path = '/api/admin/teaching/personal-timetable?school_scope=all&from=2026-09-14&until=2026-09-20';
    $schoolyearLessons = fn (User $account): string => '/api/admin/teaching/personal-timetable?'.http_build_query([
        'range' => 'schoolyear_lessons',
        'school_scope' => 'selected',
        'school_ids' => [$account->school_id],
    ]);
    $unlinkedColleague = User::factory()->create(['school_id' => $linked->school_id, 'schoolyear_id' => $linked->schoolyear_id]);
    $colleagueCourse = TeachingCourse::factory()->create([
        'school_id' => $linked->school_id, 'schoolyear_id' => $linked->schoolyear_id, 'user_id' => $unlinkedColleague->id,
    ]);
    $colleagueCourse->teachingCourseDates()->create(['date' => '2026-09-15', 'hours' => [1], 'status' => []]);
    TeachingPersonalAppointment::factory()->create([
        'user_id' => $linked->id, 'school_id' => $linked->school_id, 'schoolyear_id' => $linked->schoolyear_id,
        'title' => 'Sprechstunde', 'date' => '2026-09-08', 'repeat_until' => '2026-09-29',
    ]);
    $this->actingAs($active)->getJson($path)->assertOk()->assertJsonCount(1, 'data');
    $this->getJson($schoolyearLessons($linked))->assertForbidden();
    linkTeachingToolsSchools($active, $linked, $unlicensed);
    $this->getJson($path)->assertOk()
        ->assertJsonCount(2, 'data')
        ->assertJsonPath('data.*.courses.0.title', ['Informatik', 'Medien'])
        ->assertJsonPath('data.*.hours.0.from', ['07:45', '07:30'])
        ->assertJsonCount(1, 'data.1.courses.0.course_dates')
        ->assertJsonPath('data.1.courses.0.course_dates.0.date', '2026-09-15')
        ->assertJsonPath('data.1.appointments.0.title', 'Sprechstunde')
        ->assertJsonPath('meta.schools_awaiting_confirmation', []);
    $this->getJson($schoolyearLessons($linked))->assertOk()
        ->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.school_id', $linked->school_id)
        ->assertJsonPath('data.0.courses.*.title', ['Medien'])
        ->assertJsonCount(2, 'data.0.courses.0.course_dates')
        ->assertJsonPath('data.0.hours.0.from', '07:30')
        ->assertJsonPath('data.0.appointments', []);
    $this->getJson($schoolyearLessons($unlicensed))->assertUnprocessable()->assertJsonValidationErrors('school_ids');
    $this->getJson($schoolyearLessons($other))->assertUnprocessable()->assertJsonValidationErrors('school_ids');

    $this->travel(3)->minutes();
    $this->getJson($path)->assertOk()
        ->assertJsonCount(2, 'data')
        ->assertJsonPath('data.*.courses.0.title', ['Informatik', 'Medien'])
        ->assertJsonPath('data.1.appointments.0.title', 'Sprechstunde')
        ->assertJsonPath('meta.schools_awaiting_confirmation', []);
    $this->getJson($schoolyearLessons($linked))->assertOk()->assertJsonPath('data.0.courses.0.title', 'Medien');

    $this->withToken($active->createToken('synthetic-calendar-bearer')->plainTextToken)->getJson($path)->assertOk()
        ->assertJsonPath('data.*.school_id', [$active->school_id])
        ->assertJsonPath('meta.schools_awaiting_confirmation', []);
    $this->withoutToken();

    $session = app('session.store');
    $session->forget(['impersonation.verified_mfa', 'auth.admin_password_session']);
    $session->save();
    $this->getJson($path)->assertOk()
        ->assertJsonPath('data.*.school_id', [$active->school_id])
        ->assertJsonPath('meta.schools_awaiting_confirmation', ['Zweite Schule']);

    app(ImpersonationSession::class)->rememberMfa(app('session.store'), $active->fresh());
    app('session.store')->save();
    $this->getJson($path)->assertOk()->assertJsonCount(2, 'data');

    app(UserHopperService::class)->removeHopperAccount($active->fresh(), $linked->id);
    $this->getJson($path)->assertOk()
        ->assertJsonPath('data.*.school_id', [$active->school_id])
        ->assertJsonPath('meta.schools_awaiting_confirmation', []);
    $this->getJson($schoolyearLessons($linked))->assertUnprocessable()->assertJsonValidationErrors('school_ids');
});

test('the linked timetable accepts the existing admin browser session after normal login', function (bool $useAuthenticator): void {
    $active = teachingToolsSchoolAccount('Tagesschule');
    $linked = teachingToolsSchoolAccount('Abendgymnasium');
    $active->selectedSchool()->update(['is_selectable' => true]);
    // Keep an enrolled authenticator on the account even when the optional factor is turned off.
    $secret = enrollTestAuthenticator($active);
    $active->forceFill(['login_second_factor_enabled' => $useAuthenticator])->save();
    enrollTestAuthenticator($linked);
    linkVerifiedHopperAccountsForTests($active, $linked);

    $path = '/api/admin/teaching/personal-timetable?'.http_build_query([
        'range' => 'schoolyear_lessons', 'school_scope' => 'selected', 'school_ids' => [$linked->school_id],
    ]);
    $calendarPath = '/api/admin/teaching/personal-timetable?school_scope=all&from=2026-09-14&until=2026-09-20';
    $this->withHeader('Origin', config('app.url'))->getJson($path)->assertUnauthorized();
    $this->getJson($calendarPath)->assertUnauthorized();
    $login = $this->postJson('/api/admin/login_step_2', ['data' => [
        'step' => 'LOGIN_ENTER_PASSWORD',
        'email' => $active->email,
        'school' => ['id' => $active->school_id],
        'password' => 'password',
    ]])->assertOk()->assertJsonPath('step', $useAuthenticator ? 'LOGIN_ENTER_TWO_FACTOR' : 'LOGIN_SUCCESS');
    carryAdminSessionCookie($this, $login);
    Auth::forgetGuards();
    Auth::shouldUse('web');
    if ($useAuthenticator) {
        $this->getJson($path)->assertUnauthorized();
        $this->getJson($calendarPath)->assertUnauthorized();
        $login = $this->postJson('/api/admin/two-factor-challenge', ['code' => (new Google2FA)->getCurrentOtp($secret)])
            ->assertOk()->assertJsonPath('step', 'LOGIN_SUCCESS');
        carryAdminSessionCookie($this, $login);
        Auth::forgetGuards();
        Auth::shouldUse('web');
    }

    $this->travel(3)->minutes();
    $this->getJson('/api/admin/navigation/profile_menu')->assertOk();
    $this->getJson($path)->assertOk()->assertJsonPath('data.0.school_id', $linked->school_id);
    $this->getJson($calendarPath)->assertOk()
        ->assertJsonPath('data.*.school_id', [$active->school_id, $linked->school_id])
        ->assertJsonPath('meta.schools_awaiting_confirmation', []);
    $this->assertAuthenticatedAs($active, 'web');

    $this->travel(31)->minutes();
    Auth::forgetGuards();
    Auth::shouldUse('web');
    $this->getJson($path)->assertUnauthorized();
    Auth::forgetGuards();
    Auth::shouldUse('web');
    $this->getJson($calendarPath)->assertUnauthorized();
})->with(['password with optional factor disabled' => false, 'authenticator' => true]);

test('the linked school overview includes the selected account’s own teaching duties and free days for its schoolyear', function (): void {
    $active = teachingToolsSchoolAccount('Tagesschule');
    $linked = teachingToolsSchoolAccount('Abendgymnasium');
    $anotherLinked = teachingToolsSchoolAccount('Weitere Hopp-Schule');
    $unlicensed = teachingToolsSchoolAccount('Ohne Lizenz', licensed: false);
    $unlinked = teachingToolsSchoolAccount('Nicht verknüpft');
    $peer = User::factory()->create(['school_id' => $linked->school_id, 'schoolyear_id' => $linked->schoolyear_id]);
    $pastYear = Schoolyear::factory()->create(['school_id' => $linked->school_id]);
    $assignment = fn (User $account, string $title, array $overrides = []): TeachingPersonalAppointment => TeachingPersonalAppointment::factory()->create([
        'user_id' => $account->id, 'school_id' => $account->school_id, 'schoolyear_id' => $account->schoolyear_id,
        'kind' => TeachingPersonalAppointment::SPECIAL_ASSIGNMENT, 'title' => $title,
        'date' => '2026-09-15', 'repeat_until' => '2026-09-29', 'starts_at' => '18:45', 'ends_at' => '19:30',
        ...$overrides,
    ]);
    $assignment($active, 'Aktive Schule');
    $own = $assignment($linked, 'Eigener Sondereinsatz');
    $assignment($linked, 'Eigene Sprechstunde', ['kind' => 'consultation']);
    foreach (array_diff(TeachingPersonalAppointment::KINDS, [TeachingPersonalAppointment::SPECIAL_ASSIGNMENT, 'consultation']) as $kind) {
        $assignment($linked, $kind, ['kind' => $kind]);
    }
    $assignment($linked, 'Unbekannter Typ', ['kind' => 'private']);
    $assignment($linked, 'Vorjahr', ['schoolyear_id' => $pastYear->id]);
    $assignment($peer, 'Andere Lehrkraft');
    $assignment($anotherLinked, 'Weitere Schule');
    $assignment($unlicensed, 'Ohne Lizenz');
    $assignment($unlinked, 'Ohne Hopp');
    foreach ([['school', null, '2026-09-16'], ['teacher', $linked->id, '2026-09-17'], ['teacher', $peer->id, '2026-09-18']] as [$scope, $ownerId, $date]) {
        TeachingHoliday::query()->create([
            'school_id' => $linked->school_id, 'schoolyear_id' => $linked->schoolyear_id,
            'scope' => $scope, 'user_id' => $ownerId, 'date' => $date, 'reason' => 'Interne Notiz',
        ]);
    }

    $path = fn (User $account): string => '/api/admin/teaching/personal-timetable?'.http_build_query([
        'range' => 'schoolyear_overview', 'school_scope' => 'selected', 'school_ids' => [$account->school_id],
    ]);
    $this->getJson($path($linked))->assertUnauthorized();
    linkTeachingToolsSchools($active, $linked, $anotherLinked, $unlicensed);
    $this->actingAs($active)->getJson($path($linked))->assertOk()
        ->assertJsonPath('data.*.school_id', [$linked->school_id])
        ->assertJsonPath('data.*.user_id', [$linked->id])
        ->assertJsonPath('data.0.courses', [])
        ->assertJsonCount(count(TeachingPersonalAppointment::KINDS), 'data.0.appointments')
        ->assertJsonFragment(['title' => 'Eigene Sprechstunde', 'kind' => 'consultation', 'starts_at' => '18:45', 'repeat_until' => '2026-09-29'])
        ->assertJsonMissing(['title' => 'Unbekannter Typ'])
        ->assertJsonMissing(['reason' => 'Interne Notiz'])
        ->assertJsonPath('data.0.holiday_dates', ['2026-09-16', '2026-09-17']);
    $this->getJson($path($anotherLinked))->assertOk()->assertJsonPath('data.0.appointments.*.title', ['Weitere Schule']);
    $this->getJson($path($unlicensed))->assertUnprocessable()->assertJsonValidationErrors('school_ids');
    $this->getJson($path($unlinked))->assertUnprocessable()->assertJsonValidationErrors('school_ids');
    $this->getJson('/api/admin/teaching/personal_appointments')->assertOk()->assertJsonPath('data.*.title', ['Aktive Schule']);

    $own->delete();
    $this->getJson($path($linked))->assertOk()->assertJsonMissing(['title' => 'Eigener Sondereinsatz'])
        ->assertJsonCount(count(TeachingPersonalAppointment::KINDS) - 1, 'data.0.appointments');
});

test('the retired simulator redirects teaching users and no longer exposes its own API', function (): void {
    $superAdmin = teachingToolsSchoolAccount('Simulatorschule', role: Role::findOrCreate('super_admin', 'web')->name);
    $path = '/admin/teaching-tools/simulator';
    $api = '/api/admin/teaching-simulator';

    $this->get($path)->assertRedirect('/admin/login');

    $this->app->instance('env', 'local');
    $this->actingAs($superAdmin)->withoutVite();
    $this->get($path)->assertRedirect('/admin/teaching-tools/multiple-choice');
    $this->get('/admin/teaching-tools/multiple-choice')->assertOk();
    $run = 'test-run';
    foreach ([
        ['GET', $api],
        ['POST', "$api/mailpit/start"],
        ['POST', "$api/works/1/runs"],
        ['GET', "$api/runs/$run"],
        ['POST', "$api/runs/$run/send"],
        ['POST', "$api/runs/$run/collect"],
        ['POST', "$api/runs/$run/revise"],
        ['GET', "$api/runs/$run/file"],
        ['GET', "$api/runs/$run/download"],
    ] as [$method, $url]) {
        $this->json($method, $url)->assertNotFound();
    }
});

test('teaching staff can follow the old bookmark and retain existing simulation-result permissions', function (string $role): void {
    Role::findOrCreate($role, 'web');
    $actor = teachingToolsSchoolAccount('Simulatorschule', role: $role);
    $course = TeachingCourse::factory()->create([
        'user_id' => $actor->id, 'school_id' => $actor->school_id, 'schoolyear_id' => $actor->schoolyear_id,
    ]);
    $work = TeachingCourseWork::factory()->create(['teaching_course_id' => $course->id]);
    $this->app->instance('env', 'local');
    $this->actingAs($actor)->withoutVite();
    $this->get('/admin/teaching-tools/tests')->assertOk();
    $this->get('/admin/teaching-tools/simulator')->assertRedirect('/admin/teaching-tools/multiple-choice');

    $this->postJson("/api/admin/teaching/course_works/{$work->id}/dropbox/import", [
        'simulation' => true, 'results_only' => true,
    ])->assertForbidden();
})->with(['teacher', 'teaching_admin', 'admin']);

test('lists only authorized school accounts and filters owned catalogs in single, selected and all-school views', function (): void {
    $active = teachingToolsSchoolAccount('A Schule Nord');
    $linked = teachingToolsSchoolAccount('B Schule Süd');
    $third = teachingToolsSchoolAccount('C Schule West');
    $unlinked = teachingToolsSchoolAccount('D Schule Ost');
    $unlicensed = teachingToolsSchoolAccount('Ohne Lizenz', licensed: false);
    $wrongRole = teachingToolsSchoolAccount('Fachfremdes Konto', role: 'materials_admin');
    $twoFactor = teachingToolsSchoolAccount('Mit Zwei-Faktor-Schutz');
    $twoFactor->forceFill(['is_2fa' => true])->save();
    $inactive = teachingToolsSchoolAccount('Inaktives Konto');
    $inactive->forceFill(['is_active' => false])->save();
    linkTeachingToolsSchools($active, $linked, $third, $unlicensed, $wrongRole, $twoFactor, $inactive);

    $ownCatalogs = collect([$active, $linked, $third])->map(fn (User $owner): McCatalog => teachingToolsCatalog($owner, $owner->selectedSchool->long_name));
    $foreignOwner = User::factory()->create(['school_id' => $linked->school_id])->assignRole('teacher');
    $foreignCatalog = teachingToolsCatalog($foreignOwner, 'Fremder Katalog derselben Schule');
    teachingToolsCatalog($unlinked, 'Fremde Schule');
    teachingToolsCatalog($unlicensed, 'Unlizenzierte Schule');

    $this->getJson('/api/admin/multiple-choice?school_options=1')->assertUnauthorized();
    $this->actingAs($active)->getJson('/api/admin/multiple-choice?school_options=1')->assertOk()
        ->assertJsonPath('schools.*.name', ['A Schule Nord', 'B Schule Süd', 'C Schule West'])
        ->assertJsonPath('schools.*.id', [$active->school_id, $linked->school_id, $third->school_id]);
    $this->getJson('/api/admin/multiple-choice')->assertOk()->assertJsonPath('catalogs.*.id', [$ownCatalogs[0]->id]);
    $one = http_build_query(['school_scope' => 'selected', 'school_ids' => [$linked->school_id]]);
    $this->getJson("/api/admin/multiple-choice?$one")->assertOk()->assertJsonPath('catalogs.*.id', [$ownCatalogs[1]->id])
        ->assertJsonPath('catalogs.0.schoolyear.id', $linked->schoolyear_id);
    $two = http_build_query(['school_scope' => 'selected', 'school_ids' => [$active->school_id, $third->school_id]]);
    $this->getJson("/api/admin/multiple-choice?$two")->assertOk()->assertJsonPath('catalogs.*.id', [$ownCatalogs[0]->id, $ownCatalogs[2]->id]);
    $this->getJson('/api/admin/multiple-choice?school_scope=all')->assertOk()->assertJsonPath('catalogs.*.id', $ownCatalogs->pluck('id')->all());
    $invalid = http_build_query(['school_scope' => 'selected', 'school_ids' => [$linked->school_id, $unlinked->school_id]]);
    $this->getJson("/api/admin/multiple-choice?$invalid")->assertUnprocessable()->assertJsonValidationErrors('school_ids');
    $this->getJson('/api/admin/multiple-choice?school_scope=selected')->assertUnprocessable()->assertJsonValidationErrors('school_ids');
    $this->getJson('/api/admin/multiple-choice?focus_catalog_id='.$ownCatalogs[1]->id)->assertOk()
        ->assertJsonPath('catalogs.*.id', [$ownCatalogs[1]->id]);
    $this->getJson('/api/admin/multiple-choice?focus_catalog_id='.$foreignCatalog->id)->assertNotFound();
    $this->patchJson('/api/admin/multiple-choice/catalogs/'.$foreignCatalog->id, ['title' => 'Fremd', 'questions' => []])->assertNotFound();
});

test('school reads require a verified account pair and revoke access when either credential or bookmark changes', function (): void {
    $active = teachingToolsSchoolAccount('Stammschule');
    $linked = teachingToolsSchoolAccount('Zielschule');
    $catalog = teachingToolsCatalog($linked, 'Persönlicher Katalog');
    $path = '/api/admin/multiple-choice';

    $active->forceFill(['hopper_account_ids' => [$linked->id]])->save();
    $this->actingAs($active)->getJson("$path?school_scope=all")->assertOk()->assertJsonPath('catalogs', []);
    $this->getJson("$path?focus_catalog_id={$catalog->id}")->assertNotFound();

    $linked->forceFill(['hopper_account_ids' => [$active->id]])->save();
    $this->getJson("$path?school_scope=all")->assertOk()->assertJsonPath('catalogs', []);

    expect($linked->email)->not->toBe($active->email);
    linkVerifiedHopperAccountsForTests($active, $linked);
    $this->getJson("$path?school_scope=all")->assertOk()->assertJsonPath('catalogs', []);

    linkTeachingToolsSchools($active, $linked);
    $this->getJson("$path?school_scope=all")->assertOk()->assertJsonPath('catalogs.0.id', $catalog->id);

    $this->withToken($active->createToken('synthetic-school-scope-test')->plainTextToken)
        ->getJson("$path?school_scope=all")->assertOk()->assertJsonPath('catalogs', []);
    $this->withoutToken();

    $this->travel(2)->minutes();
    $this->getJson("$path?school_scope=all")->assertOk()->assertJsonPath('catalogs', []);
    $this->getJson("$path?focus_catalog_id={$catalog->id}")->assertNotFound();
    linkTeachingToolsSchools($active, $linked);
    $this->getJson("$path?school_scope=all")->assertOk()->assertJsonPath('catalogs.0.id', $catalog->id);

    $linked->forceFill(['auth_session_version' => 'changed-test-credentials'])->save();
    $this->getJson("$path?school_scope=all")->assertOk()->assertJsonPath('catalogs', []);
    $this->getJson("$path?focus_catalog_id={$catalog->id}")->assertNotFound();

    linkTeachingToolsSchools($active, $linked);
    $this->getJson("$path?school_scope=all")->assertOk()->assertJsonPath('catalogs.0.id', $catalog->id);
    User::findOrFail($active->id)->forceFill(['hopper_account_ids' => []])->save();
    $this->getJson("$path?school_scope=all")->assertOk()->assertJsonPath('catalogs', []);
});

test('creates and edits catalogs using the eligible target account and rejects school changes and foreign destinations', function (): void {
    $active = teachingToolsSchoolAccount('Stammschule');
    $linked = teachingToolsSchoolAccount('Zielschule');
    $foreign = teachingToolsSchoolAccount('Fremde Schule');
    linkTeachingToolsSchools($active, $linked);
    $payload = ['title' => 'Fragenkatalog', 'questions' => [], 'owner_id' => $foreign->id];

    $base = '/api/admin/multiple-choice/catalogs';
    $this->actingAs($active)->postJson($base, $payload)->assertCreated()
        ->assertJsonPath('catalog.owner_id', $active->id)->assertJsonPath('catalog.school_id', $active->school_id);
    $id = $this->postJson($base, $payload + ['target_school_id' => $linked->school_id])->assertCreated()
        ->assertJsonPath('catalog.owner_id', $linked->id)->assertJsonPath('catalog.school_id', $linked->school_id)
        ->assertJsonPath('catalog.schoolyear.id', $linked->schoolyear_id)->json('catalog.id');
    $this->patchJson("$base/$id", ['title' => 'Überarbeitet', 'questions' => [], 'target_school_id' => $linked->school_id])
        ->assertOk()->assertJsonPath('catalog.school_id', $linked->school_id);
    $this->patchJson("$base/$id", $payload + ['target_school_id' => $active->school_id])
        ->assertUnprocessable()->assertJsonValidationErrors('target_school_id');
    $this->postJson($base, $payload + ['target_school_id' => $foreign->school_id])
        ->assertUnprocessable()->assertJsonValidationErrors('target_school_id');
    $this->assertDatabaseHas('mc_catalogs', ['id' => $id, 'school_id' => $linked->school_id,
        'owner_id' => $linked->id, 'title' => 'Überarbeitet']);
    $this->assertDatabaseCount('mc_catalogs', 2);

    $linked->forceFill(['is_active' => false])->save();
    $this->patchJson("$base/$id", $payload)->assertNotFound();
});

test('uses the linked catalogs school and schoolyear for multiple-choice rosters and tests', function (): void {
    $active = teachingToolsSchoolAccount('Schule Nord');
    $linked = teachingToolsSchoolAccount('Schule Süd');
    linkTeachingToolsSchools($active, $linked);
    $catalog = teachingToolsCatalog($linked, 'Katalog Süd');
    $catalog->update(['questions' => collect(range(1, 10))->map(fn (int $number): array => [
        'id' => (string) $number, 'prompt' => "Frage $number", 'type' => 'single',
        'options' => [['id' => 'a', 'text' => 'Richtig'], ['id' => 'b', 'text' => 'Falsch']],
        'correct_option_ids' => ['a'], 'active' => true, 'reviewed' => true,
    ])->all()]);
    Role::findOrCreate('student', 'web');
    $student = User::factory()->create(['school_id' => $linked->school_id, 'schoolyear_id' => $linked->schoolyear_id,
        'is_active' => true])->assignRole('student');
    $csv = "Vorname;Nachname;Geschlecht;E-Mail;Kurs;Klasse\n{$student->first_name};{$student->last_name};x;{$student->email};INF;\n";
    $base = '/api/admin/multiple-choice';

    $this->actingAs($active)->postJson("$base/roster-preview", ['csv' => $csv])->assertOk()->assertJsonPath('valid', false);
    $this->postJson("$base/roster-preview", ['csv' => $csv, 'catalog_id' => $catalog->id])->assertOk()
        ->assertJsonPath('valid', true)->assertJsonPath('rows.0.user_id', $student->id);
    $this->postJson("$base/tests", [
        'title' => 'Test Süd', 'catalog_id' => $catalog->id, 'question_count' => 10, 'total_points' => 10,
        'duration_seconds' => 600, 'lead_seconds' => 0, 'balance_types' => false, 'shuffle_questions' => false,
        'shuffle_options' => false, 'roster_csv' => $csv,
    ])->assertCreated();
    $test = McTest::query()->sole();
    expect($test->school_id)->toBe($linked->school_id)
        ->and($test->schoolyear_id)->toBe($linked->schoolyear_id)
        ->and($test->owner_id)->toBe($linked->id)
        ->and($test->attempts()->sole()->student_id)->toBe($student->id);
    $this->getJson("$base?school_scope=all")->assertOk()->assertJsonPath('tests.0.id', $test->id);
    $this->postJson("$base/tests/{$test->id}/folder/connect")->assertForbidden();
});

test('filters network questions and keeps personal and school-owned pools isolated on writes', function (): void {
    $active = teachingToolsSchoolAccount('Schule Nord');
    $linked = teachingToolsSchoolAccount('Schule Süd', role: 'teaching_admin');
    $foreign = teachingToolsSchoolAccount('Fremde Schule');
    $unrelated = User::factory()->create(['school_id' => $linked->school_id])->assignRole('teacher');
    linkTeachingToolsSchools($active, $linked);
    $base = '/api/admin/teaching-tools/tests/networks/additional-questions';
    $data = ['question' => 'Wie arbeitet ein Router?', 'answer' => 'Er verbindet Netze.'];
    $otherQuestion = NetworkTestQuestion::query()->create($data + ['school_id' => $linked->school_id, 'user_id' => $unrelated->id]);
    $this->actingAs($active)->getJson($base)->assertOk()->assertExactJson([]);
    $id = $this->postJson($base, $data + ['target_school_id' => $linked->school_id])->assertCreated()
        ->assertJsonPath('school_id', $linked->school_id)->json('id');
    $this->getJson($base.'?school_scope=all')->assertOk()->assertJsonCount(1)
        ->assertJsonPath('0.id', $id)->assertJsonPath('0.school_id', $linked->school_id);
    $this->postJson($base, $data + ['target_school_id' => $foreign->school_id])->assertUnprocessable();
    $this->putJson("$base/{$otherQuestion->id}", $data + ['target_school_id' => $linked->school_id])->assertNotFound();
    $this->assertDatabaseHas('network_test_questions', ['id' => $id, 'school_id' => $linked->school_id, 'user_id' => $linked->id]);
    $this->deleteJson("$base/$id", ['target_school_id' => $linked->school_id])->assertNoContent();

    $devices = '/api/admin/teaching-tools/tests/networks/device-questions';
    $this->getJson($devices.'?school_scope=all')->assertOk()->assertJsonPath('questions', [])
        ->assertJsonPath('manageable_school_ids', [$linked->school_id])
        ->assertJsonPath('uninitialized_school_ids', [$active->school_id, $linked->school_id]);
    $this->postJson($devices, $data + ['school_id' => $active->school_id])->assertForbidden();
    $this->postJson($devices, $data + ['school_id' => $active->school_id, 'target_school_id' => $linked->school_id])->assertConflict();
    $this->postJson($devices, $data + ['school_id' => $linked->school_id, 'target_school_id' => $linked->school_id])
        ->assertCreated()->assertJsonPath('school_id', $linked->school_id);
    $this->assertDatabaseHas('network_test_questions', ['school_id' => $linked->school_id, 'user_id' => null, 'question' => $data['question']]);
});

test('lists games and explanation releases by school and writes only in the authorized target school', function (): void {
    config(['schooltool.teaching_explanation_sharing_enabled' => true]);
    $active = teachingToolsSchoolAccount('Schule Nord');
    $linked = teachingToolsSchoolAccount('Schule Süd');
    $foreign = teachingToolsSchoolAccount('Fremde Schule');
    linkTeachingToolsSchools($active, $linked);
    $game = ['audience' => 'external', 'title' => 'Runde Süd', 'planned_minutes' => 30, 'difficulty' => 1, 'mode' => 'solo'];
    $this->actingAs($active)->postJson('/api/admin/number-systems/sessions', $game + ['school_id' => $linked->school_id])
        ->assertCreated()->assertJsonPath('session.school_id', $linked->school_id);
    $session = NumberSystemGameSession::query()->sole();
    expect($session->teacher_id)->toBe($linked->id);
    $this->getJson('/api/admin/number-systems')->assertOk()->assertJsonPath('sessions', []);
    $this->getJson('/api/admin/number-systems?school_scope=all')->assertOk()->assertJsonPath('sessions.0.id', $session->id);
    $this->postJson('/api/admin/number-systems/sessions', $game + ['school_id' => $foreign->school_id])->assertUnprocessable();

    $explanation = '/api/admin/teaching-explanations/decimal-to-binary';
    $this->postJson("$explanation/publication", ['access_mode' => 'authenticated', 'school_id' => $linked->school_id])
        ->assertOk()->assertJsonPath('published', true);
    $this->getJson($explanation)->assertOk()->assertJsonPath('published', false);
    $this->getJson("$explanation?school_scope=all")->assertOk()->assertJsonPath('school_shares', [
        ['school_id' => $active->school_id, 'published' => false],
        ['school_id' => $linked->school_id, 'published' => true],
    ])->assertJsonMissingPath('invitation');
    $this->deleteJson("$explanation/publication?school_id={$foreign->school_id}")->assertUnprocessable();
    $this->deleteJson("$explanation/publication?school_id={$linked->school_id}")->assertOk()->assertJsonPath('published', false);
    $share = TeachingExplanationShare::query()->sole();
    expect($share->user_id)->toBe($linked->id)->and($share->school_id)->toBe($linked->school_id);
});

test('network tests use the linked course owner and school year with separate question pools', function (): void {
    $active = teachingToolsSchoolAccount('Schule Nord');
    $linked = teachingToolsSchoolAccount('Schule Süd');
    linkTeachingToolsSchools($active, $linked);
    $unrelated = User::factory()->create(['school_id' => $linked->school_id])->assignRole('teacher');
    $courseOf = fn (User $teacher, string $title): TeachingCourse => TeachingCourse::factory()->create([
        'school_id' => $teacher->school_id, 'schoolyear_id' => $linked->schoolyear_id, 'user_id' => $teacher->id, 'title' => $title,
    ]);
    $linkedCourse = $courseOf($linked, 'Informatik Süd');
    $foreignCourse = $courseOf($unrelated, 'Fremder Kurs in Süd');
    $courseOf($active, 'Falsch zugeordnetes Schuljahr');
    NetworkTestQuestion::query()->create([
        'school_id' => $linked->school_id, 'user_id' => $linked->id, 'question' => 'Was ist ein LAN?', 'answer' => 'Ein lokales Netz.',
    ]);
    $base = route('admin.teaching-tools.network-tests.index');
    $this->actingAs($active)->getJson("$base?school_scope=all")->assertOk()
        ->assertJsonPath('courses.*.id', [$linkedCourse->id])->assertJsonPath('courses.0.school_id', $linked->school_id)
        ->assertJsonPath('pool_sizes', null);
    $this->getJson("$base?pool_course_id={$linkedCourse->id}&school_id={$linked->school_id}")
        ->assertOk()->assertJsonPath('pool_sizes', ['device' => 5, 'additional' => 1]);
    $this->getJson("$base?pool_course_id={$foreignCourse->id}&school_id={$linked->school_id}")->assertNotFound();

    $data = [
        'course_id' => $linkedCourse->id, 'title' => 'Netzwerktest Süd', 'room_plan' => 1,
        'question_counts' => ['device' => 1, 'additional' => 1], 'points' => ['build' => 4, 'device' => 2, 'additional' => 2],
        'start_mode' => 'manual', 'duration_minutes' => 25,
    ];
    $this->postJson($base, $data)->assertNotFound();
    $id = $this->postJson($base, $data + ['school_id' => $linked->school_id])->assertCreated()->json('id');
    $this->getJson($base)->assertOk()->assertJsonPath('tests', []);
    $this->getJson("$base?school_scope=all")->assertOk()->assertJsonPath('tests.0.id', $id);
    $this->postJson(route('admin.teaching-tools.network-tests.start', $id))->assertOk()->assertJsonPath('status', 'running');
    expect(NetworkTest::query()->sole()->owner_id)->toBe($linked->id);
});
