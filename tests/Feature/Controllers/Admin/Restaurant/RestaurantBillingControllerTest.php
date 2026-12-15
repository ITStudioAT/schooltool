<?php

use App\Models\RestaurantBilling;
use App\Models\RestaurantEatingTime;
use App\Models\RestaurantMenu;
use App\Models\RestaurantMenuPlan;
use App\Models\RestaurantMenuPlanBooking;
use App\Models\RestaurantMenuPlanEntry;
use App\Models\School;
use App\Models\User;
use App\Services\RestaurantBillingPdfService;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\File;
use Spatie\Permission\Models\Role;

uses(RefreshDatabase::class);

beforeEach(function () {
    collect(['admin', 'lunch_admin', 'teacher'])->each(function (string $role): void {
        Role::firstOrCreate(['name' => $role, 'guard_name' => 'web']);
    });

    $this->school = School::factory()->create();
    enableSchoolToolModuleForTests($this->school, 'restaurant');
    grantSchoolToolLicenceForTests($this->school, 'Restaurant');
    $this->otherSchool = School::factory()->create();

    $this->admin = User::factory()->create(['school_id' => $this->school->id, 'schoolyear_id' => null]);
    $this->admin->assignRole('admin');

    $this->teacher = User::factory()->create(['school_id' => $this->school->id, 'schoolyear_id' => null]);
    $this->teacher->assignRole('teacher');

    $this->menu = RestaurantMenu::factory()->create(['school_id' => $this->school->id, 'title' => 'Pasta']);
    $this->eatingTime = RestaurantEatingTime::factory()->create(['school_id' => $this->school->id, 'eating_time' => '11:30:00']);
});

test('restaurant billings index returns recent billings and week availability for current school', function () {
    $firstPlan = RestaurantMenuPlan::factory()->create([
        'school_id' => $this->school->id,
        'start_date' => '2026-03-23',
        'end_date' => '2026-03-27',
    ]);
    $secondPlan = RestaurantMenuPlan::factory()->create([
        'school_id' => $this->school->id,
        'start_date' => '2026-03-30',
        'end_date' => '2026-04-03',
    ]);

    $firstEntry = RestaurantMenuPlanEntry::factory()->create([
        'restaurant_menu_plan_id' => $firstPlan->id,
        'plan_date' => '2026-03-24',
        'restaurant_menu_id' => $this->menu->id,
        'price' => '5.20',
    ]);
    $secondEntry = RestaurantMenuPlanEntry::factory()->create([
        'restaurant_menu_plan_id' => $secondPlan->id,
        'plan_date' => '2026-03-31',
        'restaurant_menu_id' => $this->menu->id,
        'price' => '5.20',
    ]);

    RestaurantMenuPlanBooking::query()->create([
        'school_id' => $this->school->id,
        'user_id' => $this->admin->id,
        'restaurant_menu_plan_entry_id' => $firstEntry->id,
        'restaurant_eating_time_id' => $this->eatingTime->id,
        'price' => 5.20,
        'quantity' => 2,
        'booked_at' => now(),
    ]);
    RestaurantMenuPlanBooking::query()->create([
        'school_id' => $this->school->id,
        'user_id' => $this->admin->id,
        'restaurant_menu_plan_entry_id' => $secondEntry->id,
        'restaurant_eating_time_id' => $this->eatingTime->id,
        'price' => 5.20,
        'quantity' => 1,
        'booked_at' => now(),
    ]);

    RestaurantBilling::factory()->create([
        'school_id' => $this->school->id,
        'created_by_user_id' => $this->admin->id,
        'start_date' => '2026-03-23',
        'end_date' => '2026-03-29',
        'weeks_count' => 1,
        'bookings_count' => 2,
        'total_amount' => '10.40',
        'snapshot' => [
            'rows' => [],
            'overall_total_amount' => '10.40',
            'overall_total_amount_label' => '10,40 €',
            'overall_total_quantity' => 2,
        ],
    ]);

    RestaurantBilling::factory()->create([
        'school_id' => $this->otherSchool->id,
        'start_date' => '2026-03-23',
        'end_date' => '2026-03-29',
    ]);

    $this->actingAs($this->admin, 'sanctum')
        ->getJson('/api/admin/restaurant/billings')
        ->assertOk()
        ->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.period_label', 'KW 13/2026')
        ->assertJsonCount(2, 'weeks')
        ->assertJsonPath('weeks.0.week_start', '2026-03-23')
        ->assertJsonPath('weeks.0.is_billed', true)
        ->assertJsonPath('weeks.1.week_start', '2026-03-30')
        ->assertJsonPath('weeks.1.is_billed', false);
});

