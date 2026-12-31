<?php

use App\Http\Middleware\RestrictModuleSession;
use App\Http\Middleware\RestrictStudentsTimetablesImpersonation;
use App\Models\AdminUserChangeAudit;
use App\Models\LicenceModule;
use App\Models\PeerTutoringContact;
use App\Models\PeerTutoringMessage;
use App\Models\PeerTutoringOffer;
use App\Models\PeerTutoringReport;
use App\Models\PeerTutoringSetting;
use App\Models\School;
use App\Models\SchoolTool;
use App\Models\Schoolyear;
use App\Models\User;
use App\Services\ProfileSecurityConfirmation;
use App\Support\UserAdministrationChange;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

uses(RefreshDatabase::class);

function peerTutoringUser(School $school, string $role): User
{
    $user = User::factory()->create([
        'school_id' => $school->id,
        'schoolyear_id' => $school->schoolTool->active_schoolyear_id,
        'is_active' => true,
    ]);
    $user->assignRole(Role::findOrCreate($role, 'web'));

    return $user;
}

function peerTutoringSchool(string $code): School
{
    $school = School::factory()->create(['short_name' => $code, 'is_selectable' => true]);
    $year = Schoolyear::factory()->create(['school_id' => $school->id]);
    SchoolTool::factory()->create([
        'school_id' => $school->id, 'active_schoolyear_id' => $year->id,
        'teaching_visible_user' => true,
        'version_four_features' => ['tutoring_dashboard' => true],
    ]);
    grantSchoolToolLicenceForTests($school, 'Lehrertool');
    grantSchoolToolLicenceForTests($school, LicenceModule::PEER_TUTORING);

    return $school;
}

function startPeerTutoringTakeover(TestCase $test, User $target): void
{
    $actor = peerTutoringUser($target->selectedSchool, 'super_admin');
    $actor->forceFill(['login_second_factor_enabled' => false])->save();
    $test->withCredentials()->withHeader('Origin', config('app.url'));

    carryAdminSessionCookie($test, $test->postJson('/api/admin/login_step_2', ['data' => [
        'email' => $actor->email,
        'school' => ['id' => $actor->school_id],
        'step' => 'LOGIN_ENTER_PASSWORD',
        'password' => 'password',
    ]])->assertOk()->assertJsonPath('step', 'LOGIN_SUCCESS'));
    Auth::forgetGuards();
    carryAdminSessionCookie($test, $test->postJson('/api/admin/impersonation/start', [
        'user_id' => $target->id,
    ])->assertOk());
    Auth::forgetGuards();
}

beforeEach(function () {
    Notification::fake();
    $this->school = peerTutoringSchool('NORD');
    $this->other = peerTutoringSchool('SUED');
    $this->guardian = peerTutoringUser($this->school, 'tutoring_admin');
    $this->provider = peerTutoringUser($this->school, 'student');
    $this->provider->forceFill(['first_name' => 'Anni', 'last_name' => 'Musterkind'])->save();
    $this->requester = peerTutoringUser($this->school, 'student');
    $this->settings = PeerTutoringSetting::create(['school_id' => $this->school->id, 'enabled' => true, 'login_required' => true]);
    $this->data = [
        'subject' => 'Mathematik', 'description' => 'Ich erkläre Brüche mit einfachen Beispielen.',
        'grades' => [2, 3], 'price' => 12.50, 'availability' => 'Dienstag ab 16 Uhr', 'duration_days' => 14,
    ];
    $this->login = fn (User $user) => $this->actingAs($user, 'web')->actingAs($user, 'sanctum');
    $this->offer = function (): PeerTutoringOffer {
        ($this->login)($this->provider)->postJson('/api/nachhilfe/NORD/offers', $this->data)->assertSuccessful();

        return PeerTutoringOffer::sole();
    };
    $this->contact = function (): PeerTutoringContact {
        $offer = ($this->offer)();
        ($this->login)($this->requester)->postJson("/api/nachhilfe/NORD/offers/{$offer->id}/requests")->assertSuccessful();

        return PeerTutoringContact::sole();
    };
});

