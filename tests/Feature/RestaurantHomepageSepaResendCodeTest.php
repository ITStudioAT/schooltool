<?php

use App\Models\Licence;
use App\Models\RestaurantSepaMandate;
use App\Models\School;
use App\Models\SchoolTool;
use App\Models\Schoolyear;
use App\Models\User;
use App\Notifications\StandardEmail;
use App\Services\RestaurantSepaMandatePdfService;
use App\Services\RestaurantSepaMandateService;
use App\Services\RestaurantSepaReceiptAccess;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Spatie\Permission\Models\Role;
use Symfony\Component\HttpKernel\Exception\HttpException;

uses(RefreshDatabase::class);

function additionalSepaSchool(): School
{
    $school = School::factory()->create(['short_name' => 'SEPA-SCOPE', 'is_selectable' => true]);
    SchoolTool::factory()->create(['school_id' => $school->id, 'restaurant_sepa_online_enabled' => true]);

    return $school;
}

beforeEach(function () {
    Notification::fake();
    $this->withoutMiddleware();

    $this->school = School::factory()->create([
        'short_name' => 'REST',
        'is_selectable' => true,
    ]);
    $this->schoolyear = Schoolyear::factory()->create([
        'school_id' => $this->school->id,
        'is_active' => true,
    ]);

    $restaurantLicence = Licence::create(['name' => 'Restaurant']);
    $this->school->licences()->attach($restaurantLicence->id, [
        'valid_until' => now()->addYear()->toDateString(),
    ]);

    SchoolTool::factory()->create([
        'school_id' => $this->school->id,
        'restaurant_visible_user' => true,
        'restaurant_visible_admin' => true,
        'restaurant_sepa_online_enabled' => true,
        'active_schoolyear_id' => $this->schoolyear->id,
    ]);

    Role::firstOrCreate(['name' => 'lunch_candidate', 'guard_name' => 'web']);
    Role::firstOrCreate(['name' => 'lunch_user', 'guard_name' => 'web']);
});

test('invalidates a SEPA code after five failed confirmations', function () {
    $user = User::factory()->create(['school_id' => $this->school->id, 'schoolyear_id' => $this->schoolyear->id]);
    $user->assignRole('lunch_user');
    $mandate = RestaurantSepaMandate::query()->create([
        'user_id' => $user->id, 'school_id' => $this->school->id, 'flow_uuid' => (string) Str::uuid(),
        'status' => 'pending_code', 'confirmation_code' => Hash::make('123456'),
        'confirmation_code_expires_at' => now()->addMinutes(15),
    ]);
    $service = app(RestaurantSepaMandateService::class);
    for ($attempt = 1; $attempt <= 5; $attempt++) {
        expect(fn () => $service->confirmCode($user, ['flow_uuid' => $mandate->flow_uuid, 'code' => '000000'], '127.0.0.1'))
            ->toThrow(ValidationException::class);
        expect($mandate->fresh()->confirmation_attempts)->toBe($attempt);
    }

    expect($mandate->fresh()->confirmation_code)->toBeNull();
    expect(fn () => $service->confirmCode($user, ['flow_uuid' => $mandate->flow_uuid, 'code' => '123456'], '127.0.0.1'))
        ->toThrow(ValidationException::class);
    expect($mandate->fresh()->confirmed_at)->toBeNull();
});

test('requires a new restaurant mandate session after an account has been suspended', function () {
    $user = User::factory()->create([
        'school_id' => $this->school->id,
        'schoolyear_id' => $this->schoolyear->id,
    ]);
    $user->assignRole('lunch_user');
    $flow = app(RestaurantSepaMandateService::class)->bootstrapFlow($user);
    expect($flow)->not->toBeNull();

    $user->forceFill(['is_active' => false])->save();
    $user->forceFill(['is_active' => true])->save();

    $this->postJson('/api/homepage/restaurant/sepa/complete', ['data' => ['flow_uuid' => $flow['flow_uuid']]])
        ->assertUnauthorized();
    $this->assertGuest('web');
});

