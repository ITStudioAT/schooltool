<?php

use App\Models\AdminUserChangeAudit;
use App\Models\Licence;
use App\Models\RestaurantCategory;
use App\Models\RestaurantFood;
use App\Models\RestaurantIngredientIcon;
use App\Models\RestaurantMenuPlan;
use App\Models\RestaurantMenuPlanBooking;
use App\Models\RestaurantMenuPlanEntry;
use App\Models\School;
use App\Models\SchoolLicence;
use App\Models\SchoolTool;
use App\Models\User;
use App\Services\ProfileSecurityConfirmation;
use Barryvdh\DomPDF\Facade\Pdf as DomPdf;
use Barryvdh\DomPDF\PDF;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Spatie\Permission\Models\Role;

uses(RefreshDatabase::class);

beforeEach(function () {
    collect(['super_admin', 'admin', 'lunch_admin', 'lunch_candidate', 'lunch_user'])->each(function (string $role): void {
        Role::firstOrCreate([
            'name' => $role,
            'guard_name' => 'web',
        ]);
    });

    Storage::fake('local');
    Storage::fake('public');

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

test('SEPA settings require one matching confirmation and record the saved values', function () {
    $url = '/api/admin/restaurant/sepa-settings';
    $settings = [
        'restaurant_sepa_online_enabled' => true,
        'restaurant_sepa_payee' => '<p>Beispielverein</p>',
        'restaurant_sepa_mandate_text' => '<p>Beispielmandat</p>',
    ];
    $this->actingAs($this->admin, 'web')->putJson($url, ['data' => $settings])->assertStatus(428);

    confirmSensitiveAdminAction($this, $this->admin, ProfileSecurityConfirmation::SEPA_SETTINGS_CHANGE,
        context: $settings);
    $this->putJson($url, ['data' => [...$settings, 'restaurant_sepa_payee' => '<p>Anderer Verein</p>']])->assertStatus(428);
    $this->putJson($url, ['data' => $settings])->assertOk()->assertJsonPath('data.sepa_payee', '<p>Beispielverein</p>');
    $this->putJson($url, ['data' => $settings])->assertStatus(428);

    $audit = AdminUserChangeAudit::where('event', 'restaurant_sepa_settings_changed')->sole();
    expect($audit->school_id)->toBe($this->school->id)
        ->and($audit->after['sepa_payee'])->toBe('<p>Beispielverein</p>')
        ->and($audit->getRawOriginal('after'))->not->toContain('Beispielverein');
});

test('overview groups all current and future plan weeks and counts bookings regardless of quantities locks and deadlines', function () {
    $this->travelTo(now()->setDate(2026, 10, 1)->setTime(18, 0));
    $createPlan = function (string $start, string $end, array $quantities, bool $available = true, ?School $school = null): RestaurantMenuPlan {
        $school ??= $this->school;
        $plan = RestaurantMenuPlan::factory()->create([
            'school_id' => $school->id, 'start_date' => $start, 'end_date' => $end,
            'is_available' => $available, 'use_individual_schedule_values' => true,
            'order_start_at' => '2026-09-01 00:00:00', 'order_end_at' => '2026-09-02 00:00:00',
        ]);
        foreach ($quantities as $quantity) {
            $entry = RestaurantMenuPlanEntry::factory()->create([
                'restaurant_menu_plan_id' => $plan->id, 'plan_date' => $start,
            ]);
            RestaurantMenuPlanBooking::query()->create([
                'school_id' => $school->id, 'user_id' => $this->admin->id,
                'restaurant_menu_plan_entry_id' => $entry->id, 'price' => 8.50, 'quantity' => $quantity,
            ]);
        }

        return $plan;
    };
    $createPlan('2026-09-21', '2026-09-24', [9]);
    $createPlan('2026-09-28', '2026-09-29', [4], false);
    $createPlan('2026-10-05', '2026-10-07', [3, 2], false);
    $createPlan('2026-10-06', '2026-10-08', [1]);
    $createPlan('2026-10-19', '2026-10-22', [], false);
    $createPlan('2027-01-04', '2027-01-07', [5]);
    $createPlan('2026-10-12', '2026-10-15', [8], true, School::factory()->create());

    $this->actingAs($this->admin, 'sanctum')->getJson('/api/admin/restaurant/settings')
        ->assertSuccessful()
        ->assertJsonPath('stats.menu_plan_weeks', fn (array $weeks): bool => array_map(fn (array $week): array => array_diff_key($week, ['plans' => true]), $weeks) === [
            ['week_start' => '2026-09-28', 'calendar_week' => 40, 'week_year' => 2026, 'start_date' => '2026-09-28', 'end_date' => '2026-09-29', 'bookings_count' => 1],
            ['week_start' => '2026-10-05', 'calendar_week' => 41, 'week_year' => 2026, 'start_date' => '2026-10-05', 'end_date' => '2026-10-08', 'bookings_count' => 3],
            ['week_start' => '2026-10-19', 'calendar_week' => 43, 'week_year' => 2026, 'start_date' => '2026-10-19', 'end_date' => '2026-10-22', 'bookings_count' => 0],
            ['week_start' => '2027-01-04', 'calendar_week' => 1, 'week_year' => 2027, 'start_date' => '2027-01-04', 'end_date' => '2027-01-07', 'bookings_count' => 1],
        ]);
});

test('overview splits a plan spanning weeks and uses the ISO week year at the year boundary', function () {
    $this->travelTo(now()->setDate(2027, 1, 1)->startOfDay());
    $plan = RestaurantMenuPlan::factory()->create([
        'school_id' => $this->school->id, 'start_date' => '2026-12-21', 'end_date' => '2027-01-08', 'is_available' => false,
    ]);
    foreach (['2026-12-22', '2026-12-29', '2027-01-05'] as $date) {
        $entry = RestaurantMenuPlanEntry::factory()->create(['restaurant_menu_plan_id' => $plan->id, 'plan_date' => $date]);
        RestaurantMenuPlanBooking::query()->create([
            'school_id' => $this->school->id, 'user_id' => $this->admin->id,
            'restaurant_menu_plan_entry_id' => $entry->id, 'price' => 8.50, 'quantity' => 3,
        ]);
    }

    $this->actingAs($this->admin, 'sanctum')->getJson('/api/admin/restaurant/settings')
        ->assertSuccessful()
        ->assertJsonPath('stats.menu_plan_weeks', fn (array $weeks): bool => array_map(fn (array $week): array => array_diff_key($week, ['plans' => true]), $weeks) === [
            ['week_start' => '2026-12-28', 'calendar_week' => 53, 'week_year' => 2026, 'start_date' => '2026-12-28', 'end_date' => '2027-01-03', 'bookings_count' => 1],
            ['week_start' => '2027-01-04', 'calendar_week' => 1, 'week_year' => 2027, 'start_date' => '2027-01-04', 'end_date' => '2027-01-08', 'bookings_count' => 1],
        ]);
});

test('overview returns no weeks when the school has no menu plans', function () {
    $this->actingAs($this->admin, 'sanctum')->getJson('/api/admin/restaurant/settings')
        ->assertSuccessful()->assertJsonPath('stats.menu_plan_weeks', []);
});

test('overview exposes effective opening deadlines and individual overrides for each plan including locked plans', function () {
    $this->travelTo(now()->setDate(2026, 10, 1)->setTime(18, 0));
    SchoolTool::query()->where('school_id', $this->school->id)->update([
        'restaurant_menu_order_start_mode' => 'scheduled',
        'restaurant_menu_order_start_week_offset' => 2,
        'restaurant_menu_order_start_day_of_week' => 0,
        'restaurant_menu_order_start_time' => '15:00:00',
        'restaurant_menu_order_end_week_offset' => 1,
        'restaurant_menu_order_end_day_of_week' => 4,
        'restaurant_menu_order_end_time' => '16:00:00',
    ]);
    $standard = RestaurantMenuPlan::factory()->create([
        'school_id' => $this->school->id, 'start_date' => '2026-10-05', 'end_date' => '2026-10-08',
        'is_available' => true, 'use_individual_schedule_values' => false,
    ]);
    $locked = RestaurantMenuPlan::factory()->create([
        'school_id' => $this->school->id, 'start_date' => '2026-10-05', 'end_date' => '2026-10-08',
        'is_available' => false, 'use_individual_schedule_values' => true,
        'order_start_at' => '2026-10-03 12:00:00', 'order_end_at' => '2026-10-04 15:00:00',
    ]);
    $response = $this->actingAs($this->admin, 'sanctum')->getJson('/api/admin/restaurant/settings')->assertSuccessful();
    $plans = collect($response->json('stats.menu_plan_weeks.0.plans'))->keyBy('id');
    expect($plans[$standard->id]['order_start_at'])->toBe('2026-09-27T15:00:00+02:00')
        ->and($plans[$standard->id]['order_end_at'])->toBe('2026-10-01T16:00:00+02:00')
        ->and($plans[$locked->id]['is_available'])->toBeFalse()
        ->and($plans[$locked->id]['order_start_at'])->toBe('2026-10-03T12:00:00+02:00')
        ->and($plans[$locked->id]['timezone'])->toBe('Europe/Vienna');
});

test('settings creates default categories for empty school', function () {
    SchoolTool::query()->updateOrCreate(['school_id' => $this->school->id], [
        'restaurant_sepa_online_enabled' => true,
        'restaurant_sepa_payee' => '<p>Zahlungsempfänger</p>',
        'restaurant_sepa_mandate_text' => '<p>Mandatstext</p>',
    ]);

    $lunchUser = User::factory()->create([
        'school_id' => $this->school->id,
        'schoolyear_id' => null,
        'confirmed_at' => now(),
        'restaurant_confirmed_at' => now(),
    ]);
    $lunchUser->assignRole('lunch_user');

    $pendingLunchUser = User::factory()->create([
        'school_id' => $this->school->id,
        'schoolyear_id' => null,
        'confirmed_at' => null,
        'restaurant_confirmed_at' => null,
    ]);
    $pendingLunchUser->assignRole('lunch_candidate');

    $this->actingAs($this->admin, 'sanctum');

    $response = $this->getJson('/api/admin/restaurant/settings');

    $response->assertOk();
    expect($response->json('categories'))->toHaveCount(3)
        ->and(collect($response->json('categories'))->pluck('title')->all())
        ->toEqual(['Vorspeise', 'Hauptspeise', 'Nachspeise'])
        ->and($response->json('allergen_options'))
        ->toEqual(config('schooltool.eu_allergens'))
        ->and($response->json('general_settings.service_email'))
        ->toBe('')
        ->and($response->json('general_settings.new_users_must_confirm_email'))
        ->toBeFalse()
        ->and($response->json('general_settings.new_users_confirmer_email'))
        ->toBe('')
        ->and($response->json('general_settings.user_information_intro_html'))
        ->toBe('')
        ->and($response->json('can_manage_general_settings'))
        ->toBeTrue()
        ->and($response->json('sepa_settings.sepa_online_enabled'))
        ->toBeTrue()
        ->and($response->json('sepa_settings.sepa_payee'))
        ->toBe('<p>Zahlungsempfänger</p>')
        ->and($response->json('sepa_settings.sepa_mandate_text'))
        ->toBe('<p>Mandatstext</p>')
        ->and($response->json('can_manage_sepa_settings'))
        ->toBeTrue()
        ->and($response->json('user_settings.restaurant_foods_pagination_number'))
        ->toBe((int) config('schooltool.pagination'))
        ->and($response->json('can_manage_user_settings'))
        ->toBeTrue()
        ->and($response->json('can_manage_online_settings'))
        ->toBeTrue()
        ->and($response->json('online_settings.visibility_start_mode'))
        ->toBe('when_available')
        ->and($response->json('online_settings.visibility_start_week_offset'))
        ->toBe(2)
        ->and($response->json('online_settings.order_start_mode'))
        ->toBe('when_available')
        ->and($response->json('online_settings.order_start_week_offset'))
        ->toBe(2)
        ->and($response->json('online_settings.order_end_day_of_week'))
        ->toBe(5)
        ->and($response->json('online_settings.visibility_end_mode'))
        ->toBe('plan_end')
        ->and($response->json('stats.lunch_users_count'))
        ->toBe(2)
        ->and($response->json('stats.lunch_users_pending_confirmation_count'))
        ->toBe(1)
        ->and($response->json('ingredient_icons'))
        ->toEqual([]);
});

test('restaurant user can update own foods pagination setting', function () {
    $this->actingAs($this->admin, 'sanctum');

    $this->putJson('/api/admin/restaurant/user-settings', [
        'data' => [
            'restaurant_foods_pagination_number' => 18,
        ],
    ])->assertOk()
        ->assertJsonPath('data.restaurant_foods_pagination_number', 18);

    expect((int) $this->admin->fresh()->restaurant_foods_pagination_number)->toBe(18);
});

test('restaurant admin can preview the sepa form pdf', function () {
    SchoolTool::query()->updateOrCreate(['school_id' => $this->school->id], [
        'restaurant_sepa_online_enabled' => true,
        'restaurant_sepa_payee' => '<p>Zahlungsempfänger</p>',
        'restaurant_sepa_mandate_text' => '<p>Mandatstext</p>',
    ]);

    $wrapper = Mockery::mock(PDF::class);
    $wrapper->shouldReceive('setPaper')
        ->once()
        ->with('a4', 'portrait')
        ->andReturnSelf();
    $wrapper->shouldReceive('output')->once()->andReturn('%PDF-1.4 Vorschau');

    DomPdf::shouldReceive('loadView')
        ->once()
        ->withArgs(function (string $view, array $data): bool {
            expect($view)->toBe('pdfs.restaurantSepaMandate');
            expect($data['mandate']['sepa_payee'])->toBe('<p>Zahlungsempfänger</p>');
            expect($data['mandate']['sepa_mandate_text'])->toBe('<p>Mandatstext</p>');
            expect($data['mandate']['signature_uuid'])->toBe('VORSCHAU');

            return true;
        })
        ->andReturn($wrapper);

    $this->actingAs($this->admin, 'sanctum')
        ->get('/api/admin/restaurant/sepa-settings/preview')
        ->assertOk()
        ->assertHeader('content-type', 'application/pdf')
        ->assertHeader('content-disposition', 'inline; filename="sepa_lastschriftmandat_vorschau.pdf"')
        ->assertStreamedContent('%PDF-1.4 Vorschau');
    $this->assertFileDoesNotExist(storage_path('app/private/pdf/sepa_lastschriftmandat_vorschau.pdf'));
});

test('restaurant admin can update school wide online ordering settings', function () {
    $this->actingAs($this->admin, 'sanctum');

    $this->putJson('/api/admin/restaurant/online-settings', [
        'data' => [
            'visibility_start_mode' => 'scheduled',
            'visibility_start_week_offset' => 2,
            'visibility_start_day_of_week' => 0,
            'visibility_start_time' => '14:00',
            'order_start_mode' => 'scheduled',
            'order_start_week_offset' => 2,
            'order_start_day_of_week' => 0,
            'order_start_time' => '15:00',
            'order_end_week_offset' => 1,
            'order_end_day_of_week' => 5,
            'order_end_time' => '17:00',
            'visibility_end_mode' => 'week_end',
        ],
    ])->assertOk()
        ->assertJsonPath('data.visibility_start_mode', 'scheduled')
        ->assertJsonPath('data.visibility_start_time', '14:00')
        ->assertJsonPath('data.order_start_mode', 'scheduled')
        ->assertJsonPath('data.order_end_time', '17:00')
        ->assertJsonPath('data.visibility_end_mode', 'week_end');

    $this->assertDatabaseHas('school_tools', [
        'school_id' => $this->school->id,
        'restaurant_menu_visibility_start_mode' => 'scheduled',
        'restaurant_menu_visibility_start_week_offset' => 2,
        'restaurant_menu_visibility_start_day_of_week' => 0,
        'restaurant_menu_visibility_start_time' => '14:00:00',
        'restaurant_menu_order_start_mode' => 'scheduled',
        'restaurant_menu_order_start_week_offset' => 2,
        'restaurant_menu_order_start_day_of_week' => 0,
        'restaurant_menu_order_start_time' => '15:00:00',
        'restaurant_menu_order_end_week_offset' => 1,
        'restaurant_menu_order_end_day_of_week' => 5,
        'restaurant_menu_order_end_time' => '17:00:00',
        'restaurant_menu_visibility_end_mode' => 'week_end',
    ]);
});

test('restaurant admin can update school wide general settings', function () {
    $this->actingAs($this->admin, 'sanctum');

    $this->putJson('/api/admin/restaurant/general-settings', [
        'data' => [
            'restaurant_service_email' => 'restaurant@example.test',
            'restaurant_new_users_must_confirm_email' => true,
            'restaurant_new_users_confirmer_email' => 'freigabe@example.test',
            'restaurant_user_information_intro_html' => '<p><strong>Willkommen</strong> im Restaurant.</p>',
        ],
    ])->assertOk()
        ->assertJsonPath('data.service_email', 'restaurant@example.test')
        ->assertJsonPath('data.new_users_must_confirm_email', true)
        ->assertJsonPath('data.new_users_confirmer_email', 'freigabe@example.test')
        ->assertJsonPath('data.user_information_intro_html', '<p><strong>Willkommen</strong> im Restaurant.</p>');

    $this->assertDatabaseHas('school_tools', [
        'school_id' => $this->school->id,
        'restaurant_service_email' => 'restaurant@example.test',
        'restaurant_new_users_must_confirm_email' => true,
        'restaurant_new_users_confirmer_email' => 'freigabe@example.test',
        'restaurant_user_information_intro_html' => '<p><strong>Willkommen</strong> im Restaurant.</p>',
    ]);
});

test('restaurant rich text settings remove executable html', function () {
    $this->actingAs($this->admin, 'sanctum');

    $response = $this->putJson('/api/admin/restaurant/general-settings', [
        'data' => [
            'restaurant_service_email' => 'restaurant@example.test',
            'restaurant_new_users_must_confirm_email' => false,
            'restaurant_new_users_confirmer_email' => null,
            'restaurant_user_information_intro_html' => '<p onclick="alert(1)">Hallo<script>alert(1)</script><a href="javascript:alert(1)">Link</a></p>',
        ],
    ])->assertOk();

    $storedHtml = (string) SchoolTool::query()
        ->where('school_id', $this->school->id)
        ->value('restaurant_user_information_intro_html');

    expect($response->json('data.user_information_intro_html'))
        ->toBe($storedHtml)
        ->and($storedHtml)
        ->toContain('<p>Hallo<a>Link</a></p>')
        ->not->toContain('script')
        ->not->toContain('onclick')
        ->not->toContain('javascript:');
});

test('restaurant general settings validate the service email address', function () {
    $this->actingAs($this->admin, 'sanctum');

    $this->putJson('/api/admin/restaurant/general-settings', [
        'data' => [
            'restaurant_service_email' => 'ungueltig',
            'restaurant_new_users_must_confirm_email' => true,
            'restaurant_new_users_confirmer_email' => 'freigabe@example.test',
            'restaurant_user_information_intro_html' => '<p>Info</p>',
        ],
    ])->assertStatus(422)
        ->assertJsonValidationErrors(['data.restaurant_service_email']);
});

test('restaurant general settings require a confirmation email when new users must be confirmed', function () {
    $this->actingAs($this->admin, 'sanctum');

    $this->putJson('/api/admin/restaurant/general-settings', [
        'data' => [
            'restaurant_service_email' => 'restaurant@example.test',
            'restaurant_new_users_must_confirm_email' => true,
            'restaurant_new_users_confirmer_email' => '',
            'restaurant_user_information_intro_html' => '<p>Info</p>',
        ],
    ])->assertStatus(422)
        ->assertJsonValidationErrors(['data.restaurant_new_users_confirmer_email']);
});

test('restaurant online settings validate the required end time', function () {
    $this->actingAs($this->admin, 'sanctum');

    $this->putJson('/api/admin/restaurant/online-settings', [
        'data' => [
            'visibility_start_mode' => 'scheduled',
            'visibility_start_week_offset' => 2,
            'visibility_start_day_of_week' => 0,
            'visibility_start_time' => '',
            'order_start_mode' => 'scheduled',
            'order_start_week_offset' => 2,
            'order_start_day_of_week' => 0,
            'order_start_time' => '15:00',
            'order_end_week_offset' => 1,
            'order_end_day_of_week' => 5,
            'order_end_time' => '',
            'visibility_end_mode' => 'plan_end',
        ],
    ])->assertStatus(422)
        ->assertJsonValidationErrors(['data.visibility_start_time', 'data.order_end_time']);
});

test('restaurant online settings reject a visibility start after the order start', function () {
    $this->actingAs($this->admin, 'sanctum');

    $this->putJson('/api/admin/restaurant/online-settings', [
        'data' => [
            'visibility_start_mode' => 'scheduled',
            'visibility_start_week_offset' => 1,
            'visibility_start_day_of_week' => 1,
            'visibility_start_time' => '09:00',
            'order_start_mode' => 'scheduled',
            'order_start_week_offset' => 2,
            'order_start_day_of_week' => 0,
            'order_start_time' => '15:00',
            'order_end_week_offset' => 1,
            'order_end_day_of_week' => 5,
            'order_end_time' => '17:00',
            'visibility_end_mode' => 'plan_end',
        ],
    ])->assertStatus(422)
        ->assertJsonValidationErrors(['data.visibility_start_time']);
});

test('restaurant online settings allow a scheduled visibility start with automatic order start', function () {
    $this->actingAs($this->admin, 'sanctum');

    $this->putJson('/api/admin/restaurant/online-settings', [
        'data' => [
            'visibility_start_mode' => 'scheduled',
            'visibility_start_week_offset' => 2,
            'visibility_start_day_of_week' => 5,
            'visibility_start_time' => '12:00',
            'order_start_mode' => 'when_available',
            'order_start_week_offset' => 2,
            'order_start_day_of_week' => 0,
            'order_start_time' => '15:00',
            'order_end_week_offset' => 1,
            'order_end_day_of_week' => 5,
            'order_end_time' => '17:00',
            'visibility_end_mode' => 'plan_end',
        ],
    ])->assertOk()
        ->assertJsonPath('data.visibility_start_mode', 'scheduled')
        ->assertJsonPath('data.order_start_mode', 'when_available');
});

test('restaurant admin can update visibility start to when orderable', function () {
    $this->actingAs($this->admin, 'sanctum');

    $this->putJson('/api/admin/restaurant/online-settings', [
        'data' => [
            'visibility_start_mode' => 'when_orderable',
            'visibility_start_week_offset' => 2,
            'visibility_start_day_of_week' => 0,
            'visibility_start_time' => '14:00',
            'order_start_mode' => 'scheduled',
            'order_start_week_offset' => 2,
            'order_start_day_of_week' => 0,
            'order_start_time' => '15:00',
            'order_end_week_offset' => 1,
            'order_end_day_of_week' => 5,
            'order_end_time' => '17:00',
            'visibility_end_mode' => 'plan_end',
        ],
    ])->assertOk()
        ->assertJsonPath('data.visibility_start_mode', 'when_orderable');

    $this->assertDatabaseHas('school_tools', [
        'school_id' => $this->school->id,
        'restaurant_menu_visibility_start_mode' => 'when_orderable',
    ]);
});

test('repair migration restores missing online visibility start columns', function () {
    SchoolTool::query()->updateOrCreate(['school_id' => $this->school->id], [
        'restaurant_menu_order_start_mode' => 'scheduled',
        'restaurant_menu_order_start_week_offset' => 2,
        'restaurant_menu_order_start_day_of_week' => 1,
        'restaurant_menu_order_start_time' => '13:30:00',
        'restaurant_menu_order_end_week_offset' => 1,
        'restaurant_menu_order_end_day_of_week' => 5,
        'restaurant_menu_order_end_time' => '17:00:00',
        'restaurant_menu_visibility_end_mode' => 'plan_end',
    ]);

    Schema::table('school_tools', function (Blueprint $table) {
        $table->dropColumn([
            'restaurant_menu_visibility_start_mode',
            'restaurant_menu_visibility_start_week_offset',
            'restaurant_menu_visibility_start_day_of_week',
            'restaurant_menu_visibility_start_time',
        ]);
    });

    expect(Schema::hasColumn('school_tools', 'restaurant_menu_visibility_start_mode'))->toBeFalse();

    $migration = require database_path('migrations/2026_03_26_112507_repair_restaurant_menu_visibility_start_settings_on_school_tools_table.php');
    $migration->up();

    expect(Schema::hasColumn('school_tools', 'restaurant_menu_visibility_start_mode'))->toBeTrue()
        ->and(Schema::hasColumn('school_tools', 'restaurant_menu_visibility_start_week_offset'))->toBeTrue()
        ->and(Schema::hasColumn('school_tools', 'restaurant_menu_visibility_start_day_of_week'))->toBeTrue()
        ->and(Schema::hasColumn('school_tools', 'restaurant_menu_visibility_start_time'))->toBeTrue();

    $settings = DB::table('school_tools')
        ->where('school_id', $this->school->id)
        ->first();

    expect($settings?->restaurant_menu_visibility_start_mode)->toBe('scheduled')
        ->and((int) $settings?->restaurant_menu_visibility_start_week_offset)->toBe(2)
        ->and((int) $settings?->restaurant_menu_visibility_start_day_of_week)->toBe(1)
        ->and($settings?->restaurant_menu_visibility_start_time)->toStartWith('13:30');
});

test('category CRUD works for restaurant settings', function () {
    $this->actingAs($this->admin, 'sanctum');

    $created = $this->postJson('/api/admin/restaurant/categories', [
        'title' => 'Getraenke',
        'sort_order' => 40,
    ]);

    $created->assertCreated()
        ->assertJsonPath('data.title', 'Getraenke');

    $categoryId = $created->json('data.id');

    $this->putJson("/api/admin/restaurant/categories/{$categoryId}", [
        'title' => 'Dessert Spezial',
        'sort_order' => 60,
    ])->assertOk()
        ->assertJsonPath('data.title', 'Dessert Spezial');

    $this->deleteJson("/api/admin/restaurant/categories/{$categoryId}")
        ->assertNoContent();

    $this->assertDatabaseMissing('restaurant_categories', [
        'id' => $categoryId,
    ]);
});

test('ingredient icon CRUD works with svg upload and title ordering', function () {
    $this->actingAs($this->admin, 'sanctum');

    $created = $this->post('/api/admin/restaurant/ingredient_icons', [
        'title' => 'Schwein',
        'image' => UploadedFile::fake()->create('pork.svg', 10, 'image/svg+xml'),
    ], ['Accept' => 'application/json']);

    $created->assertCreated()
        ->assertJsonPath('data.title', 'Schwein');

    $iconId = $created->json('data.id');
    $icon = RestaurantIngredientIcon::query()->findOrFail($iconId);
    $imagePath = $icon->image_path;
    Storage::disk('local')->assertExists($imagePath);
    Storage::disk('public')->assertMissing($imagePath);
    $created->assertJsonPath('data.image_url', route('restaurant.ingredient-icon', $icon));

    $updated = $this->post("/api/admin/restaurant/ingredient_icons/{$iconId}", [
        '_method' => 'PUT',
        'title' => 'Schwein deutlich',
        'remove_image' => '1',
    ], ['Accept' => 'application/json']);

    $updated->assertOk()
        ->assertJsonPath('data.title', 'Schwein deutlich');

    $icon->refresh();
    expect($icon->image_path)->toBeNull();
    Storage::disk('local')->assertMissing($imagePath);

    $this->deleteJson("/api/admin/restaurant/ingredient_icons/{$iconId}")
        ->assertNoContent();
});

test('restaurant ingredient icons can be synced manually from the private directory', function () {
    Storage::disk('local')->put('restaurant/ingredient_icons/Fisch.svg', '<svg xmlns="http://www.w3.org/2000/svg"></svg>');
    Storage::disk('local')->put('restaurant/ingredient_icons/Schwein.svg', '<svg xmlns="http://www.w3.org/2000/svg"></svg>');
    Storage::disk('local')->put('restaurant/ingredient_icons/Österreich.svg', '<svg xmlns="http://www.w3.org/2000/svg"></svg>');

    $this->actingAs($this->admin, 'sanctum');

    $listing = $this->getJson('/api/admin/restaurant/ingredient_icons/private-directory');

    $listing->assertOk()
        ->assertJsonPath('source_directory', 'storage/app/private/restaurant/ingredient_icons');

    $response = $this->postJson('/api/admin/restaurant/ingredient_icons/sync-private', [
        'paths' => [
            'restaurant/ingredient_icons/Fisch.svg',
            'restaurant/ingredient_icons/Österreich.svg',
        ],
    ]);

    $response->assertOk();

    expect(collect($response->json('data'))->pluck('title')->all())
        ->toEqual(['Fisch', 'Österreich']);

    $this->assertDatabaseHas('restaurant_ingredient_icons', [
        'school_id' => $this->school->id,
        'title' => 'Fisch',
        'image_path' => 'restaurant/ingredient_icons/Fisch.svg',
    ]);

    $this->assertDatabaseMissing('restaurant_ingredient_icons', [
        'school_id' => $this->school->id,
        'title' => 'Schwein',
    ]);
});

test('ingredient icon upload only accepts svg files', function () {
    $this->actingAs($this->admin, 'sanctum');

    $this->post('/api/admin/restaurant/ingredient_icons', [
        'title' => 'Kein SVG',
        'image' => UploadedFile::fake()->image('pork.png'),
    ], ['Accept' => 'application/json'])
        ->assertStatus(422)
        ->assertJsonValidationErrors(['image']);
});

test('cannot delete category or ingredient icon while in use', function () {
    $this->actingAs($this->admin, 'sanctum');

    $category = RestaurantCategory::factory()->forSchool($this->school)->create([
        'title' => 'Hauptspeise',
    ]);
    $icon = RestaurantIngredientIcon::factory()->forSchool($this->school)->create([
        'title' => 'Fisch',
    ]);
    $food = RestaurantFood::factory()
        ->forUser($this->admin)
        ->forCategory($category)
        ->create();
    $food->ingredientIcons()->sync([$icon->id]);

    $this->deleteJson("/api/admin/restaurant/categories/{$category->id}")
        ->assertStatus(409);

    $this->deleteJson("/api/admin/restaurant/ingredient_icons/{$icon->id}")
        ->assertStatus(409);
});

test('manual ingredient icon sync merges legacy Oesterreich icon into Österreich', function () {
    Storage::disk('local')->put('restaurant/ingredient_icons/Österreich.svg', '<svg xmlns="http://www.w3.org/2000/svg"></svg>');

    RestaurantIngredientIcon::factory()->forSchool($this->school)->create([
        'title' => 'Oesterreich',
        'image_path' => 'restaurant/ingredient_icons/Österreich.svg',
        'sort_order' => 10,
    ]);

    RestaurantIngredientIcon::factory()->forSchool($this->school)->create([
        'title' => 'Österreich',
        'image_path' => 'restaurant/ingredient_icons/Österreich.svg',
        'sort_order' => 20,
    ]);

    $this->actingAs($this->admin, 'sanctum');

    $response = $this->postJson('/api/admin/restaurant/ingredient_icons/sync-private', [
        'paths' => ['restaurant/ingredient_icons/Österreich.svg'],
    ]);

    $response->assertOk();
    expect(collect($response->json('data'))->pluck('title')->filter(fn (string $title): bool => $title === 'Österreich'))
        ->toHaveCount(1);

    expect(RestaurantIngredientIcon::query()
        ->where('school_id', $this->school->id)
        ->whereIn('title', ['Oesterreich', 'Österreich'])
        ->count())->toBe(1);
});