it('lets admins assign eligible same-school guardians without an extra confirmation and still confirms removal', function () {
    $admin = peerTutoringUser($this->school, 'admin');
    $teacher = peerTutoringUser($this->school, 'teacher');
    $foreign = peerTutoringUser($this->other, 'teacher');
    $url = '/api/admin/nachhilfe';
    $assignmentUrl = "$url/guardians/{$teacher->id}";
    $this->putJson($assignmentUrl, ['assigned' => true])->assertUnauthorized();
    ($this->login)($this->requester)->getJson($url)->assertForbidden();
    ($this->login)($this->guardian)->getJson($url)->assertOk()->assertJsonPath('can_assign', false)
        ->assertJsonPath('student_login_ready', true)
        ->assertJsonMissingPath('guardian_role_id')->assertJsonPath('candidates', [])->assertJsonPath('guardians', []);
    $this->putJson($assignmentUrl, ['assigned' => true])->assertForbidden();
    $this->guardian->removeRole('tutoring_admin');

    $role = ($this->login)($admin)->getJson($url)->assertOk()->assertJsonPath('can_assign', true)
        ->assertJsonPath('has_guardian', false)->assertJsonMissing(['id' => $foreign->id])
        ->assertJsonMissing(['email' => $foreign->email])
        ->assertJsonFragment(['id' => $teacher->id, 'name' => $teacher->full_name, 'email' => $teacher->email])
        ->json('guardian_role_id');
    $this->patchJson("$url/settings", ['enabled' => true, 'login_required' => false])->assertUnprocessable();
    $this->putJson("$url/guardians/{$foreign->id}", ['assigned' => true])->assertNotFound();
    $this->putJson("$url/guardians/{$this->provider->id}", ['assigned' => true])->assertUnprocessable();

    $this->putJson($assignmentUrl, ['assigned' => true])->assertNoContent();
    $account = $teacher->fresh();
    expect($account->hasRole('teacher'))->toBeTrue()
        ->and($account->hasRole('tutoring_admin'))->toBeTrue()
        ->and($account->auth_session_version)->not->toBe($teacher->auth_session_version);
    $this->getJson($url)->assertOk()->assertJsonPath('has_guardian', true)
        ->assertJsonPath('guardians.0.email', $teacher->email);

    $this->putJson($assignmentUrl, ['assigned' => true])->assertNoContent();
    expect($teacher->fresh()->auth_session_version)->toBe($account->auth_session_version);
    $audit = AdminUserChangeAudit::where('actor_id', $admin->id)->where('target_id', $teacher->id)->sole();
    expect($audit->before['roles'])->toBe(['teacher']);
    expect($audit->after['roles'])->toBe(['teacher', 'tutoring_admin']);

    $this->putJson($assignmentUrl, ['assigned' => false])->assertStatus(428);
    expect($teacher->fresh()->hasRole('tutoring_admin'))->toBeTrue();
    confirmSensitiveAdminAction($this, $admin, ProfileSecurityConfirmation::USER_ADMINISTRATION,
        context: UserAdministrationChange::bulkRoles([$teacher->id], [['id' => $role, 'role_check' => 2]]));
    $this->putJson($assignmentUrl, ['assigned' => false])->assertNoContent();
    $account = $teacher->fresh();
    expect($account->hasRole('teacher'))->toBeTrue()
        ->and($account->hasRole('tutoring_admin'))->toBeFalse();
    $this->getJson($url)->assertOk()->assertJsonPath('has_guardian', false);
    expect($this->settings->fresh()->enabled)->toBeFalse();
});

it('limits the entry to the selected, supervised school and obeys the global feature flag', function () {
    $this->getJson('/api/homepage/config?school=NORD')->assertOk()->assertJsonPath('peer_tutoring_enabled', true);
    $this->getJson('/api/homepage/config?school=SUED')->assertOk()->assertJsonPath('peer_tutoring_enabled', false);
    $this->getJson('/api/nachhilfe/SUED')->assertNotFound();
    $this->guardian->forceFill(['is_active' => false])->save();
    $this->getJson('/api/nachhilfe/NORD')->assertNotFound();
    $this->getJson('/api/homepage/config?school=NORD')->assertJsonPath('peer_tutoring_enabled', false);
    $this->guardian->forceFill(['is_active' => true])->save();
    $this->school->schoolTool->update(['version_four_features' => ['tutoring_dashboard' => false]]);
    $this->getJson('/api/nachhilfe/NORD')->assertNotFound();
    ($this->login)($this->guardian)->getJson('/api/admin/nachhilfe')->assertForbidden();
});