test('binds SEPA draft resume and confirmation to the current school for guests and signed-in users', function () {
    $user = User::factory()->create(['school_id' => $this->school->id, 'schoolyear_id' => $this->schoolyear->id]);
    $user->assignRole('lunch_user');
    $draft = RestaurantSepaMandate::query()->create([
        'user_id' => $user->id, 'school_id' => $this->school->id, 'flow_uuid' => (string) Str::uuid(),
        'status' => 'pending_code', 'entry_point' => 'login', 'account_holder_name' => 'Synthetic previous school',
    ]);
    $service = app(RestaurantSepaMandateService::class);
    expect($service->bootstrapFlow($user)['flow_uuid'])->toBe($draft->flow_uuid);
    expect(session('restaurant.sepa_flow_bindings.'.$draft->flow_uuid.'.school_id'))->toBe($this->school->id);

    $newSchool = additionalSepaSchool();
    $moved = $user->fresh();
    $moved->forceFill(['school_id' => $newSchool->id, 'schoolyear_id' => null])->save();
    $input = ['data' => ['flow_uuid' => $draft->flow_uuid]];
    $this->postJson('/api/homepage/restaurant/sepa/resend_code', $input)->assertUnauthorized();
    $this->actingAs($moved, 'web')->postJson('/api/homepage/restaurant/sepa/resend_code', $input)->assertNotFound();
    $this->postJson('/api/homepage/restaurant/sepa/confirm_code', [
        'data' => ['flow_uuid' => $draft->flow_uuid, 'code' => '123456'],
    ])->assertNotFound();
    expect(fn () => $service->confirmCode($user, ['flow_uuid' => $draft->flow_uuid, 'code' => '123456'], '127.0.0.1'))
        ->toThrow(HttpException::class);

    $newDraft = $service->bootstrapFlow($moved);
    expect($newDraft['flow_uuid'])->not->toBe($draft->flow_uuid)
        ->and($newDraft['account_holder_name'])->toBe('')
        ->and($service->bootstrapFlow($moved)['flow_uuid'])->toBe($newDraft['flow_uuid'])
        ->and($draft->fresh()->status)->toBe('pending_code')
        ->and($moved->fresh()->sepa_at)->toBeNull();
    Notification::assertNothingSent();
});

test('clears only the current SEPA flag on school transfer and preserves the former approval record', function () {
    $confirmation = now()->subDays(3)->startOfSecond();
    $user = User::factory()->create([
        'school_id' => $this->school->id, 'schoolyear_id' => $this->schoolyear->id, 'sepa_at' => $confirmation,
    ]);
    $user->assignRole('lunch_user');
    $mandate = RestaurantSepaMandate::query()->create([
        'user_id' => $user->id, 'school_id' => $this->school->id, 'flow_uuid' => (string) Str::uuid(),
        'status' => 'completed', 'entry_point' => 'login', 'confirmed_at' => $confirmation, 'completed_at' => $confirmation,
    ]);
    $service = app(RestaurantSepaMandateService::class);
    expect($service->requiresMandate($user))->toBeFalse()
        ->and($service->bootstrapFlow($user))->toBeNull();

    $newSchool = additionalSepaSchool();
    $user->forceFill(['school_id' => $newSchool->id, 'schoolyear_id' => null])->save();
    expect($user->fresh()->sepa_at)->toBeNull()
        ->and($service->requiresMandate($user))->toBeTrue()
        ->and($mandate->fresh()->school_id)->toBe($this->school->id)
        ->and($mandate->fresh()->status)->toBe('completed')
        ->and($mandate->fresh()->confirmed_at->equalTo($confirmation))->toBeTrue();
});

test('recognizes provably foreign legacy online status while preserving unattributed manual approvals', function () {
    $confirmation = now()->subDays(2)->startOfSecond();
    $user = User::factory()->create(['school_id' => $this->school->id, 'schoolyear_id' => $this->schoolyear->id, 'sepa_at' => $confirmation]);
    $user->assignRole('lunch_user');
    RestaurantSepaMandate::query()->create([
        'user_id' => $user->id, 'school_id' => $this->school->id, 'flow_uuid' => (string) Str::uuid(),
        'status' => 'completed', 'confirmed_at' => $confirmation, 'completed_at' => $confirmation,
    ]);
    $newSchool = additionalSepaSchool();
    DB::table('users')->where('id', $user->id)->update(['school_id' => $newSchool->id, 'schoolyear_id' => null]);
    $moved = $user->fresh();
    $manual = User::factory()->create(['school_id' => $newSchool->id, 'schoolyear_id' => null, 'sepa_at' => $confirmation]);
    $manual->assignRole('lunch_user');
    $service = app(RestaurantSepaMandateService::class);

    expect($service->requiresMandate($moved))->toBeTrue()
        ->and($service->bootstrapFlow($moved)['status'])->toBe('draft')
        ->and($moved->fresh()->sepa_at)->toBeNull()
        ->and($service->requiresMandate($manual))->toBeFalse()
        ->and($service->bootstrapFlow($manual))->toBeNull()
        ->and($manual->fresh()->sepa_at->equalTo($confirmation))->toBeTrue();
});