test('restaurant billing store creates a billing for connected weeks with grouped totals', function () {
    $secondUser = User::factory()->create([
        'school_id' => $this->school->id,
        'schoolyear_id' => null,
        'first_name' => 'Berta',
        'last_name' => 'Buffet',
    ]);

    $firstPlan = RestaurantMenuPlan::factory()->create([
        'school_id' => $this->school->id,
        'start_date' => '2026-03-23',
        'end_date' => '2026-03-27',
    ]);
    $secondPlan = RestaurantMenuPlan::factory()->create([
        'school_id' => $this->school->id,
        'start_date' => '2026-03-30',
        'end_date' => '2026-04-03',
    ]);

    $weekOneEntry = RestaurantMenuPlanEntry::factory()->create([
        'restaurant_menu_plan_id' => $firstPlan->id,
        'plan_date' => '2026-03-24',
        'restaurant_menu_id' => $this->menu->id,
        'price' => '5.20',
    ]);
    $weekTwoEntry = RestaurantMenuPlanEntry::factory()->create([
        'restaurant_menu_plan_id' => $secondPlan->id,
        'plan_date' => '2026-03-31',
        'restaurant_menu_id' => $this->menu->id,
        'price' => '6.10',
    ]);

    RestaurantMenuPlanBooking::query()->create([
        'school_id' => $this->school->id,
        'user_id' => $this->admin->id,
        'restaurant_menu_plan_entry_id' => $weekOneEntry->id,
        'restaurant_eating_time_id' => $this->eatingTime->id,
        'price' => 5.20,
        'quantity' => 2,
        'booked_at' => now(),
    ]);
    RestaurantMenuPlanBooking::query()->create([
        'school_id' => $this->school->id,
        'user_id' => $this->admin->id,
        'restaurant_menu_plan_entry_id' => $weekTwoEntry->id,
        'restaurant_eating_time_id' => $this->eatingTime->id,
        'price' => 6.10,
        'quantity' => 1,
        'booked_at' => now(),
    ]);
    RestaurantMenuPlanBooking::query()->create([
        'school_id' => $this->school->id,
        'user_id' => $secondUser->id,
        'restaurant_menu_plan_entry_id' => $weekOneEntry->id,
        'restaurant_eating_time_id' => $this->eatingTime->id,
        'price' => 5.20,
        'quantity' => 3,
        'booked_at' => now(),
    ]);

    $response = $this->actingAs($this->admin, 'sanctum')
        ->postJson('/api/admin/restaurant/billings', [
            'weeks' => ['2026-03-23', '2026-03-30'],
        ]);

    $response->assertCreated()
        ->assertJsonPath('data.start_date', '2026-03-23')
        ->assertJsonPath('data.end_date', '2026-04-05')
        ->assertJsonPath('data.weeks_count', 2)
        ->assertJsonPath('data.bookings_count', 6)
        ->assertJsonPath('data.total_amount', '32.10');

    $billing = RestaurantBilling::query()->firstOrFail();

    expect($billing->weeks_count)->toBe(2)
        ->and($billing->bookings_count)->toBe(6)
        ->and((string) $billing->total_amount)->toBe('32.10')
        ->and($billing->snapshot['overall_total_amount'])->toBe('32.10')
        ->and($billing->snapshot['rows'])->toHaveCount(2)
        ->and(
            collect($billing->snapshot['rows'])
                ->map(fn (array $row): int => count($row['price_lines']))
                ->sort()
                ->values()
                ->all()
        )->toBe([1, 2]);
});

test('restaurant billing creation rejects overlapping billed periods', function () {
    RestaurantBilling::factory()->create([
        'school_id' => $this->school->id,
        'created_by_user_id' => $this->admin->id,
        'start_date' => '2026-03-23',
        'end_date' => '2026-04-05',
        'weeks_count' => 2,
    ]);

    $this->actingAs($this->admin, 'sanctum')
        ->postJson('/api/admin/restaurant/billings', [
            'weeks' => ['2026-03-30'],
        ])
        ->assertConflict();
});