it('denies access to the tutoring board and administration without a valid tutoring licence', function (string $status) {
    $licence = moduleLicenceForTests(LicenceModule::PEER_TUTORING);

    match ($status) {
        'unbound' => $licence->moduleBinding()->delete(),
        'missing' => $this->school->licences()->detach($licence->id),
        'expired' => $this->school->licences()->updateExistingPivot($licence->id, ['valid_until' => now()->subDay()->toDateString()]),
    };

    $this->getJson('/api/homepage/config?school=NORD')->assertOk()->assertJsonPath('peer_tutoring_enabled', false);
    $this->getJson('/api/nachhilfe/NORD')->assertNotFound();

    ($this->login)($this->provider)->getJson('/api/homepage/student/user')->assertOk()->assertJsonPath('peer_tutoring_school', null);
    $this->postJson('/api/nachhilfe/NORD/offers', $this->data)->assertNotFound();
    expect(PeerTutoringOffer::count())->toBe(0);

    ($this->login)($this->guardian)->getJson('/api/admin/config')->assertOk()
        ->assertJsonPath('capabilities.tutoring_dashboard', false)
        ->assertJsonMissing(['title' => 'Nachhilfe-Tool']);
    $this->get(route('admin.nachhilfe'))->assertForbidden();
    $this->getJson('/api/admin/nachhilfe')->assertForbidden();
})->with(['unbound', 'missing', 'expired']);

it('keeps guest requests read-only and exposes only anonymous records when the guardian opts in', function () {
    $offer = PeerTutoringOffer::create([
        ...collect($this->data)->except('duration_days')->all(),
        'school_id' => $this->school->id, 'user_id' => $this->provider->id, 'expires_at' => now()->addDay(),
    ]);
    $url = '/api/nachhilfe/NORD';
    $this->getJson($url)->assertOk()->assertJsonPath('requires_login', true)->assertJsonPath('offers', []);
    $this->postJson("$url/offers/{$offer->id}/requests")->assertUnauthorized();
    $this->settings->update(['login_required' => false]);
    $response = $this->getJson($url)->assertOk()->assertJsonPath('authenticated', false)
        ->assertJsonPath('offers.0.subject', 'Mathematik')->assertJsonMissingPath('offers.0.user_id')
        ->assertJsonPath('mine', [])->assertJsonPath('contacts', []);
    expect($response->getContent())->not->toContain($this->provider->email, $this->provider->last_name)
        ->and($response->headers->get('Cache-Control'))->toContain('no-store');
    $this->postJson("$url/offers", $this->data)->assertUnauthorized();
    ($this->login)($this->guardian)->patchJson('/api/admin/nachhilfe/settings', ['enabled' => false, 'login_required' => true])->assertNoContent();
    $this->getJson($url)->assertNotFound();
});

it('keeps pending requests anonymous on both sides and only lets the provider accept once', function () {
    $contact = ($this->contact)();
    $board = '/api/nachhilfe/NORD';
    $offerUrl = "$board/offers/{$contact->offer_id}";
    $url = "$board/requests/{$contact->id}";
    $this->getJson($board)->assertJsonPath('contacts.0.peer', null)->assertJsonPath('contacts.0.role', 'requester')
        ->assertJsonMissingPath('contacts.0.user_id')->assertDontSee($this->provider->email)->assertDontSee('Musterkind');
    $this->getJson("$url/messages")->assertForbidden();
    $this->postJson("$url/messages", ['body' => 'Hallo'])->assertForbidden();
    $this->postJson("$url/review", ['offer_rating' => 3, 'provider_rating' => 5])->assertForbidden();
    $this->patchJson($url, ['status' => 'accepted'])->assertForbidden();
    $this->patchJson($offerUrl, $this->data)->assertForbidden();
    $this->deleteJson($offerUrl)->assertForbidden();
    $this->postJson("$offerUrl/requests")->assertConflict();
    ($this->login)($this->provider)->getJson($board)->assertJsonPath('contacts.0.peer', null)
        ->assertJsonPath('contacts.0.role', 'provider')->assertDontSee($this->requester->email);
    $this->postJson("$offerUrl/requests")->assertForbidden();
    $this->patchJson($url, ['status' => 'pending'])->assertUnprocessable();
    $this->patchJson($url, ['status' => 'accepted'])->assertSuccessful();
    $this->patchJson($url, ['status' => 'accepted'])->assertConflict();
    $this->patchJson($url, ['status' => 'declined'])->assertConflict();
    $this->getJson($board)->assertJsonPath('contacts.0.peer.email', $this->requester->email);
    ($this->login)($this->requester)->getJson($board)->assertJsonPath('contacts.0.peer.email', $this->provider->email);
    expect(PeerTutoringContact::count())->toBe(1);
    Notification::assertNothingSent();
});

