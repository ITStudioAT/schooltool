<?php

use App\Models\Licence;
use App\Models\RestaurantSepaMandate;
use App\Models\School;
use App\Models\SchoolLicence;
use App\Models\SchoolTool;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Fortify\Contracts\TwoFactorAuthenticationProvider;
use Laravel\Fortify\Fortify;
use PragmaRX\Google2FA\Google2FA;
use Spatie\Permission\Models\Role;
use Tests\Support\SepaArchiveFixture;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    collect(['admin', 'lunch_admin', 'lunch_user'])->each(function (string $role): void {
        Role::firstOrCreate([
            'name' => $role,
            'guard_name' => 'web',
        ]);
    });

    $this->school = School::factory()->create();
    $licence = Licence::query()->create([
        'name' => 'Restaurant',
        'long_name' => 'Restaurant',
    ]);
    SchoolLicence::query()->create([
        'school_id' => $this->school->id,
        'licence_id' => $licence->id,
        'valid_until' => now()->addYear(),
    ]);
    SchoolTool::query()->create([
        'school_id' => $this->school->id,
        'restaurant_visible_admin' => true,
    ]);

    $this->admin = User::factory()->create([
        'school_id' => $this->school->id,
        'schoolyear_id' => null,
    ]);
    $this->admin->assignRole('admin');
});

test('requires a target- and operation-bound proof for a private SEPA preview and retires the PDF route', function (): void {
    $user = User::factory()->create([
        'school_id' => $this->school->id,
        'schoolyear_id' => null,
        'first_name' => 'Anna',
        'last_name' => 'Mittag',
        'email' => 'anna.mittag@example.test',
        'sepa_at' => now(),
    ]);
    $user->assignRole('lunch_user');

    $mandate = RestaurantSepaMandate::query()->create([
        'user_id' => $user->id,
        'school_id' => $this->school->id,
        'flow_uuid' => 'flow-register-uuid-002',
        'status' => 'completed',
        'entry_point' => 'register',
        'account_holder_name' => 'Anna Mittag',
        'address_line' => 'Musterweg 1, 5020 Salzburg',
        'iban' => 'AT611904300234573201',
        'bic' => 'BKAUATWW',
        'child_entries' => [
            [
                'name' => 'Lena Mittag',
                'schoolclass' => '3A',
            ],
        ],
        'sepa_payee_snapshot' => '<p>Zahlungsempfänger</p>',
        'sepa_mandate_text_snapshot' => '<p>Mandatstext</p>',
        'accepted_at' => now()->subDay(),
        'confirmed_at' => now()->subDay(),
        'completed_at' => now(),
    ]);

    $operator = $this->admin;
    $operator->syncRoles(['lunch_admin']);
    $secret = app(TwoFactorAuthenticationProvider::class)->generateSecretKey();
    $operator->forceFill([
        'two_factor_secret' => Fortify::currentEncrypter()->encrypt($secret),
        'two_factor_confirmed_at' => now(),
    ])->save();
    $this->actingAs($operator, 'web');
    $base = "/api/admin/restaurant/sepa-users/{$mandate->flow_uuid}";
    $this->getJson("$base/print")->assertNotFound();
    $this->postJson("$base/preview")->assertStatus(428);
    $code = (new Google2FA)->getCurrentOtp($secret);
    $confirmation = [
        'purpose' => 'sepa-export', 'password' => 'password',
        'context' => ['flow_uuid' => $mandate->flow_uuid, 'operation' => 'preview'],
    ];
    $this->postJson('/api/admin/users/confirm-security', $confirmation)
        ->assertOk()->assertJson(['confirmed' => false, 'factor' => 'authenticator']);
    $this->postJson('/api/admin/users/confirm-security', $confirmation + ['code' => $code])
        ->assertOk()->assertJsonPath('confirmed', true);

    $other = $mandate->replicate();
    $other->flow_uuid = 'different-mandate';
    $other->save();
    $this->postJson("/api/admin/restaurant/sepa-users/{$other->flow_uuid}/preview")->assertStatus(428);
    $this->postJson("$base/archive")->assertStatus(428);
    $this->getJson("$base/print")->assertNotFound();
    $preview = $this->postJson("$base/preview")
        ->assertSuccessful()
        ->assertJsonPath('expires_in', 90)
        ->assertHeaderMissing('content-disposition')
        ->assertHeader('referrer-policy', 'no-referrer')
        ->assertHeader('x-content-type-options', 'nosniff');
    expect($preview->json('preview'))->toContain('Anna Mittag', 'SEPA-Lastschriftmandat', 'default-src')
        ->not->toContain('%PDF-')
        ->and($preview->headers->get('cache-control'))->toContain('private', 'no-store');
    $this->postJson("$base/preview")->assertStatus(428);

    $currentSchool = School::factory()->create(['long_name' => 'Current School Synthetic']);
    $user->forceFill(['school_id' => $currentSchool->id, 'email' => 'current.school@example.test'])->save();
    $user->forceFill(['sepa_at' => now()])->save();
    $this->postJson("$base/preview")->assertNotFound();
    $this->getJson('/api/admin/restaurant/sepa-users')->assertOk()->assertJsonCount(0, 'data');
});