test('rejects SEPA mutations when the current account lost its Restaurant role', function () {
    $user = User::factory()->create(['school_id' => $this->school->id, 'schoolyear_id' => $this->schoolyear->id]);
    $user->assignRole('lunch_user');
    $flow = app(RestaurantSepaMandateService::class)->bootstrapFlow($user);
    $user->removeRole('lunch_user');

    $this->postJson('/api/homepage/restaurant/sepa/resend_code', ['data' => ['flow_uuid' => $flow['flow_uuid']]])
        ->assertForbidden();
    Notification::assertNothingSent();
});

test('resends the restaurant sepa confirmation code for an active pending flow', function () {
    $user = User::factory()->create([
        'school_id' => $this->school->id,
        'schoolyear_id' => $this->schoolyear->id,
        'email' => 'sepa-login@test.local',
    ]);
    $user->assignRole('lunch_user');

    $mandate = RestaurantSepaMandate::query()->create([
        'user_id' => $user->id,
        'school_id' => $this->school->id,
        'flow_uuid' => (string) Str::uuid(),
        'status' => 'draft',
        'entry_point' => 'login',
        'child_entries' => [
            [
                'name' => 'Kind Eins',
                'schoolclass' => '2A',
            ],
        ],
    ]);
    app(RestaurantSepaMandateService::class)->bootstrapFlow($user);

    $submitResponse = $this->postJson('/api/homepage/restaurant/sepa/store', [
        'data' => [
            'flow_uuid' => $mandate->flow_uuid,
            'account_holder_name' => 'Max Muster',
            'address_line' => 'Musterstraße 1',
            'postal_code' => '5020',
            'city' => 'Salzburg',
            'country' => 'Österreich',
            'iban' => 'AT611904300234573201',
            'bic' => null,
            'child_entries' => [
                [
                    'name' => 'Kind Eins',
                    'schoolclass' => '2A',
                ],
            ],
            'accepted' => true,
        ],
    ]);

    $submitResponse
        ->assertOk()
        ->assertJsonPath('status', 'CODE_SENT')
        ->assertJsonPath('flow.iban', 'AT61************3201');

    $mandate->refresh();
    $firstConfirmationCodeHash = (string) $mandate->confirmation_code;

    expect($firstConfirmationCodeHash)->not->toMatch('/^\d{6}$/');

    $storedMandate = DB::table('restaurant_sepa_mandates')->where('id', $mandate->id)->first();

    expect($storedMandate->iban)->not->toBe('AT611904300234573201')
        ->and($storedMandate->account_holder_name)->not->toBe('Max Muster')
        ->and($storedMandate->address_line)->not->toBe('Musterstraße 1');

    $this->postJson('/api/homepage/restaurant/sepa/resend_code', [
        'data' => [
            'flow_uuid' => $mandate->flow_uuid,
        ],
    ])
        ->assertOk()
        ->assertJsonPath('status', 'CODE_SENT')
        ->assertJsonPath('flow.flow_uuid', $mandate->flow_uuid);

    $mandate->refresh();

    expect($mandate->confirmation_code)->not->toBe($firstConfirmationCodeHash)
        ->and($mandate->status)->toBe('pending_code')
        ->and($mandate->code_sent_at)->not->toBeNull()
        ->and($mandate->postal_code)->toBe('5020')
        ->and($mandate->city)->toBe('Salzburg')
        ->and($mandate->country)->toBe('Österreich');

    Notification::assertSentOnDemand(StandardEmail::class, 2);
});