it('keeps chat private, encrypts messages, deduplicates retries and ends access on closure', function () {
    $contact = ($this->contact)();
    $url = "/api/nachhilfe/NORD/requests/{$contact->id}";
    ($this->login)($this->provider)->patchJson($url, ['status' => 'accepted'])->assertSuccessful();
    $message = ['body' => 'Passt 16 Uhr in der Bibliothek?', 'client_id' => (string) Str::uuid()];
    $this->postJson("$url/messages", $message)->assertCreated();
    $this->postJson("$url/messages", $message)->assertOk();
    $this->postJson("$url/messages", [...$message, 'body' => 'Anderer Inhalt'])->assertConflict();
    expect(PeerTutoringMessage::sole()->getRawOriginal('body'))->not->toContain($message['body']);
    ($this->login)($this->requester)->getJson("$url/messages")->assertOk()
        ->assertJsonPath('messages.0.body', $message['body'])->assertJsonPath('messages.0.mine', false);
    $this->postJson("$url/messages", ['body' => 'Gerne!'])->assertCreated();
    $this->getJson("$url/messages?before=".PeerTutoringMessage::max('id'))->assertJsonCount(1, 'messages');
    $bystander = peerTutoringUser($this->school, 'student');
    ($this->login)($bystander)->getJson("$url/messages")->assertNotFound();
    $this->postJson("$url/messages", ['body' => 'Nein'])->assertNotFound();
    $this->getJson('/api/nachhilfe/NORD')->assertJsonPath('contacts', [])->assertDontSee($this->provider->email);
    ($this->login)($this->guardian)->getJson('/api/admin/nachhilfe')->assertOk()
        ->assertDontSee('Bibliothek')->assertDontSee($this->provider->email)->assertDontSee($this->requester->email);
    $this->getJson("$url/messages")->assertForbidden();
    ($this->login)($this->requester)->patchJson($url, ['status' => 'closed'])->assertSuccessful();
    $this->getJson("$url/messages")->assertForbidden();
    ($this->login)($this->provider)->postJson("$url/messages", $message)->assertForbidden();
    $this->getJson('/api/nachhilfe/NORD')->assertJsonPath('contacts.0.peer', null);
    $this->patchJson($url, ['status' => 'accepted'])->assertConflict();
});

it('separates provider and listing ratings and prevents repeat or self reviews', function () {
    $contact = ($this->contact)();
    $url = "/api/nachhilfe/NORD/requests/{$contact->id}";
    $review = ['offer_rating' => 3, 'provider_rating' => 5];
    ($this->login)($this->provider)->patchJson($url, ['status' => 'accepted'])->assertSuccessful();
    $this->postJson("$url/review", $review)->assertForbidden();
    $this->postJson('/api/nachhilfe/NORD/offers', [...$this->data, 'subject' => 'Geometrie'])->assertCreated();
    ($this->login)($this->requester)->patchJson($url, ['status' => 'closed'])->assertSuccessful();
    $this->postJson("$url/review", $review)->assertForbidden();
    $this->putJson("$url/confirmation")->assertOk();
    $this->postJson("$url/review", [...$review, 'offer_rating' => 6])->assertUnprocessable();
    $this->postJson("$url/review", $review)->assertSuccessful();
    $this->postJson("$url/review", $review)->assertConflict();
    $this->getJson('/api/nachhilfe/NORD')->assertJsonPath('offers.0.subject', 'Geometrie')
        ->assertJsonPath('offers.0.rating', null)->assertJsonPath('offers.0.provider_rating', 5)
        ->assertJsonPath('offers.1.rating', 3)->assertJsonPath('offers.1.rating_count', 1)
        ->assertJsonPath('contacts.0.reviewed', true)->assertJsonPath('contacts.0.can_review', false);
});

it('gives each reviewer equal weight across subjects without changing the individual offer scores', function () {
    $offer = ($this->offer)();
    $another = $offer->replicate();
    $another->subject = 'Physik';
    $another->save();
    $peer = peerTutoringUser($this->school, 'student');
    foreach ([[$offer, $this->requester, 3], [$another, $this->requester, 5], [$offer, $peer, 1]] as [$listing, $reviewer, $stars]) {
        $listing->contacts()->create([
            'user_id' => $reviewer->id, 'status' => 'accepted', 'accepted_at' => now(),
            'offer_rating' => $stars, 'provider_rating' => $stars,
        ]);
    }

    $this->getJson('/api/nachhilfe/NORD')->assertOk()
        ->assertJsonPath('offers.0.rating', 5)->assertJsonPath('offers.1.rating', 2)
        ->assertJsonPath('offers.0.provider_rating', 2.5)->assertJsonPath('offers.1.provider_rating_count', 2);
    $another->update(['hidden_at' => now()]);
    $this->getJson('/api/nachhilfe/NORD')->assertOk()->assertJsonCount(1, 'offers')
        ->assertJsonPath('offers.0.provider_rating', 2);
});