test('restaurant billing print downloads a pdf for the current school', function () {
    $billing = RestaurantBilling::factory()->create([
        'school_id' => $this->school->id,
        'created_by_user_id' => $this->admin->id,
        'start_date' => '2026-03-23',
        'end_date' => '2026-03-29',
    ]);

    $tempPath = storage_path('framework/testing/restaurant-billing-test.pdf');

    File::ensureDirectoryExists(dirname($tempPath));
    File::put($tempPath, 'pdf-test');

    $mock = Mockery::mock(RestaurantBillingPdfService::class);
    $mock->shouldReceive('createPdf')
        ->once()
        ->andReturn($tempPath);

    $this->app->instance(RestaurantBillingPdfService::class, $mock);

    $this->actingAs($this->admin, 'sanctum')
        ->get("/api/admin/restaurant/billings/{$billing->id}/print")
        ->assertSuccessful()
        ->assertDownload('restaurant-billing-test.pdf')
        ->assertHeader('content-type', 'application/pdf');
});

test('restaurant billing preview renders a pdf without creating a billing', function () {
    $plan = RestaurantMenuPlan::factory()->create([
        'school_id' => $this->school->id,
        'start_date' => '2026-03-23',
        'end_date' => '2026-03-27',
    ]);

    $entry = RestaurantMenuPlanEntry::factory()->create([
        'restaurant_menu_plan_id' => $plan->id,
        'plan_date' => '2026-03-24',
        'restaurant_menu_id' => $this->menu->id,
        'price' => '5.20',
    ]);

    RestaurantMenuPlanBooking::query()->create([
        'school_id' => $this->school->id,
        'user_id' => $this->admin->id,
        'restaurant_menu_plan_entry_id' => $entry->id,
        'restaurant_eating_time_id' => $this->eatingTime->id,
        'price' => 5.20,
        'quantity' => 2,
        'booked_at' => now(),
    ]);

    $tempPath = storage_path('framework/testing/restaurant-billing-preview-test.pdf');

    File::ensureDirectoryExists(dirname($tempPath));
    File::put($tempPath, 'pdf-test');

    $mock = Mockery::mock(RestaurantBillingPdfService::class);
    $mock->shouldReceive('createPdf')
        ->once()
        ->andReturn($tempPath);

    $this->app->instance(RestaurantBillingPdfService::class, $mock);

    $this->actingAs($this->admin, 'sanctum')
        ->get('/api/admin/restaurant/billings/preview?weeks%5B0%5D=2026-03-23')
        ->assertSuccessful()
        ->assertHeader('content-type', 'application/pdf')
        ->assertHeader('content-disposition', 'inline; filename="restaurant-billing-preview-test.pdf"');

    expect(RestaurantBilling::query()->count())->toBe(0);
});

