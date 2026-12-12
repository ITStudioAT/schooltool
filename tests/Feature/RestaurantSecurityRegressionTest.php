<?php

use App\Models\Import116;
use App\Models\School;
use App\Models\SchoolTool;
use App\Models\Schoolyear;
use App\Models\User;
use App\Notifications\StandardEmail;
use App\Services\RestaurantBookingService;
use App\Services\RestaurantSepaMandateService;
use App\Services\UserService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Notifications\AnonymousNotifiable;
use Illuminate\Support\Facades\Notification;
use Illuminate\Validation\ValidationException;
use Spatie\Permission\Models\Role;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    $this->school = School::factory()->create();
    $this->year = Schoolyear::factory()->create(['school_id' => $this->school->id]);
    SchoolTool::factory()->create([
        'school_id' => $this->school->id, 'active_schoolyear_id' => $this->year->id, 'restaurant_sepa_online_enabled' => true,
    ]);
    $this->parent = User::factory()->create(['school_id' => $this->school->id, 'is_active' => true]);
    $this->parent->assignRole(Role::findOrCreate('lunch_user', 'web'));
    $this->mandates = app(RestaurantSepaMandateService::class);
});

test('restaurant booking and draft suggestions use only active current parent contacts', function (): void {
    $oldYear = Schoolyear::factory()->create(['school_id' => $this->school->id]);
    $attributes = ['school_id' => $this->school->id, 'schoolyear_id' => $this->year->id, 'mother_email' => $this->parent->email];
    $active = Import116::factory()->create(['first_name' => 'Aktiv', 'last_name' => 'Testkind', 'class' => '8A'] + $attributes);
    $inactive = Import116::factory()->deleted()->create($attributes);
    Import116::factory()->create(['schoolyear_id' => $oldYear->id] + $attributes);
    $this->parent->forceFill(['restaurant_booking_defaults' => ['recipients' => [
        ['name' => 'Ehemalige Zuordnung', 'type' => 'child', 'import116_id' => $inactive->id],
    ]]])->save();

    $booking = app(RestaurantBookingService::class)->getBookingFormContextForUser($this->parent);
    expect($booking['child_options'])->toBe([['id' => $active->id, 'name' => 'Aktiv Testkind', 'schoolclass' => '8A']])
        ->and($booking['booking_defaults']['recipients'])->toBe([]);

    expect($this->mandates->bootstrapFlow($this->parent)['child_entries'])
        ->toBe([['name' => 'Aktiv Testkind', 'schoolclass' => '8A']]);
    $active->update(['exists_date' => null]);
    expect($this->mandates->bootstrapFlow($this->parent)['child_entries'])
        ->not->toContain(['name' => 'Aktiv Testkind', 'schoolclass' => '8A']);
});

test('pending SEPA codes must be issued for the currently valid account and mandate', function (string $change): void {
    Notification::fake();
    $flow = $this->mandates->bootstrapFlow($this->parent);
    $mandate = ['flow_uuid' => $flow['flow_uuid']];
    $this->mandates->submitMandate($this->parent, $mandate + [
        'account_holder_name' => 'Testkonto', 'address_line' => 'Teststraße 1', 'postal_code' => '1000',
        'city' => 'Testort', 'country' => 'Österreich', 'iban' => 'AT000000000000000000', 'bic' => null,
        'child_entries' => [['name' => 'Testkind', 'schoolclass' => '8A']],
    ], '127.0.0.1');
    $sent = Notification::sent(new AnonymousNotifiable, StandardEmail::class);
    $oldCode = $sent->sole()->data['token_2fa'];

    if ($change === 'email') {
        $this->parent->email = 'new-mailbox@example.test';
        app(UserService::class)->revokeAfterEmailChange($this->parent, verified: true);
    } else {
        $this->parent->setPassword('Synthetisches-neues-Kennwort-73');
    }
    $parent = $this->parent->fresh();

    expect(fn () => $this->mandates->confirmCode($parent, $mandate + ['code' => $oldCode], '127.0.0.1'))
        ->toThrow(ValidationException::class);
    expect($parent->fresh()->sepa_at)->toBeNull();

    $this->mandates->resendCode($parent, $mandate, '127.0.0.1');
    $newCode = Notification::sent(new AnonymousNotifiable, StandardEmail::class)->last()->data['token_2fa'];
    expect($this->mandates->confirmCode($parent, $mandate + ['code' => $newCode], '127.0.0.1')['status'])->toBe('CONFIRMED');
})->with(['email', 'password']);