it('counts only mutually confirmed duos and keeps appreciation private and optional', function () {
    $board = '/api/nachhilfe/NORD';
    $this->settings->update(['login_required' => false]);
    $this->getJson("$board?progress=1")->assertOk()->assertJsonMissingPath('progress')->assertJsonMissingPath('theme');
    $contact = ($this->contact)();
    $url = "$board/requests/{$contact->id}";
    $this->putJson("$url/confirmation")->assertForbidden();
    ($this->login)($this->provider)->patchJson($url, ['status' => 'accepted'])->assertSuccessful();
    ($this->login)(peerTutoringUser($this->school, 'student'))->putJson("$url/confirmation")->assertNotFound();
    ($this->login)(peerTutoringUser($this->other, 'student'))->putJson("$url/confirmation")->assertForbidden();
    ($this->login)($this->requester)->getJson($board)->assertJsonMissingPath('progress')
        ->assertJsonPath('contacts.0.can_confirm', true)->assertJsonPath('contacts.0.can_review', false);
    $this->putJson("$url/confirmation", ['points' => 500, 'provider_confirmed_at' => now()])->assertOk();
    $time = $contact->fresh()->requester_confirmed_at;
    $this->travel(2)->minutes();
    $this->putJson("$url/confirmation")->assertOk();
    expect($contact->fresh()->requester_confirmed_at->equalTo($time))->toBeTrue();
    $this->getJson("$board?progress=1")->assertJsonPath('progress.points', 0)
        ->assertJsonPath('contacts.0.confirmed_by_me', true)->assertJsonPath('contacts.0.confirmed_by_peer', false)
        ->assertJsonPath('contacts.0.can_review', true)->assertJsonPath('contacts.0.can_confirm', false);
    $review = ['offer_rating' => 3, 'provider_rating' => 4];
    foreach ([['clear', 'clear'], ['personal message'], ['prepared', 'patient', 'clear', 'motivating']] as $tags) {
        $this->postJson("$url/review", [...$review, 'feedback_tags' => $tags])->assertUnprocessable();
    }
    $this->postJson("$url/review", [...$review, 'feedback_tags' => ['patient', 'clear']])->assertOk();
    ($this->login)($this->provider)->getJson("$board?progress=1")->assertJsonPath('progress.thanks.clear', 0)
        ->assertJsonPath('contacts.0.confirmed_by_peer', true);
    $this->putJson("$url/confirmation")->assertOk();
    $this->getJson("$board?progress=1")->assertJsonPath('progress.points', 10)
        ->assertJsonPath('progress.thanks.clear', 1)->assertJsonPath('progress.thanks.patient', 1)
        ->assertJsonPath('progress.helped', 1)->assertJsonPath('progress.learned', 0)
        ->assertJsonMissingPath('contacts.0.feedback_tags')->assertJsonMissingPath('offers.0.points');
    ($this->login)($this->requester)->getJson("$board?progress=1")->assertJsonPath('progress.points', 10)
        ->assertJsonPath('progress.learned', 1)->assertJsonPath('progress.thanks.clear', 0);
    ($this->login)($this->guardian)->getJson('/api/admin/nachhilfe?progress=1')->assertJsonMissingPath('progress')
        ->assertJsonMissingPath('offers.0.feedback_tags');
});