test('independent week selection bills only checked weeks and leaves gaps open for a later billing', function () {
    $entries = [];
    $plans = [];
    foreach (['2026-03-23' => 2, '2026-03-30' => 100, '2026-04-06' => 3] as $week => $price) {
        $plans[$week] = RestaurantMenuPlan::factory()->create(['school_id' => $this->school->id, 'start_date' => $week, 'end_date' => Carbon::parse($week)->addDays(4)->toDateString()]);
        $entries[$week] = RestaurantMenuPlanEntry::factory()->create(['restaurant_menu_plan_id' => $plans[$week]->id, 'restaurant_menu_id' => $this->menu->id, 'plan_date' => $week, 'price' => $price]);
        RestaurantMenuPlanBooking::query()->create(['school_id' => $this->school->id, 'user_id' => $this->admin->id, 'restaurant_menu_plan_entry_id' => $entries[$week]->id, 'price' => $price, 'quantity' => 1, 'booked_at' => now()]);
    }
    $selected = ['2026-03-23', '2026-04-06'];
    $response = $this->actingAs($this->admin, 'sanctum')->postJson('/api/admin/restaurant/billings', ['weeks' => $selected])->assertCreated()
        ->assertJsonPath('data.weeks_count', 2)->assertJsonPath('data.bookings_count', 2)->assertJsonPath('data.total_amount', '5.00')->assertJsonPath('data.week_starts', $selected);
    $billing = RestaurantBilling::query()->findOrFail($response->json('data.id'));
    expect($billing->snapshot['week_starts'])->toBe($selected)->and($billing->coversDate('2026-03-30'))->toBeFalse()
        ->and($billing->coversDate('2026-04-07'))->toBeTrue()->and($billing->coversPeriod('2026-03-30', '2026-04-05'))->toBeFalse()
        ->and(RestaurantBilling::query()->coveringDate('2026-03-30')->exists())->toBeFalse();
    $this->getJson('/api/admin/restaurant/billings')->assertJsonPath('weeks.0.is_billed', true)->assertJsonPath('weeks.1.is_billed', false)->assertJsonPath('weeks.2.is_billed', true);
    $this->getJson('/api/admin/restaurant/menu-plans/'.$plans['2026-03-30']->id)->assertJsonPath('data.can_delete', true)->assertJsonPath('data.entries.0.can_manage_bookings', true);
    $this->getJson('/api/admin/restaurant/menu-plans/'.$plans['2026-03-23']->id)->assertJsonPath('data.can_delete', false)->assertJsonPath('data.entries.0.can_manage_bookings', false);
    $this->postJson('/api/admin/restaurant/billings', ['weeks' => ['2026-03-30']])->assertCreated()->assertJsonPath('data.total_amount', '100.00');
    $this->postJson('/api/admin/restaurant/billings', ['weeks' => $selected])->assertConflict();
    expect(RestaurantBilling::query()->count())->toBe(2);
});

function createRestaurantBillingTestDays(School $school, User $user, RestaurantMenu $menu, array $dates): void
{
    $plan = RestaurantMenuPlan::factory()->create([
        'school_id' => $school->id,
        'start_date' => min($dates),
        'end_date' => max($dates),
    ]);
    foreach ($dates as $date) {
        $entry = RestaurantMenuPlanEntry::factory()->create([
            'restaurant_menu_plan_id' => $plan->id,
            'restaurant_menu_id' => $menu->id,
            'plan_date' => $date,
            'price' => '2.50',
        ]);
        RestaurantMenuPlanBooking::query()->create([
            'school_id' => $school->id,
            'user_id' => $user->id,
            'restaurant_menu_plan_entry_id' => $entry->id,
            'price' => '2.50',
            'quantity' => 1,
            'booked_at' => now(),
        ]);
    }
}

test('date selection uses the same inclusive period for preview, snapshot and reprint', function () {
    createRestaurantBillingTestDays($this->school, $this->admin, $this->menu, ['2026-11-30', '2026-12-03', '2026-12-04']);
    RestaurantBilling::factory()->create(['school_id' => $this->school->id, 'start_date' => '2026-11-23', 'end_date' => '2026-11-29']);
    $url = '/api/admin/restaurant/billings';
    $selection = ['date_from' => '2026-11-30', 'date_to' => '2026-12-03'];

    $this->actingAs($this->admin, 'sanctum');
    $preview = $this->get($url.'/preview?'.http_build_query($selection))->assertOk()->assertHeader('content-type', 'application/pdf');
    expect(file_get_contents($preview->baseResponse->getFile()->getPathname(), false, null, 0, 5))->toBe('%PDF-')
        ->and(RestaurantBilling::count())->toBe(1);

    $response = $this->postJson($url, $selection)->assertCreated()
        ->assertJsonPath('data.date_range_label', '30.11.2026 - 03.12.2026')
        ->assertJsonPath('data.total_amount', '5.00')->assertJsonPath('data.bookings_count', 2);
    $billing = RestaurantBilling::findOrFail($response->json('data.id'));
    expect($billing->snapshot['rows'][0]['total_quantity'])->toBe(2)
        ->and($billing->coversDate('2026-12-04'))->toBeFalse()
        ->and(RestaurantBilling::query()->coveringDate('2026-12-03')->exists())->toBeTrue()
        ->and(RestaurantBilling::query()->coveringDate('2026-12-04')->exists())->toBeFalse();
    $this->get($url.'/'.$billing->id.'/print')->assertOk()->assertHeader('content-type', 'application/pdf');

    $this->getJson($url)->assertJsonPath('weeks.1.open_ranges', [['from' => '2026-12-04', 'to' => '2026-12-06']]);
    $this->postJson($url, $selection)->assertConflict();
    $this->postJson($url, ['weeks' => ['2026-11-30']])->assertConflict();
    $this->postJson($url, ['date_from' => '2026-12-03', 'date_to' => '2026-12-06'])->assertConflict()
        ->assertJsonFragment(['message' => 'Bereits abgerechnet: 03.12.2026 – 03.12.2026. Bitte wählen Sie offene Tage aus.']);
    $this->postJson($url, ['date_from' => '2026-12-04', 'date_to' => '2026-12-06'])->assertCreated()->assertJsonPath('data.total_amount', '2.50');
    $this->getJson($url)->assertJsonPath('weeks.1.is_billed', true)->assertJsonPath('weeks.1.open_ranges', []);
});

