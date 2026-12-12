<?php

use App\Http\Middleware\EnforceImpersonationSession;
use App\Http\Middleware\RestrictRestaurantParentSession;
use App\Models\Import116;
use App\Models\RestaurantSepaMandate;
use App\Models\School;
use App\Models\SchoolTool;
use App\Models\Schoolyear;
use App\Models\User;
use App\Notifications\StandardEmail;
use App\Services\RestaurantSepaReceiptAccess;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Notifications\AnonymousNotifiable;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;
use Lab404\Impersonate\Services\ImpersonateManager;
use Laravel\Fortify\Contracts\TwoFactorAuthenticationProvider;
use Laravel\Fortify\Fortify;
use PragmaRX\Google2FA\Google2FA;
use Spatie\Permission\Models\Role;
use Tests\Support\SepaArchiveFixture;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    Notification::fake();
    $this->school = School::factory()->create();
    Role::firstOrCreate(['name' => 'lunch_user', 'guard_name' => 'web']);
    $this->owner = User::factory()->create(['school_id' => $this->school->id]);
    $this->owner->assignRole('lunch_user');
    $this->owner->forceFill([
        'is_2fa' => true,
        'email_2fa' => 'receipt-factor@example.test',
        'email_2fa_verified_at' => now(),
    ])->save();
    $this->mandate = RestaurantSepaMandate::query()->create([
        'user_id' => $this->owner->id,
        'school_id' => $this->school->id,
        'flow_uuid' => (string) Str::uuid(),
        'status' => 'confirmed',
        'confirmed_at' => now(),
        'iban' => 'AT611904300234573201',
        'account_holder_name' => 'Testkontoinhaber',
    ]);
    $this->receiptUrl = RestaurantSepaReceiptAccess::url($this->mandate);
});

it('keeps a signed restaurant receipt restricted to the active direct owner and its expiry', function (): void {
    $this->get($this->receiptUrl)->assertOk()->assertSee('eigenen Restaurant-Konto')->assertDontSee('Testkontoinhaber');
    $other = User::factory()->create(['school_id' => $this->school->id]);
    $other->assignRole('lunch_user');
    $this->actingAs($other, 'web')->get($this->receiptUrl)->assertNotFound();

    $year = Schoolyear::factory()->create(['school_id' => $this->school->id]);
    SchoolTool::factory()->create(['school_id' => $this->school->id, 'active_schoolyear_id' => $year->id]);
    $parentEmail = 'receipt-parent@example.test';
    Import116::factory()->forSchool($this->school)->create([
        'schoolyear_id' => $year->id,
        'user_id' => $this->owner->id,
        'email' => $this->owner->email,
        'mother_email' => $parentEmail,
    ]);

    $this->actingAs($this->owner, 'web')
        ->withSession([
            RestrictRestaurantParentSession::SESSION_KEY => $this->owner->id,
            'restaurant.parent_email' => $parentEmail,
        ])
        ->get($this->receiptUrl)->assertForbidden();
    $this->app['session']->forget(RestrictRestaurantParentSession::SESSION_KEY);
    $this->withoutMiddleware(EnforceImpersonationSession::class);
    $impersonationKey = app(ImpersonateManager::class)->getSessionKey();
    $this->withSession([$impersonationKey => $other->id])->get($this->receiptUrl)->assertForbidden();
});

it('rejects expired links and lets the owner obtain a new one without exposing the PDF', function (): void {
    $this->actingAs($this->owner, 'web');
    $this->get('/homepage/restaurant/sepa/receipt/'.$this->mandate->flow_uuid)->assertForbidden();
    $this->travel(8)->days();
    $this->get($this->receiptUrl)->assertForbidden();
    $renewed = $this->get('/homepage/restaurant/sepa/receipt')->assertRedirect()->headers->get('location');
    expect($renewed)->not->toBe($this->receiptUrl);
    $this->get($renewed)->assertOk()->assertHeader('referrer-policy', 'no-referrer')->assertDontSee('Testkontoinhaber');
});

it('opens only a protected non-downloadable preview after a single-use mailbox code', function (): void {
    $this->actingAs($this->owner, 'web');
    $this->post($this->receiptUrl, ['action' => 'send-code', 'password' => 'incorrect'])->assertUnprocessable();
    Notification::assertNothingSent();
    $this->post($this->receiptUrl, ['password' => 'password'])->assertUnprocessable();
    $this->travel(61)->seconds();
    $issued = $this->post($this->receiptUrl, ['action' => 'send-code', 'password' => 'password'])->assertOk();
    carryAdminSessionCookie($this, $issued);
    $code = null;
    Notification::assertSentOnDemand(StandardEmail::class, function (StandardEmail $notification, array $channels, object $notifiable) use (&$code): bool {
        $code = $notification->data['token_2fa'];

        return $notifiable->routes['mail'] === $this->owner->email_2fa && $notification->attachments === null;
    });

    $input = ['password' => 'password', 'code' => $code];
    $this->post($this->receiptUrl, $input + ['action' => 'download'])->assertUnprocessable();
    $this->post($this->receiptUrl, $input + ['operation' => 'archive'])->assertUnprocessable();
    $preview = $this->post($this->receiptUrl, $input)
        ->assertOk()->assertHeaderMissing('content-disposition')->assertHeader('referrer-policy', 'no-referrer')
        ->assertSee('Testkontoinhaber')->assertSee('sandbox', false)->assertSee('data-expires-in="90"', false)
        ->assertDontSee('download=', false)->assertDontSee('%PDF-');
    expect($preview->headers->get('cache-control'))->toContain('private', 'no-store');
    $this->post($this->receiptUrl, ['password' => 'password', 'code' => $code])->assertUnprocessable();
});