it('counts the same pair only once across roles and recalculates rewards after moderation', function () {
    $board = '/api/nachhilfe/NORD';
    $contact = ($this->contact)();
    $confirmed = ['status' => 'closed', 'accepted_at' => now(), 'provider_confirmed_at' => now(), 'requester_confirmed_at' => now()];
    $contact->forceFill($confirmed)->save();
    $otherOffer = $contact->offer->replicate();
    $otherOffer->user_id = $this->requester->id;
    $otherOffer->save();
    $otherOffer->contacts()->create(['user_id' => $this->provider->id])->forceFill($confirmed)->save();
    ($this->login)($this->provider)->getJson("$board?progress=1")->assertJsonPath('progress.points', 10)
        ->assertJsonPath('progress.duos', 1)->assertJsonPath('progress.helped', 1)->assertJsonPath('progress.learned', 1);
    $this->putJson("$board/design", ['theme' => 'spark', 'points' => 500])->assertForbidden();
    $this->putJson("$board/design", ['theme' => 'unknown'])->assertUnprocessable();

    $second = peerTutoringUser($this->school, 'student');
    $contact->offer->contacts()->create(['user_id' => $second->id])->forceFill($confirmed)->save();
    $this->getJson("$board?progress=1")->assertJsonPath('progress.points', 20);
    $selection = $this->withHeader('Origin', config('app.url'))->putJson("$board/design", ['theme' => 'spark'])
        ->assertOk()->assertJsonPath('theme', 'spark');
    carryAdminSessionCookie($this, $selection);
    $this->getJson($board)->assertJsonPath('theme', 'spark')->assertJsonMissingPath('progress');
    ($this->login)($this->requester)->getJson($board)->assertJsonPath('theme', 'original');
    $contact->offer->update(['hidden_at' => now()]);
    ($this->login)($this->provider)->getJson("$board?progress=1")->assertJsonPath('progress.points', 10)
        ->assertJsonPath('theme', 'original');
    $this->requester->forceFill(['is_active' => false])->save();
    $this->getJson("$board?progress=1")->assertJsonPath('progress.points', 0);
});

it('enforces expiry and rejects stale invitations even after renewal', function () {
    $contact = ($this->contact)();
    $path = "/api/nachhilfe/NORD/offers/{$contact->offer_id}";
    $this->travel(15)->days();
    $this->getJson('/api/nachhilfe/NORD')->assertJsonPath('offers', []);
    $this->postJson("$path/requests")->assertNotFound();
    ($this->login)($this->provider)->getJson('/api/nachhilfe/NORD')->assertJsonPath('mine.0.status', 'expired');
    $this->patchJson("/api/nachhilfe/NORD/requests/{$contact->id}", ['status' => 'accepted'])->assertConflict();
    $this->patchJson($path, [...$this->data, 'duration_days' => 7, 'price' => 0])->assertSuccessful();
    expect($contact->fresh()->status)->toBe('declined');
    $this->getJson('/api/nachhilfe/NORD')->assertJsonPath('offers.0.price', 0);
    $this->deleteJson($path)->assertSuccessful();
    $this->getJson('/api/nachhilfe/NORD')->assertJsonPath('mine.0.status', 'closed')->assertJsonPath('offers', []);
    ($this->login)($this->requester)->postJson("/api/nachhilfe/NORD/requests/{$contact->id}/review", [
        'offer_rating' => 1, 'provider_rating' => 1,
    ])->assertForbidden();
});

it('preserves the regular student sign-in through the board and clears it on logout', function () {
    $login = $this->withHeader('Origin', config('app.url'))->postJson('/api/homepage/student/login_step_password', [
        'type' => 'login_with_password',
        'email' => $this->provider->email,
        'password' => 'password',
        'school_id' => $this->school->id,
        'schoolyear_id' => $this->school->schoolTool->active_schoolyear_id,
    ])->assertOk()->assertJsonPath('status', 'login_ok');
    carryAdminSessionCookie($this, $login);
    Auth::forgetGuards();
    $this->getJson('/api/nachhilfe/NORD')->assertOk()->assertJsonPath('authenticated', true)
        ->assertJsonPath('is_impersonating', false);
    $this->postJson('/api/nachhilfe/NORD/offers', $this->data)->assertCreated();
    $this->postJson('/api/homepage/logout')->assertSuccessful();
    Auth::forgetGuards();
    $this->getJson('/api/nachhilfe/NORD')->assertOk()->assertJsonPath('authenticated', false)->assertJsonPath('offers', []);
});