test('a week can be split repeatedly and every remaining segment billed on its own', function () {
    $dates = ['2026-11-30', '2026-12-01', '2026-12-02', '2026-12-03', '2026-12-04', '2026-12-05', '2026-12-06'];
    createRestaurantBillingTestDays($this->school, $this->admin, $this->menu, $dates);
    RestaurantBilling::factory()->create(['school_id' => $this->school->id, 'start_date' => '2026-11-23', 'end_date' => '2026-11-29']);
    $url = '/api/admin/restaurant/billings';
    $this->actingAs($this->admin, 'sanctum');
    foreach ([1, 4] as $index) {
        $this->postJson($url, ['date_from' => $dates[$index], 'date_to' => $dates[$index]])->assertCreated()->assertJsonPath('data.bookings_count', 1);
    }
    $ranges = [['from' => $dates[0], 'to' => $dates[0]], ['from' => $dates[2], 'to' => $dates[3]], ['from' => $dates[5], 'to' => $dates[6]]];
    $this->getJson($url)->assertJsonPath('weeks.1.open_ranges', $ranges);
    foreach ($ranges as $range) {
        $this->postJson($url, ['date_from' => $range['from'], 'date_to' => $range['to']])->assertCreated();
    }
    $this->getJson($url)->assertJsonPath('weeks.1.open_ranges', []);
    expect((int) RestaurantBilling::sum('bookings_count'))->toBe(7);
});

test('an inclusive date range spans ISO years and leaves legacy nonconsecutive weeks intact', function () {
    $url = '/api/admin/restaurant/billings';
    $this->actingAs($this->admin, 'sanctum');
    createRestaurantBillingTestDays($this->school, $this->admin, $this->menu, ['2020-12-15', '2021-01-01', '2021-01-04', '2021-01-12']);
    $this->postJson($url, ['weeks' => ['2020-12-14', '2021-01-11']])->assertCreated();
    $this->postJson($url, ['date_from' => '2020-12-31', 'date_to' => '2021-01-04'])->assertCreated()
        ->assertJsonPath('data.week_starts', ['2020-12-28', '2021-01-04'])
        ->assertJsonPath('data.period_label', 'KW 53/2020 - KW 01/2021')
        ->assertJsonPath('data.weeks_count', 2)->assertJsonPath('data.total_amount', '5.00');
    $this->getJson($url)->assertJsonPath('weeks.1.open_ranges', [['from' => '2020-12-28', 'to' => '2020-12-30']])
        ->assertJsonPath('weeks.2.open_ranges', [['from' => '2021-01-05', 'to' => '2021-01-10']]);
});

test('preview and creation both reject incomplete, inverted, mixed or empty periods', function (array $payload) {
    $url = '/api/admin/restaurant/billings';
    $this->actingAs($this->admin, 'sanctum')->getJson($url.'/preview?'.http_build_query($payload))->assertUnprocessable();
    $this->postJson($url, $payload)->assertUnprocessable();
    expect(RestaurantBilling::count())->toBe(0);
})->with([
    [['date_from' => '2026-11-30']],
    [['date_to' => '2026-11-30']],
    [['date_from' => '2026-12-01', 'date_to' => '2026-11-30']],
    [['weeks' => ['2026-11-30'], 'date_from' => '2026-11-30', 'date_to' => '2026-11-30']],
    [['date_from' => '2026-11-30', 'date_to' => '2026-11-30']],
]);