test('permits a deliberate protected export only as an independently readable AES-256 ZIP', function (): void {
    $user = User::factory()->create(['school_id' => $this->school->id, 'schoolyear_id' => null, 'sepa_at' => now()]);
    $user->assignRole('lunch_user');
    $mandate = RestaurantSepaMandate::query()->create([
        'user_id' => $user->id, 'school_id' => $this->school->id, 'flow_uuid' => 'flow-archive-test',
        'status' => 'completed', 'entry_point' => 'register', 'account_holder_name' => 'Synthetic Archive Holder',
        'confirmed_at' => now(), 'completed_at' => now(),
    ]);
    $secret = app(TwoFactorAuthenticationProvider::class)->generateSecretKey();
    $this->admin->forceFill([
        'two_factor_secret' => Fortify::currentEncrypter()->encrypt($secret),
        'two_factor_confirmed_at' => now(),
    ])->save();
    $this->actingAs($this->admin, 'web');
    $base = "/api/admin/restaurant/sepa-users/{$mandate->flow_uuid}";
    $this->postJson("$base/archive")->assertStatus(428);
    $confirmation = [
        'purpose' => 'sepa-export', 'password' => 'password', 'code' => (new Google2FA)->getCurrentOtp($secret),
        'context' => ['flow_uuid' => $mandate->flow_uuid, 'operation' => 'archive'],
    ];
    $this->postJson('/api/admin/users/confirm-security', $confirmation)->assertOk()->assertJsonPath('confirmed', true);
    $this->postJson("$base/preview")->assertStatus(428);
    $response = $this->postJson("$base/archive")->assertOk()
        ->assertJsonPath('filename', 'SEPA-Mandat.zip')->assertJsonPath('expires_in', 90)
        ->assertHeaderMissing('content-disposition')->assertHeader('referrer-policy', 'no-referrer')
        ->assertDontSee('Synthetic Archive Holder')->assertDontSee('%PDF-');
    expect($response->headers->get('cache-control'))->toContain('private', 'no-store');
    SepaArchiveFixture::readVerifiedPdf($response->json('archive'), $response->json('key'));
    $this->postJson("$base/archive")->assertStatus(428);
});

test('restaurant sepa users endpoint paginates completed mandates', function (): void {
    collect(range(1, 31))->each(function (int $index): void {
        $suffix = str_pad((string) $index, 2, '0', STR_PAD_LEFT);
        $user = User::factory()->create([
            'school_id' => $this->school->id,
            'schoolyear_id' => null,
            'first_name' => "Vorname {$suffix}",
            'last_name' => "Nachname {$suffix}",
            'email' => "sepa{$suffix}@example.test",
            'sepa_at' => now(),
        ]);
        $user->assignRole('lunch_user');

        RestaurantSepaMandate::query()->create([
            'user_id' => $user->id,
            'school_id' => $this->school->id,
            'flow_uuid' => "flow-uuid-{$suffix}",
            'status' => 'completed',
            'entry_point' => $index % 2 === 0 ? 'login' : 'register',
            'account_holder_name' => "Vorname {$suffix} Nachname {$suffix}",
            'address_line' => 'Musterweg 1, 5020 Salzburg',
            'iban' => 'AT611904300234573201',
            'bic' => 'BKAUATWW',
            'child_entries' => [],
            'sepa_payee_snapshot' => '<p>Zahlungsempfänger</p>',
            'sepa_mandate_text_snapshot' => '<p>Mandatstext</p>',
            'accepted_at' => now()->subMinutes($index + 2),
            'confirmed_at' => now()->subMinutes($index + 1),
            'completed_at' => now()->subMinutes($index),
        ]);
    });

    $this->actingAs($this->admin, 'sanctum')
        ->get('/api/admin/restaurant/sepa-users')
        ->assertSuccessful()
        ->assertJsonPath('meta.current_page', 1)
        ->assertJsonPath('meta.last_page', 2)
        ->assertJsonPath('meta.per_page', config('schooltool.pagination'))
        ->assertJsonPath('meta.total', 31)
        ->assertJsonPath('meta.from', 1)
        ->assertJsonPath('meta.to', 30)
        ->assertJsonCount(30, 'data')
        ->assertJsonPath('data.0.flow_uuid', 'flow-uuid-01');

    $this->actingAs($this->admin, 'sanctum')
        ->get('/api/admin/restaurant/sepa-users?page=2')
        ->assertSuccessful()
        ->assertJsonPath('meta.current_page', 2)
        ->assertJsonPath('meta.last_page', 2)
        ->assertJsonPath('meta.per_page', config('schooltool.pagination'))
        ->assertJsonPath('meta.total', 31)
        ->assertJsonPath('meta.from', 31)
        ->assertJsonPath('meta.to', 31)
        ->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.flow_uuid', 'flow-uuid-31');
});