test('notifies the mandate owner and school office with portal access and no attachment', function () {
    $this->school->schoolTool->update([
        'restaurant_service_email' => 'service@test.local',
    ]);

    $user = User::factory()->create([
        'school_id' => $this->school->id,
        'schoolyear_id' => $this->schoolyear->id,
        'email' => 'customer@test.local',
    ]);
    $user->assignRole('lunch_user');

    $mandate = RestaurantSepaMandate::query()->create([
        'user_id' => $user->id,
        'school_id' => $this->school->id,
        'flow_uuid' => (string) Str::uuid(),
        'status' => 'draft',
        'entry_point' => 'login',
        'child_entries' => [
            [
                'name' => 'Kind Eins',
                'schoolclass' => '2A',
            ],
        ],
    ]);
    app(RestaurantSepaMandateService::class)->bootstrapFlow($user);

    $this->freezeTime();
    $this->mock(RestaurantSepaMandatePdfService::class)->shouldNotReceive('createPdfContent');

    $this->postJson('/api/homepage/restaurant/sepa/store', [
        'data' => [
            'flow_uuid' => $mandate->flow_uuid,
            'account_holder_name' => 'Max Muster',
            'address_line' => 'Musterstraße 1',
            'postal_code' => '5020',
            'city' => 'Salzburg',
            'country' => 'Österreich',
            'iban' => 'AT611904300234573201',
            'bic' => null,
            'child_entries' => [
                [
                    'name' => 'Kind Eins',
                    'schoolclass' => '2A',
                ],
            ],
            'accepted' => true,
        ],
    ])->assertOk();

    $confirmationCode = null;
    Notification::assertSentOnDemand(StandardEmail::class, function (StandardEmail $notification) use (&$confirmationCode): bool {
        $confirmationCode = $notification->data['token_2fa'] ?? null;

        return is_string($confirmationCode);
    });

    Notification::fake();

    expect($confirmationCode)->toMatch('/^\d{6}$/');

    $this->postJson('/api/homepage/restaurant/sepa/confirm_code', [
        'data' => [
            'flow_uuid' => $mandate->flow_uuid,
            'code' => $confirmationCode,
        ],
    ])
        ->assertOk()
        ->assertJsonPath('status', 'CONFIRMED');

    Notification::assertSentOnDemand(StandardEmail::class, 2);
    Notification::assertSentOnDemand(StandardEmail::class, function (StandardEmail $notification, array $channels, object $notifiable) use ($mandate): bool {
        return ($notifiable->routes['mail'] ?? null) === 'customer@test.local'
            && ($notification->data['markdown'] ?? null) === 'mails.homepage.sepaReceiptReady'
            && $notification->data['owner'] === true
            && $notification->data['receipt_url'] === RestaurantSepaReceiptAccess::url($mandate)
            && $notification->attachments === null;
    });
    Notification::assertSentOnDemand(StandardEmail::class, function (StandardEmail $notification, array $channels, object $notifiable): bool {
        return ($notifiable->routes['mail'] ?? null) === 'service@test.local'
            && ($notification->data['markdown'] ?? null) === 'mails.homepage.sepaReceiptReady'
            && $notification->data['owner'] === false
            && $notification->data['receipt_url'] === rtrim(config('app.url'), '/').'/admin/restaurant'
            && $notification->attachments === null;
    });

    $this->postJson('/api/homepage/restaurant/sepa/complete', [
        'data' => [
            'flow_uuid' => $mandate->flow_uuid,
        ],
    ])
        ->assertOk()
        ->assertJsonPath('status', 'COMPLETED');

    $this->postJson('/api/homepage/restaurant/sepa/complete', [
        'data' => [
            'flow_uuid' => $mandate->flow_uuid,
        ],
    ])->assertUnprocessable();
});

test('rejects a sepa flow UUID that is not bound to the current session', function () {
    $user = User::factory()->create([
        'school_id' => $this->school->id,
        'schoolyear_id' => $this->schoolyear->id,
    ]);
    $mandate = RestaurantSepaMandate::query()->create([
        'user_id' => $user->id,
        'school_id' => $this->school->id,
        'flow_uuid' => (string) Str::uuid(),
        'status' => 'pending_code',
        'entry_point' => 'login',
    ]);

    $this->postJson('/api/homepage/restaurant/sepa/resend_code', [
        'data' => [
            'flow_uuid' => $mandate->flow_uuid,
        ],
    ])->assertUnauthorized();
});