it('allows the normal student session and rejects other module sessions and identities', function () {
    $this->withHeader('Origin', config('app.url'));
    ($this->login)($this->provider)->withSession([RestrictModuleSession::SESSION_KEY => RestrictModuleSession::TEACHING]);
    $this->get('/homepage/nachhilfe?school=NORD')->assertOk()->assertViewIs('homepage');
    $this->getJson('/api/homepage/student/user')->assertOk()->assertJsonPath('peer_tutoring_school', 'NORD');
    $this->getJson('/api/nachhilfe/NORD')->assertOk()->assertJsonPath('authenticated', true);
    $this->postJson('/api/nachhilfe/NORD/offers', $this->data)->assertCreated();
    $this->getJson('/api/admin/nachhilfe')->assertForbidden();
    foreach ([RestrictModuleSession::RESTAURANT, RestrictModuleSession::STUDENTS_TIMETABLES] as $module) {
        $this->withSession([RestrictModuleSession::SESSION_KEY => $module])
            ->postJson('/api/nachhilfe/NORD/offers', $this->data)->assertForbidden();
    }
    $this->flushSession();
    ($this->login)(peerTutoringUser($this->school, 'teacher'))->postJson('/api/nachhilfe/NORD/offers', $this->data)->assertForbidden();
    ($this->login)(peerTutoringUser($this->other, 'student'))->getJson('/api/nachhilfe/NORD')
        ->assertJsonPath('authenticated', false)->assertJsonPath('requires_account_switch', true)
        ->assertJsonPath('is_impersonating', false)->assertJsonPath('offers', []);
    $this->postJson('/api/nachhilfe/NORD/offers', $this->data)->assertForbidden();
    expect(PeerTutoringOffer::count())->toBe(1);
});

it('allows a global takeover to use tutoring as the active student of the selected school', function () {
    $offer = PeerTutoringOffer::create([
        ...collect($this->data)->except('duration_days')->all(),
        'school_id' => $this->school->id, 'user_id' => $this->provider->id, 'expires_at' => now()->addDay(),
    ]);
    $contact = $offer->contacts()->create([
        'user_id' => $this->requester->id, 'accepted_at' => now(), 'status' => 'accepted',
    ]);
    peerTutoringUser($this->other, 'tutoring_admin');
    PeerTutoringSetting::create(['school_id' => $this->other->id, 'enabled' => true, 'login_required' => true]);

    startPeerTutoringTakeover($this, $this->provider);

    $this->getJson('/api/homepage/student/user')->assertOk()->assertJsonPath('peer_tutoring_school', 'NORD');
    $this->getJson('/api/nachhilfe/NORD?progress=1')->assertOk()->assertJsonPath('is_impersonating', true)
        ->assertJsonPath('authenticated', true)->assertJsonPath('requires_account_switch', false)
        ->assertJsonPath('mine.0.id', $offer->id)->assertJsonPath('contacts.0.id', $contact->id);
    $messages = "/api/nachhilfe/NORD/requests/{$contact->id}/messages";
    $this->postJson($messages, ['body' => 'Passt Dienstag noch?'])->assertCreated();
    $this->getJson($messages)->assertOk()->assertJsonPath('messages.0.body', 'Passt Dienstag noch?')
        ->assertJsonPath('messages.0.mine', true);
    expect($contact->messages()->sole()->user_id)->toBe($this->provider->id);

    $created = $this->postJson('/api/nachhilfe/NORD/offers', [...$this->data, 'subject' => 'Physik'])->assertCreated();
    expect(PeerTutoringOffer::findOrFail($created->json('id'))->user_id)->toBe($this->provider->id);

    $this->getJson('/api/nachhilfe/SUED')->assertOk()->assertJsonPath('authenticated', false)
        ->assertJsonPath('requires_account_switch', true)->assertJsonPath('contacts', []);
    $this->postJson('/api/nachhilfe/SUED/offers', $this->data)->assertForbidden();
});

it('does not grant tutoring access to a teacher through global takeover', function () {
    startPeerTutoringTakeover($this, peerTutoringUser($this->school, 'teacher'));

    $this->getJson('/api/nachhilfe/NORD')->assertOk()->assertJsonPath('is_impersonating', true)
        ->assertJsonPath('authenticated', false)->assertJsonPath('requires_account_switch', true);
    $this->postJson('/api/nachhilfe/NORD/offers', $this->data)->assertForbidden();
    expect(PeerTutoringOffer::count())->toBe(0);
});

it('still rejects a SEPP-scoped takeover even when the target is otherwise eligible for tutoring', function () {
    startPeerTutoringTakeover($this, $this->provider);
    $this->withSession([RestrictStudentsTimetablesImpersonation::SESSION_KEY => true]);

    $this->getJson('/api/nachhilfe/NORD')->assertForbidden()
        ->assertJsonPath('message', 'Diese Benutzer-Übernahme ist auf SEPP beschränkt.');
    $this->postJson('/api/nachhilfe/NORD/offers', $this->data)->assertForbidden();
    expect(PeerTutoringOffer::count())->toBe(0);
});