it('delivers an encrypted archive with its fresh key outside all URLs only after an archive confirmation', function (): void {
    $this->actingAs($this->owner, 'web');
    $issued = $this->post($this->receiptUrl, ['action' => 'send-code', 'password' => 'password', 'operation' => 'archive'])->assertOk();
    carryAdminSessionCookie($this, $issued);
    $code = null;
    Notification::assertSentOnDemand(StandardEmail::class, function (StandardEmail $notification) use (&$code): bool {
        return is_string($code = $notification->data['token_2fa']);
    });

    $this->post($this->receiptUrl, ['password' => 'password', 'code' => $code])->assertUnprocessable();
    $input = ['password' => 'password', 'code' => $code, 'operation' => 'archive'];
    $response = $this->post($this->receiptUrl, $input)->assertOk()
        ->assertHeaderMissing('content-disposition')->assertHeader('referrer-policy', 'no-referrer')
        ->assertSee('download="SEPA-Mandat.zip"', false)->assertSee('data:application/zip;base64,', false)
        ->assertDontSee('Testkontoinhaber')->assertDontSee('%PDF-');
    $archive = $response->viewData('archive');
    SepaArchiveFixture::readVerifiedPdf($archive['archive'], $archive['key']);
    preg_match_all('/href="([^"]+)"/', $response->getContent(), $links);
    expect(implode(' ', $links[1]))->not->toContain($archive['key'])
        ->and($response->headers->get('cache-control'))->toContain('private', 'no-store');
    $this->post($this->receiptUrl, $input)->assertUnprocessable();
});

it('binds a mailbox confirmation to the particular mandate and browser session', function (): void {
    $this->actingAs($this->owner, 'web');
    $issued = $this->post($this->receiptUrl, ['action' => 'send-code', 'password' => 'password'])->assertOk();
    carryAdminSessionCookie($this, $issued);
    $code = null;
    Notification::assertSentOnDemand(StandardEmail::class, function (StandardEmail $notification) use (&$code): bool {
        return is_string($code = $notification->data['token_2fa']);
    });
    $second = $this->mandate->replicate();
    $second->flow_uuid = (string) Str::uuid();
    $second->save();
    $this->post(RestaurantSepaReceiptAccess::url($second), ['password' => 'password', 'code' => $code])->assertUnprocessable();

    $this->flushSession()->withUnencryptedCookie(config('session.cookie'), '');
    $this->post($this->receiptUrl, ['password' => 'password', 'code' => $code])->assertUnprocessable();
});

it('requires the authenticator for an enrolled account and refuses a mail fallback', function (): void {
    $secret = app(TwoFactorAuthenticationProvider::class)->generateSecretKey();
    $this->owner->forceFill([
        'two_factor_secret' => Fortify::currentEncrypter()->encrypt($secret),
        'two_factor_confirmed_at' => now(),
    ])->save();
    $this->actingAs($this->owner, 'web');
    $this->get($this->receiptUrl)->assertOk()->assertSee('Authenticator-App')->assertDontSee('Code anfordern');
    $this->post($this->receiptUrl, ['action' => 'send-code', 'password' => 'password'])->assertUnprocessable();
    Notification::assertNothingSent();
    $code = (new Google2FA)->getCurrentOtp($secret);
    $this->post($this->receiptUrl, ['password' => 'password', 'code' => $code])
        ->assertOk()->assertSee('Testkontoinhaber')->assertHeaderMissing('content-disposition');
    $this->post($this->receiptUrl, ['password' => 'password', 'code' => $code, 'operation' => 'archive'])
        ->assertUnprocessable();
});

it('denies a secondary address without independent verification', function (): void {
    $this->owner->forceFill(['password' => null])->save();
    $this->actingAs($this->owner, 'web');
    $this->get($this->receiptUrl)->assertStatus(428)->assertSee('ein Kennwort');
    $this->owner->forceFill(['password' => 'password', 'email_2fa_verified_at' => null])->save();
    $this->post($this->receiptUrl, ['action' => 'send-code', 'password' => 'password'])
        ->assertStatus(428)->assertSee('bestätigte zweite E-Mail-Adresse');
    $this->owner->forceFill(['is_2fa' => false, 'email_verified_at' => now()])->save();
    $this->get($this->receiptUrl)->assertStatus(428);
    $this->owner->forceFill(['is_2fa' => true, 'email_2fa_verified_at' => now()])->save();
    config(['schooltool.email_aliases' => [$this->owner->email_2fa => $this->owner->email]]);
    $this->get($this->receiptUrl)->assertStatus(428);
    Notification::assertNothingSent();
});

it('suppresses legacy confirmed mandate attachment notifications already waiting in queue', function (): void {
    $legacy = new StandardEmail(['markdown' => 'spa::mails.homepage.sendSepaMandate'], ['data' => '%PDF-']);
    expect($legacy->shouldSend(new AnonymousNotifiable, 'mail'))->toBeFalse();
});