it('does not expose a student identity through a verified parent session', function () {
    ($this->login)($this->provider)->withHeader('Origin', config('app.url'))->withSession([
        'student_parent_access' => [
            'school_id' => $this->school->id,
            'schoolyear_id' => $this->school->schoolTool->active_schoolyear_id,
            'verified_at' => now()->timestamp,
            'expires_at' => now()->addHour()->timestamp,
        ],
    ]);
    $this->getJson('/api/nachhilfe/NORD')->assertOk()->assertJsonPath('authenticated', false)
        ->assertJsonPath('requires_account_switch', true)->assertJsonPath('contacts', []);
    $this->postJson('/api/nachhilfe/NORD/offers', $this->data)->assertForbidden();
});

it('filters identifying information, validates duration and prices and ignores forged owner fields', function () {
    $path = '/api/nachhilfe/NORD/offers';
    ($this->login)($this->provider);
    foreach ([
        ['description' => 'Kontakt unter test@example.invalid'],
        ['subject' => 'Mathe mit Anni'],
        ['availability' => 'Abends 0664 123 456 78'],
        ['description' => 'Schau auf https://example.invalid'],
        ['grades' => [3, 3]],
        ['price' => -5],
        ['duration_days' => 999],
    ] as $invalid) {
        $this->postJson($path, [...$this->data, ...$invalid])->assertUnprocessable();
    }
    $this->postJson($path, [
        ...$this->data, 'availability' => '14:30–16:00', 'user_id' => $this->requester->id,
        'school_id' => $this->other->id, 'expires_at' => now()->addYear(), 'hidden_at' => now(),
    ])->assertCreated();
    $this->postJson($path, [...$this->data, 'availability' => '14:30–16:00'])->assertConflict();
    $offer = PeerTutoringOffer::sole();
    expect($offer->school_id)->toBe($this->school->id)->and($offer->user_id)->toBe($this->provider->id)
        ->and($offer->hidden_at)->toBeNull()->and($offer->expires_at->isSameDay(now()->addDays(14)))->toBeTrue();
});

it('keeps moderation, reports, offers and conversations inside their school', function () {
    $contact = ($this->contact)();
    $offerId = $contact->offer_id;
    $admin = '/api/admin/nachhilfe';
    $this->postJson("/api/nachhilfe/NORD/offers/$offerId/reports", ['reason' => 'Preis irreführend'])->assertCreated();
    $report = PeerTutoringReport::sole();
    $this->patchJson("$admin/offers/$offerId", ['hidden' => true])->assertForbidden();
    $otherGuardian = peerTutoringUser($this->other, 'tutoring_admin');
    PeerTutoringSetting::create(['school_id' => $this->other->id, 'enabled' => true, 'login_required' => false]);
    ($this->login)($otherGuardian)->getJson($admin)->assertOk()->assertJsonPath('offers', []);
    $this->patchJson("$admin/offers/$offerId", ['hidden' => true])->assertNotFound();
    $this->patchJson("$admin/reports/{$report->id}")->assertNotFound();
    ($this->login)(peerTutoringUser($this->other, 'student'))->getJson('/api/nachhilfe/SUED')->assertJsonPath('offers', []);
    $this->postJson("/api/nachhilfe/SUED/offers/$offerId/requests")->assertNotFound();
    $this->getJson("/api/nachhilfe/SUED/requests/{$contact->id}/messages")->assertNotFound();
    ($this->login)($this->guardian)->getJson($admin)->assertJsonPath('offers.0.reports.0.reason', 'Preis irreführend')
        ->assertJsonMissingPath('offers.0.reports.0.user_id');
    $this->patchJson("$admin/offers/$offerId", ['hidden' => true])->assertNoContent();
    $this->patchJson("$admin/reports/{$report->id}")->assertNoContent();
    expect($report->fresh()->resolved_at)->not->toBeNull();
    ($this->login)($this->requester)->getJson('/api/nachhilfe/NORD')->assertJsonPath('offers', [])->assertJsonPath('contacts', []);
    ($this->login)($this->provider)->patchJson("/api/nachhilfe/NORD/offers/$offerId", $this->data)->assertForbidden();
    $this->patchJson("/api/nachhilfe/NORD/requests/{$contact->id}", ['status' => 'accepted'])->assertNotFound();
    ($this->login)($this->guardian)->patchJson("$admin/offers/$offerId", ['hidden' => false])->assertNoContent();
    ($this->login)($this->requester)->getJson('/api/nachhilfe/NORD')->assertJsonPath('offers.0.id', $offerId);
});
