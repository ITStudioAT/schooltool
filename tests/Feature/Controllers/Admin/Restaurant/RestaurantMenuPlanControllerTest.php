<?php

use App\Models\Import116;
use App\Models\RestaurantBilling;
use App\Models\RestaurantEatingTime;
use App\Models\RestaurantFood;
use App\Models\RestaurantIngredientIcon;
use App\Models\RestaurantMenu;
use App\Models\RestaurantMenuPlan;
use App\Models\RestaurantMenuPlanBooking;
use App\Models\RestaurantMenuPlanEntry;
use App\Models\School;
use App\Models\SchoolTool;
use App\Models\Schoolyear;
use App\Models\User;
use App\Services\RestaurantBillingService;
use App\Services\RestaurantBookingService;
use App\Services\RestaurantMenuPlanPdfService;
use App\Services\RestaurantService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\File;
use Spatie\Permission\Models\Role;

uses(RefreshDatabase::class);

beforeEach(function () {
    collect(['super_admin', 'admin', 'lunch_admin', 'lunch_user', 'teacher'])->each(function (string $role): void {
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

    $this->icon = RestaurantIngredientIcon::factory()->forSchool($this->school)->create([
        'title' => 'Fisch',
        'image_path' => 'restaurant/ingredient-icons/fisch.svg',
    ]);
    $food = RestaurantFood::factory()->forSchool($this->school)->create([
        'title' => 'Gemuesesuppe',
        'description' => 'Mit Kraeutern',
        'allergens' => ['A', 'G'],
        'food_image_path' => 'restaurant/foods/suppe.jpg',
    ]);
    $food->ingredientIcons()->sync([$this->icon->id]);

    $this->menu = RestaurantMenu::factory()->create(['school_id' => $this->school->id]);
    $this->menu->foods()->sync([
        $food->id => ['course_number' => 1],
    ]);
    $this->food = $food;
    $this->eatingTime = RestaurantEatingTime::factory()->create(['school_id' => $this->school->id, 'eating_time' => '11:30:00']);
});

test('returns 401 when menu plans index is unauthenticated', function () {
    $this->getJson('/api/admin/restaurant/menu-plans')->assertUnauthorized();
});

test('bookings requires authentication and restaurant administration access', function () {
    $this->getJson('/api/admin/restaurant/bookings')->assertUnauthorized();
    $this->actingAs($this->teacher, 'sanctum')->getJson('/api/admin/restaurant/bookings')->assertForbidden();
});

test('bookings lists orderable menus by last name first name and ascending menu date within the school', function () {
    $this->travelTo(now()->setDate(2026, 3, 23)->startOfDay());
    $plan = RestaurantMenuPlan::factory()->create([
        'school_id' => $this->school->id, 'is_available' => true,
        'start_date' => '2026-04-06', 'end_date' => '2026-04-10',
    ]);
    $otherPlan = RestaurantMenuPlan::factory()->create(['school_id' => $this->otherSchool->id]);
    $anna = User::factory()->create(['school_id' => $this->school->id, 'first_name' => 'Anna', 'last_name' => 'Bauer']);
    $bert = User::factory()->create(['school_id' => $this->school->id, 'first_name' => 'Bert', 'last_name' => 'Bauer']);
    $zoe = User::factory()->create(['school_id' => $this->school->id, 'first_name' => 'Zoe', 'last_name' => 'Adler']);
    $foreignUser = User::factory()->create(['school_id' => $this->otherSchool->id]);

    $createBooking = function (User $user, RestaurantMenuPlan $menuPlan, string $date, string $title, ?int $schoolId = null): RestaurantMenuPlanBooking {
        $entry = RestaurantMenuPlanEntry::factory()->create([
            'restaurant_menu_plan_id' => $menuPlan->id,
            'restaurant_menu_id' => $this->menu->id,
            'plan_date' => $date,
            'menu_title' => $title,
        ]);

        return RestaurantMenuPlanBooking::query()->create([
            'school_id' => $schoolId ?? $user->school_id,
            'user_id' => $user->id,
            'restaurant_menu_plan_entry_id' => $entry->id,
            'price' => 8.50,
            'quantity' => 1,
            'booked_at' => now(),
        ]);
    };

    $late = $createBooking($anna, $plan, '2026-10-02', 'Menü Freitag');
    $bertBooking = $createBooking($bert, $plan, '2026-09-01', 'Menü September');
    $early = $createBooking($anna, $plan, '2026-04-01', 'Menü April');
    $adlerBooking = $createBooking($zoe, $plan, '2026-11-01', 'Menü November');
    $createBooking($foreignUser, $otherPlan, '2026-04-01', 'Andere Schule');
    $createBooking($anna, $otherPlan, '2026-04-01', 'Fremder Plan');
    $createBooking($foreignUser, $plan, '2026-04-01', 'Fremde Person', $this->school->id);
    $createBooking($anna, $plan, '2026-04-02', 'Fremde Buchung', $this->otherSchool->id);

    $response = $this->actingAs($this->admin, 'sanctum')
        ->getJson('/api/admin/restaurant/bookings')
        ->assertSuccessful()
        ->assertHeader('cache-control', 'max-age=0, no-store, private')
        ->assertJsonCount(4, 'data')
        ->assertJsonPath('data.1.person', 'Bauer Anna')
        ->assertJsonPath('data.1.date', '2026-04-01')
        ->assertJsonPath('data.1.menu', 'Menü April');

    expect(array_column($response->json('data'), 'id'))->toBe([
        $adlerBooking->id, $early->id, $late->id, $bertBooking->id,
    ]);
});

test('bookings returns an empty list for a school without bookings', function () {
    $this->admin->assignRole('lunch_admin');
    $this->admin->removeRole('admin');
    $this->actingAs($this->admin, 'sanctum')->getJson('/api/admin/restaurant/bookings')
        ->assertSuccessful()->assertJsonPath('data', []);
});

test('weekly bookings includes all plans in the week despite locks and deadlines and excludes other weeks and schools', function () {
    $this->travelTo(now()->setDate(2026, 10, 1)->setTime(18, 0));
    $includedIds = [];
    foreach ([
        ['2026-10-05', '2026-10-08', '2026-10-05', true, $this->school],
        ['2026-10-06', '2026-10-09', '2026-10-06', false, $this->school],
        ['2026-09-28', '2026-10-09', '2026-10-07', false, $this->school],
        ['2026-09-28', '2026-10-09', '2026-10-01', false, $this->school],
        ['2026-10-12', '2026-10-15', '2026-10-12', true, $this->school],
        ['2026-10-05', '2026-10-08', '2026-10-05', true, $this->otherSchool],
    ] as $index => [$start, $end, $date, $available, $school]) {
        $plan = RestaurantMenuPlan::factory()->create([
            'school_id' => $school->id, 'start_date' => $start, 'end_date' => $end,
            'is_available' => $available, 'use_individual_schedule_values' => true,
            'order_start_at' => '2026-09-01 00:00:00', 'order_end_at' => '2026-09-02 00:00:00',
        ]);
        $entry = RestaurantMenuPlanEntry::factory()->create([
            'restaurant_menu_plan_id' => $plan->id, 'restaurant_menu_id' => $this->menu->id, 'plan_date' => $date,
        ]);
        $booking = RestaurantMenuPlanBooking::query()->create([
            'school_id' => $school->id, 'user_id' => $this->admin->id,
            'restaurant_menu_plan_entry_id' => $entry->id, 'price' => 8.50, 'quantity' => 3,
        ]);
        if ($index < 3) {
            $includedIds[] = $booking->id;
        }
        if ($index === 0) {
            $foreignUser = User::factory()->create(['school_id' => $this->otherSchool->id]);
            RestaurantMenuPlanBooking::query()->create([
                'school_id' => $this->school->id, 'user_id' => $foreignUser->id,
                'restaurant_menu_plan_entry_id' => $entry->id, 'price' => 8.50, 'quantity' => 1,
            ]);
            RestaurantMenuPlanBooking::query()->create([
                'school_id' => $this->otherSchool->id, 'user_id' => User::factory()->create(['school_id' => $this->school->id])->id,
                'restaurant_menu_plan_entry_id' => $entry->id, 'price' => 8.50, 'quantity' => 1,
            ]);
        }
    }
    $response = $this->actingAs($this->admin, 'sanctum')
        ->getJson('/api/admin/restaurant/bookings?week_start=2026-10-05')
        ->assertSuccessful()->assertJsonCount(3, 'data')
        ->assertJsonPath('meta.selected_week', [
            'calendar_week' => 41, 'week_year' => 2026, 'start_date' => '2026-10-05', 'end_date' => '2026-10-09',
        ]);
    expect(array_column($response->json('data'), 'id'))->toBe($includedIds);
    $week = collect(app(RestaurantService::class)->menuPlanWeeksForUser($this->admin))->firstWhere('week_start', '2026-10-05');
    expect($week['bookings_count'])->toBe(count($includedIds));
    $this->getJson('/api/admin/restaurant/bookings')->assertSuccessful()->assertJsonPath('data', []);
});

test('weekly bookings validates the selected week start', function (string $weekStart) {
    $this->actingAs($this->admin, 'sanctum')
        ->getJson('/api/admin/restaurant/bookings?week_start='.$weekStart)->assertUnprocessable();
})->with(['2026-10-06', '2026-02-30', 'invalid']);

test('weekly bookings identifies an existing empty plan week', function () {
    RestaurantMenuPlan::factory()->create([
        'school_id' => $this->school->id, 'start_date' => '2026-10-05', 'end_date' => '2026-10-08', 'is_available' => false,
    ]);
    $this->actingAs($this->admin, 'sanctum')->getJson('/api/admin/restaurant/bookings?week_start=2026-10-05')
        ->assertSuccessful()->assertJsonPath('data', [])
        ->assertJsonPath('meta.selected_week', [
            'calendar_week' => 41, 'week_year' => 2026, 'start_date' => '2026-10-05', 'end_date' => '2026-10-08',
        ]);
});

test('bookings uses the child recipient name and sorts it by last name', function () {
    $this->travelTo(now()->setDate(2026, 3, 23)->startOfDay());
    $plan = RestaurantMenuPlan::factory()->create([
        'school_id' => $this->school->id, 'is_available' => true,
        'start_date' => '2026-04-06', 'end_date' => '2026-04-10',
    ]);
    $child = Import116::factory()->forSchool($this->school)->importedBy($this->admin)->create([
        'first_name' => 'Zoe', 'last_name' => 'Adler', 'class' => '1A',
    ]);
    $this->admin->update(['first_name' => 'Anna', 'last_name' => 'Bauer']);
    foreach ([null, $child] as $recipient) {
        $entry = RestaurantMenuPlanEntry::factory()->create(['restaurant_menu_plan_id' => $plan->id]);
        RestaurantMenuPlanBooking::query()->create([
            'school_id' => $this->school->id,
            'user_id' => $this->admin->id,
            'restaurant_menu_plan_entry_id' => $entry->id,
            'child_name' => $recipient ? 'Zoe Adler' : null,
            'import116_id' => $recipient?->id,
            'child_type' => $recipient ? 'child' : null,
            'price' => 8.50,
            'quantity' => 1,
        ]);
    }

    $this->actingAs($this->admin, 'sanctum')->getJson('/api/admin/restaurant/bookings')
        ->assertSuccessful()->assertJsonCount(2, 'data')
        ->assertJsonPath('data.0.person', 'Adler Zoe, 1A')
        ->assertJsonPath('data.1.person', 'Bauer Anna');
});

test('bookings and overview count share the current orderable menu plan scope', function () {
    $this->travelTo(now()->setDate(2026, 3, 23)->startOfDay());
    $includedIds = [];

    foreach ([
        ['is_available' => true, 'start_date' => '2026-04-06', 'end_date' => '2026-04-10'],
        ['is_available' => true, 'start_date' => '2026-04-13', 'end_date' => '2026-04-17'],
        ['is_available' => false, 'start_date' => '2026-04-06', 'end_date' => '2026-04-10'],
        ['is_available' => true, 'start_date' => '2026-03-16', 'end_date' => '2026-03-20'],
        ['is_available' => true, 'start_date' => '2026-04-06', 'end_date' => '2026-04-10',
            'use_individual_schedule_values' => true, 'order_start_at' => '2026-03-24 00:00:00', 'order_end_at' => '2026-04-01 00:00:00'],
        ['is_available' => true, 'start_date' => '2026-04-06', 'end_date' => '2026-04-10',
            'use_individual_schedule_values' => true, 'order_start_at' => '2026-03-01 00:00:00', 'order_end_at' => '2026-03-22 23:59:59'],
    ] as $index => $attributes) {
        $plan = RestaurantMenuPlan::factory()->create(['school_id' => $this->school->id, ...$attributes]);
        $entry = RestaurantMenuPlanEntry::factory()->create([
            'restaurant_menu_plan_id' => $plan->id, 'plan_date' => $plan->start_date,
            'restaurant_menu_id' => $this->menu->id,
        ]);
        $booking = RestaurantMenuPlanBooking::query()->create([
            'school_id' => $this->school->id, 'user_id' => $this->admin->id,
            'restaurant_menu_plan_entry_id' => $entry->id, 'price' => 8.50, 'quantity' => 2,
        ]);

        if ($index < 2) {
            $includedIds[] = $booking->id;
        }
    }

    $response = $this->actingAs($this->admin, 'sanctum')->getJson('/api/admin/restaurant/bookings')
        ->assertSuccessful()->assertJsonCount(2, 'data');

    expect(array_column($response->json('data'), 'id'))->toBe($includedIds)
        ->and(app(RestaurantService::class)->bookedMenusCountForOrderablePlans($this->admin))->toBe(4);

    $this->travelTo(now()->setDate(2026, 5, 1));
    $this->getJson('/api/admin/restaurant/bookings')->assertSuccessful()->assertJsonPath('data', []);
    expect(app(RestaurantService::class)->bookedMenusCountForOrderablePlans($this->admin))->toBe(0);
});

test('bookings resolves the current schoolyear class through the user and ignores stale and foreign imports', function () {
    $this->travelTo(now()->setDate(2026, 3, 23)->startOfDay());
    $schoolyear = Schoolyear::factory()->create(['school_id' => $this->school->id]);
    $oldSchoolyear = Schoolyear::factory()->create(['school_id' => $this->school->id]);
    $this->admin->update(['schoolyear_id' => $schoolyear->id]);
    $student = User::factory()->create([
        'school_id' => $this->school->id, 'schoolyear_id' => $schoolyear->id,
        'first_name' => 'Felix', 'last_name' => 'Meier',
    ]);
    $current = Import116::factory()->forSchool($this->school)->importedBy($this->admin)->create([
        'schoolyear_id' => $schoolyear->id, 'first_name' => 'Felix', 'last_name' => 'Meier',
        'class' => '2B', 'user_id' => $student->id,
    ]);
    $old = Import116::factory()->forSchool($this->school)->importedBy($this->admin)->create([
        'schoolyear_id' => $oldSchoolyear->id, 'student_code' => $current->student_code,
        'first_name' => 'Felix', 'last_name' => 'Meier', 'class' => '1B', 'user_id' => $student->id,
    ]);
    Import116::factory()->forSchool($this->otherSchool)->importedBy($this->admin)->create([
        'schoolyear_id' => $schoolyear->id, 'first_name' => 'Felix', 'last_name' => 'Meier',
        'class' => 'Fremd', 'user_id' => $student->id,
    ]);
    $student->update(['import116_id' => $current->id]);
    Import116::factory()->forSchool($this->school)->importedBy($this->admin)->create([
        'schoolyear_id' => $schoolyear->id, 'first_name' => 'Felix', 'last_name' => 'Meier', 'class' => '3C',
    ]);
    $plan = RestaurantMenuPlan::factory()->create([
        'school_id' => $this->school->id, 'is_available' => true,
        'start_date' => '2026-04-06', 'end_date' => '2026-04-10',
    ]);
    foreach ([null, $old->id] as $importId) {
        $entry = RestaurantMenuPlanEntry::factory()->create(['restaurant_menu_plan_id' => $plan->id]);
        RestaurantMenuPlanBooking::query()->create([
            'school_id' => $this->school->id, 'user_id' => $student->id,
            'restaurant_menu_plan_entry_id' => $entry->id, 'price' => 8.50, 'quantity' => 1,
            'import116_id' => $importId, 'child_name' => $importId ? 'Felix Meier' : null,
        ]);
    }
    $this->actingAs($this->admin, 'sanctum')->getJson('/api/admin/restaurant/bookings')
        ->assertSuccessful()->assertJsonCount(2, 'data')
        ->assertJsonPath('data.0.person', 'Meier Felix, 2B')
        ->assertJsonPath('data.1.person', 'Meier Felix, 2B');
});

test('bookings identifies teachers from their role and stored sex', function (?string $sex, string $label) {
    $this->travelTo(now()->setDate(2026, 3, 23)->startOfDay());
    $this->teacher->update(['first_name' => 'Alex', 'last_name' => 'Bauer', 'sex' => $sex]);
    $plan = RestaurantMenuPlan::factory()->create([
        'school_id' => $this->school->id, 'is_available' => true,
        'start_date' => '2026-04-06', 'end_date' => '2026-04-10',
    ]);
    $entry = RestaurantMenuPlanEntry::factory()->create(['restaurant_menu_plan_id' => $plan->id]);
    RestaurantMenuPlanBooking::query()->create([
        'school_id' => $this->school->id, 'user_id' => $this->teacher->id,
        'restaurant_menu_plan_entry_id' => $entry->id, 'price' => 8.50, 'quantity' => 1,
    ]);
    $this->actingAs($this->admin, 'sanctum')->getJson('/api/admin/restaurant/bookings')
        ->assertSuccessful()->assertJsonPath('data.0.person', "Bauer Alex, {$label}");
})->with([
    ['m', 'Lehrer'], ['w', 'Lehrerin'], ['f', 'Lehrerin'], [null, 'Lehrkraft'], ['d', 'Lehrkraft'],
]);

test('returns 403 when role has no menu plan access', function () {
    $this->actingAs($this->teacher, 'sanctum')
        ->getJson('/api/admin/restaurant/menu-plans')
        ->assertForbidden();
});

test('index returns only plans from current school', function () {
    RestaurantMenuPlan::factory()->create(['school_id' => $this->school->id, 'start_date' => '2026-04-01', 'end_date' => '2026-04-05']);
    RestaurantMenuPlan::factory()->create(['school_id' => $this->otherSchool->id, 'start_date' => '2026-04-01', 'end_date' => '2026-04-05']);

    $this->actingAs($this->admin, 'sanctum')
        ->getJson('/api/admin/restaurant/menu-plans')
        ->assertOk()
        ->assertHeader('cache-control', 'max-age=0, no-store, private')
        ->assertJsonCount(1, 'data');
});

test('index returns booked menu counters for each entry day', function () {
    $plan = RestaurantMenuPlan::factory()->create([
        'school_id' => $this->school->id,
        'start_date' => '2026-04-01',
        'end_date' => '2026-04-05',
    ]);

    $entry = RestaurantMenuPlanEntry::factory()->create([
        'restaurant_menu_plan_id' => $plan->id,
        'plan_date' => '2026-04-03',
        'restaurant_menu_id' => $this->menu->id,
        'menu_title' => 'Freitagsmenue',
    ]);

    RestaurantMenuPlanBooking::query()->create([
        'school_id' => $this->school->id,
        'user_id' => $this->admin->id,
        'restaurant_menu_plan_entry_id' => $entry->id,
        'restaurant_eating_time_id' => $this->eatingTime->id,
        'price' => 8.50,
        'quantity' => 3,
        'booked_at' => now(),
    ]);

    $secondBookedUser = User::factory()->create(['school_id' => $this->school->id, 'schoolyear_id' => null]);

    RestaurantMenuPlanBooking::query()->create([
        'school_id' => $this->school->id,
        'user_id' => $secondBookedUser->id,
        'restaurant_menu_plan_entry_id' => $entry->id,
        'restaurant_eating_time_id' => $this->eatingTime->id,
        'price' => 8.50,
        'quantity' => 2,
        'booked_at' => now(),
    ]);

    $this->actingAs($this->admin, 'sanctum')
        ->getJson('/api/admin/restaurant/menu-plans')
        ->assertOk()
        ->assertHeader('cache-control', 'max-age=0, no-store, private')
        ->assertJsonPath('data.0.entries.0.plan_date', '2026-04-03')
        ->assertJsonPath('data.0.entries.0.booked_menu_count', 5);
});

test('index marks menu plans with billed entries', function () {
    $plan = RestaurantMenuPlan::factory()->create([
        'school_id' => $this->school->id,
        'start_date' => '2026-04-20',
        'end_date' => '2026-04-24',
    ]);

    RestaurantMenuPlanEntry::factory()->create([
        'restaurant_menu_plan_id' => $plan->id,
        'plan_date' => '2026-04-22',
        'restaurant_menu_id' => $this->menu->id,
        'menu_title' => 'Ofenkartoffel',
    ]);

    RestaurantBilling::factory()->create([
        'school_id' => $this->school->id,
        'created_by_user_id' => $this->admin->id,
        'start_date' => '2026-04-20',
        'end_date' => '2026-04-26',
    ]);

    $this->actingAs($this->admin, 'sanctum')
        ->getJson('/api/admin/restaurant/menu-plans')
        ->assertOk()
        ->assertJsonPath('data.0.has_billed_entries', true)
        ->assertJsonPath('data.0.entries.0.can_manage_bookings', false);
});

test('store creates menu plan with entries and eating times', function () {
    $this->actingAs($this->admin, 'sanctum');

    $response = $this->postJson('/api/admin/restaurant/menu-plans', [
        'title' => 'Testwoche',
        'start_date' => '2026-04-07',
        'end_date' => '2026-04-11',
        'is_available' => true,
        'visibility_start_mode' => 'scheduled',
        'visibility_start_week_offset' => 1,
        'visibility_start_day_of_week' => 2,
        'visibility_start_time' => '09:15',
        'order_start_mode' => 'scheduled',
        'order_start_week_offset' => 1,
        'order_start_day_of_week' => 2,
        'order_start_time' => '10:00',
        'order_end_week_offset' => 0,
        'order_end_day_of_week' => 5,
        'order_end_time' => '17:00',
        'visibility_end_mode' => 'week_end',
        'use_individual_schedule_values' => true,
        'visible_start_at' => '2026-04-01T09:15',
        'visible_end_at' => '2026-04-12T23:59',
        'order_start_at' => '2026-04-01T10:00',
        'order_end_at' => '2026-04-10T17:00',
        'entries' => [
            [
                'plan_date' => '2026-04-07',
                'menu_id' => $this->menu->id,
                'menu_title' => 'Montagsmenue',
                'price' => '8.50',
                'comments' => 'Ohne Sellerie servieren.',
                'food_ids' => [$this->food->id],
                'eating_time_ids' => [$this->eatingTime->id],
            ],
        ],
    ]);

    $response->assertCreated()
        ->assertJsonPath('data.title', 'Testwoche')
        ->assertJsonPath('data.start_date', '2026-04-07')
        ->assertJsonPath('data.is_available', true)
        ->assertJsonPath('data.visibility_start_mode', 'scheduled')
        ->assertJsonPath('data.order_start_mode', 'scheduled')
        ->assertJsonPath('data.visibility_end_mode', 'week_end')
        ->assertJsonPath('data.use_individual_schedule_values', true)
        ->assertJsonPath('data.visible_start_at', '2026-04-01T09:15')
        ->assertJsonPath('data.visible_end_at', '2026-04-12T23:59')
        ->assertJsonPath('data.order_start_at', '2026-04-01T10:00')
        ->assertJsonPath('data.order_end_at', '2026-04-10T17:00')
        ->assertJsonCount(1, 'data.entries')
        ->assertJsonPath('data.entries.0.menu_title', 'Montagsmenue')
        ->assertJsonPath('data.entries.0.price', '8.50')
        ->assertJsonPath('data.entries.0.comments', 'Ohne Sellerie servieren.')
        ->assertJsonPath('data.entries.0.has_foods_snapshot', true)
        ->assertJsonPath('data.entries.0.foods.0.id', $this->food->id)
        ->assertJsonPath('data.entries.0.foods.0.course_number', 1);

    expect(RestaurantMenuPlan::query()->where('school_id', $this->school->id)->count())->toBe(1);
    expect(RestaurantMenuPlan::query()->first()?->is_available)->toBeTrue();
    expect(RestaurantMenuPlan::query()->first()?->use_individual_schedule_values)->toBeTrue();
    expect(RestaurantMenuPlan::query()->first()?->visible_start_at?->format('Y-m-d\TH:i'))->toBe('2026-04-01T09:15');
    expect(RestaurantMenuPlanEntry::query()->count())->toBe(1);
    expect(RestaurantMenuPlanEntry::query()->first()?->foods_snapshot)->toBeArray();
});

test('show returns plan with entries and eating time details', function () {
    $plan = RestaurantMenuPlan::factory()->create([
        'school_id' => $this->school->id,
        'start_date' => '2026-04-07',
        'end_date' => '2026-04-11',
        'is_available' => true,
        'visibility_start_mode' => 'scheduled',
        'visibility_start_week_offset' => 1,
        'visibility_start_day_of_week' => 2,
        'visibility_start_time' => '09:15:00',
        'order_start_mode' => 'scheduled',
        'order_start_week_offset' => 1,
        'order_start_day_of_week' => 2,
        'order_start_time' => '10:00:00',
        'order_end_week_offset' => 0,
        'order_end_day_of_week' => 5,
        'order_end_time' => '17:00:00',
        'visibility_end_mode' => 'week_end',
        'visible_start_at' => '2026-04-01 09:15:00',
        'visible_end_at' => '2026-04-12 23:59:00',
        'order_start_at' => '2026-04-01 10:00:00',
        'order_end_at' => '2026-04-10 17:00:00',
    ]);
    $entry = RestaurantMenuPlanEntry::factory()->create([
        'restaurant_menu_plan_id' => $plan->id,
        'plan_date' => '2026-04-07',
        'restaurant_menu_id' => $this->menu->id,
        'menu_title' => 'Gemuesesuppe Spezial',
        'price' => '7.80',
        'comments' => 'Mit extra Brot.',
    ]);
    $entry->eatingTimes()->attach($this->eatingTime->id);

    $this->actingAs($this->admin, 'sanctum')
        ->getJson("/api/admin/restaurant/menu-plans/{$plan->id}")
        ->assertOk()
        ->assertHeader('cache-control', 'max-age=0, no-store, private')
        ->assertJsonPath('data.id', $plan->id)
        ->assertJsonPath('data.is_available', true)
        ->assertJsonPath('data.visibility_start_mode', 'scheduled')
        ->assertJsonPath('data.order_start_mode', 'scheduled')
        ->assertJsonPath('data.visibility_end_mode', 'week_end')
        ->assertJsonPath('data.use_individual_schedule_values', false)
        ->assertJsonPath('data.visible_start_at', '2026-04-01T09:15')
        ->assertJsonPath('data.visible_end_at', '2026-04-12T23:59')
        ->assertJsonPath('data.order_start_at', '2026-04-01T10:00')
        ->assertJsonPath('data.order_end_at', '2026-04-10T17:00')
        ->assertJsonPath('data.has_bookings', false)
        ->assertJsonPath('data.can_delete', true)
        ->assertJsonCount(1, 'data.entries')
        ->assertJsonPath('data.entries.0.eating_time_ids.0', $this->eatingTime->id)
        ->assertJsonPath('data.entries.0.eating_times.0.id', $this->eatingTime->id)
        ->assertJsonPath('data.entries.0.eating_times.0.eating_time', '11:30:00')
        ->assertJsonPath('data.entries.0.menu_title', 'Gemuesesuppe Spezial')
        ->assertJsonPath('data.entries.0.price', '7.80')
        ->assertJsonPath('data.entries.0.can_manage_bookings', true)
        ->assertJsonPath('data.entries.0.comments', 'Mit extra Brot.')
        ->assertJsonPath('data.entries.0.menu.foods.0.title', 'Gemuesesuppe')
        ->assertJsonPath('data.entries.0.menu.foods.0.description', 'Mit Kraeutern')
        ->assertJsonPath('data.entries.0.menu.foods.0.allergens.0', 'A')
        ->assertJsonPath('data.entries.0.menu.foods.0.ingredient_icons.0.title', 'Fisch')
        ->assertJsonPath(
            'data.entries.0.menu.foods.0.food_image_url',
            fn (string $url): bool => str_ends_with($url, '/storage/restaurant/foods/suppe.jpg'),
        );
});

test('show marks entries as not manageable when their week is already billed', function () {
    $plan = RestaurantMenuPlan::factory()->create([
        'school_id' => $this->school->id,
        'start_date' => '2026-04-20',
        'end_date' => '2026-04-24',
    ]);

    RestaurantMenuPlanEntry::factory()->create([
        'restaurant_menu_plan_id' => $plan->id,
        'plan_date' => '2026-04-22',
        'restaurant_menu_id' => $this->menu->id,
        'menu_title' => 'Ofenkartoffel',
    ]);

    RestaurantBilling::factory()->create([
        'school_id' => $this->school->id,
        'created_by_user_id' => $this->admin->id,
        'start_date' => '2026-04-20',
        'end_date' => '2026-04-26',
    ]);

    $this->actingAs($this->admin, 'sanctum')
        ->getJson("/api/admin/restaurant/menu-plans/{$plan->id}")
        ->assertOk()
        ->assertJsonPath('data.has_billed_entries', true)
        ->assertJsonPath('data.entries.0.can_manage_bookings', false);
});

test('update replaces entries', function () {
    $plan = RestaurantMenuPlan::factory()->create(['school_id' => $this->school->id, 'start_date' => '2026-04-07', 'end_date' => '2026-04-11']);
    RestaurantMenuPlanEntry::factory()->create([
        'restaurant_menu_plan_id' => $plan->id,
        'plan_date' => '2026-04-07',
        'restaurant_menu_id' => $this->menu->id,
    ]);

    $menu2 = RestaurantMenu::factory()->create(['school_id' => $this->school->id]);

    $this->actingAs($this->admin, 'sanctum')
        ->putJson("/api/admin/restaurant/menu-plans/{$plan->id}", [
            'title' => 'Aktualisiert',
            'start_date' => '2026-04-07',
            'end_date' => '2026-04-11',
            'is_available' => true,
            'visibility_start_mode' => 'scheduled',
            'visibility_start_week_offset' => 1,
            'visibility_start_day_of_week' => 2,
            'visibility_start_time' => '09:15',
            'order_start_mode' => 'scheduled',
            'order_start_week_offset' => 1,
            'order_start_day_of_week' => 2,
            'order_start_time' => '10:00',
            'order_end_week_offset' => 0,
            'order_end_day_of_week' => 5,
            'order_end_time' => '17:00',
            'visibility_end_mode' => 'week_end',
            'use_individual_schedule_values' => true,
            'visible_start_at' => '2026-04-01T09:15',
            'visible_end_at' => '2026-04-12T23:59',
            'order_start_at' => '2026-04-01T10:00',
            'order_end_at' => '2026-04-10T17:00',
            'entries' => [
                [
                    'plan_date' => '2026-04-08',
                    'menu_id' => $menu2->id,
                    'menu_title' => 'Dienstagsmenue',
                    'price' => '12.10',
                    'comments' => 'Mit Salat.',
                    'eating_time_ids' => [],
                ],
            ],
        ])
        ->assertOk()
        ->assertJsonPath('data.title', 'Aktualisiert')
        ->assertJsonPath('data.is_available', true)
        ->assertJsonPath('data.visibility_start_mode', 'scheduled')
        ->assertJsonPath('data.use_individual_schedule_values', true)
        ->assertJsonPath('data.visible_start_at', '2026-04-01T09:15')
        ->assertJsonPath('data.order_end_at', '2026-04-10T17:00')
        ->assertJsonCount(1, 'data.entries')
        ->assertJsonPath('data.entries.0.plan_date', '2026-04-08')
        ->assertJsonPath('data.entries.0.menu_title', 'Dienstagsmenue')
        ->assertJsonPath('data.entries.0.price', '12.10')
        ->assertJsonPath('data.entries.0.comments', 'Mit Salat.');

    expect($plan->fresh()?->is_available)->toBeTrue();
    expect($plan->fresh()?->use_individual_schedule_values)->toBeTrue();
    expect($plan->fresh()?->order_end_at?->format('Y-m-d\TH:i'))->toBe('2026-04-10T17:00');
    expect(RestaurantMenuPlanEntry::query()->where('restaurant_menu_plan_id', $plan->id)->count())->toBe(1);
});

test('update stores plan specific food snapshots without changing the base menu', function () {
    $plan = RestaurantMenuPlan::factory()->create(['school_id' => $this->school->id, 'start_date' => '2026-04-07', 'end_date' => '2026-04-11']);
    $entry = RestaurantMenuPlanEntry::factory()->create([
        'restaurant_menu_plan_id' => $plan->id,
        'plan_date' => '2026-04-07',
        'restaurant_menu_id' => $this->menu->id,
    ]);

    $secondFood = RestaurantFood::factory()->forSchool($this->school)->create(['title' => 'Kartoffelsalat']);

    $this->actingAs($this->admin, 'sanctum')
        ->putJson("/api/admin/restaurant/menu-plans/{$plan->id}", [
            'title' => 'Aktualisiert',
            'start_date' => '2026-04-07',
            'end_date' => '2026-04-11',
            'is_available' => false,
            'visibility_start_mode' => 'when_available',
            'order_start_mode' => 'when_available',
            'order_end_week_offset' => 0,
            'order_end_day_of_week' => 5,
            'order_end_time' => '17:00',
            'visibility_end_mode' => 'plan_end',
            'entries' => [
                [
                    'id' => $entry->id,
                    'plan_date' => '2026-04-07',
                    'menu_id' => $this->menu->id,
                    'menu_title' => 'Montagsmenue',
                    'price' => '8.50',
                    'foods' => [
                        [
                            'id' => $secondFood->id,
                            'title' => 'Kartoffelsalat Spezial',
                            'description' => 'Nur in diesem Menüplan',
                            'allergens' => ['M'],
                            'price' => '3.50',
                            'category' => [
                                'id' => $secondFood->restaurant_category_id,
                                'title' => 'Salat',
                            ],
                            'ingredient_icons' => [],
                        ],
                    ],
                    'eating_time_ids' => [],
                ],
            ],
        ])
        ->assertOk()
        ->assertJsonPath('data.entries.0.has_foods_snapshot', true)
        ->assertJsonPath('data.entries.0.foods.0.id', $secondFood->id)
        ->assertJsonPath('data.entries.0.foods.0.title', 'Kartoffelsalat Spezial')
        ->assertJsonPath('data.entries.0.foods.0.description', 'Nur in diesem Menüplan')
        ->assertJsonPath('data.entries.0.foods.0.price', '3.50');

    $persistedEntry = RestaurantMenuPlanEntry::query()
        ->where('restaurant_menu_plan_id', $plan->id)
        ->first();

    expect($this->menu->fresh()->foods()->pluck('restaurant_foods.id')->all())->toBe([$this->food->id]);
    expect($persistedEntry?->foods_snapshot[0]['id'])->toBe($secondFood->id);
    expect($persistedEntry?->foods_snapshot[0]['title'])->toBe('Kartoffelsalat Spezial');
});

test('toggle lock closes an available menu plan even when it is not currently orderable', function () {
    $this->travelTo('2026-04-20 10:00:00');

    $plan = RestaurantMenuPlan::factory()->create([
        'school_id' => $this->school->id,
        'start_date' => '2026-04-27',
        'end_date' => '2026-04-30',
        'is_available' => true,
        'use_individual_schedule_values' => true,
        'order_start_at' => '2026-04-27 08:00:00',
        'order_end_at' => '2026-04-30 12:00:00',
    ]);

    $this->actingAs($this->admin, 'sanctum')
        ->postJson("/api/admin/restaurant/menu-plans/{$plan->id}/toggle-lock")
        ->assertOk()
        ->assertJsonPath('data.is_available', false);

    expect($plan->fresh()?->is_available)->toBeFalse();
    expect($plan->fresh()?->order_end_at?->format('Y-m-d H:i'))->toBe('2026-04-20 09:59');
});

test('update preserves booked entries while allowing unlocked entries to change', function () {
    $plan = RestaurantMenuPlan::factory()->create([
        'school_id' => $this->school->id,
        'start_date' => '2026-04-07',
        'end_date' => '2026-04-11',
    ]);

    $lockedEntry = RestaurantMenuPlanEntry::factory()->create([
        'restaurant_menu_plan_id' => $plan->id,
        'plan_date' => '2026-04-08',
        'restaurant_menu_id' => $this->menu->id,
        'menu_title' => 'Gebucht',
        'price' => '8.50',
        'comments' => 'Bitte warm halten.',
    ]);
    $lockedEntry->eatingTimes()->sync([$this->eatingTime->id]);

    $editableEntry = RestaurantMenuPlanEntry::factory()->create([
        'restaurant_menu_plan_id' => $plan->id,
        'plan_date' => '2026-04-09',
        'restaurant_menu_id' => $this->menu->id,
        'menu_title' => 'Bearbeitbar',
        'price' => '7.90',
        'comments' => 'Alt',
    ]);
    $editableEntry->eatingTimes()->sync([$this->eatingTime->id]);

    RestaurantMenuPlanBooking::query()->create([
        'school_id' => $this->school->id,
        'user_id' => $this->admin->id,
        'restaurant_menu_plan_entry_id' => $lockedEntry->id,
        'restaurant_eating_time_id' => $this->eatingTime->id,
        'price' => 8.50,
        'quantity' => 1,
        'booked_at' => now(),
    ]);

    $menu2 = RestaurantMenu::factory()->create(['school_id' => $this->school->id]);

    $this->actingAs($this->admin, 'sanctum')
        ->putJson("/api/admin/restaurant/menu-plans/{$plan->id}", [
            'title' => 'Aktualisiert mit Sperre',
            'start_date' => '2026-04-07',
            'end_date' => '2026-04-11',
            'is_available' => false,
            'visibility_start_mode' => 'when_available',
            'order_start_mode' => 'when_available',
            'order_end_week_offset' => 1,
            'order_end_day_of_week' => 5,
            'order_end_time' => '17:00',
            'visibility_end_mode' => 'plan_end',
            'entries' => [
                [
                    'id' => $lockedEntry->id,
                    'plan_date' => '2026-04-08',
                    'menu_id' => $this->menu->id,
                    'menu_title' => 'Gebucht',
                    'price' => '8.50',
                    'comments' => 'Bitte warm halten.',
                    'eating_time_ids' => [$this->eatingTime->id],
                ],
                [
                    'id' => $editableEntry->id,
                    'plan_date' => '2026-04-09',
                    'menu_id' => $menu2->id,
                    'menu_title' => 'Bearbeitbar neu',
                    'price' => '12.10',
                    'comments' => 'Mit Salat.',
                    'eating_time_ids' => [],
                ],
            ],
        ])
        ->assertOk()
        ->assertJsonPath('data.title', 'Aktualisiert mit Sperre')
        ->assertJsonCount(2, 'data.entries');

    expect($lockedEntry->fresh()?->restaurant_menu_id)->toBe($this->menu->id);
    expect($lockedEntry->fresh()?->menu_title)->toBe('Gebucht');
    expect($lockedEntry->fresh()?->comments)->toBe('Bitte warm halten.');
    expect($lockedEntry->fresh()?->eatingTimes()->pluck('restaurant_eating_times.id')->all())->toBe([$this->eatingTime->id]);

    expect($editableEntry->fresh()?->restaurant_menu_id)->toBe($menu2->id);
    expect($editableEntry->fresh()?->menu_title)->toBe('Bearbeitbar neu');
    expect($editableEntry->fresh()?->price)->toBe('12.10');
    expect($editableEntry->fresh()?->comments)->toBe('Mit Salat.');
    expect($editableEntry->fresh()?->eatingTimes()->count())->toBe(0);

    expect(RestaurantMenuPlanBooking::query()->where('restaurant_menu_plan_entry_id', $lockedEntry->id)->count())->toBe(1);
    expect(RestaurantMenuPlanEntry::query()->where('restaurant_menu_plan_id', $plan->id)->count())->toBe(2);
});

test('update rejects changes to booked entries', function () {
    $plan = RestaurantMenuPlan::factory()->create([
        'school_id' => $this->school->id,
        'start_date' => '2026-04-07',
        'end_date' => '2026-04-11',
    ]);

    $lockedEntry = RestaurantMenuPlanEntry::factory()->create([
        'restaurant_menu_plan_id' => $plan->id,
        'plan_date' => '2026-04-08',
        'restaurant_menu_id' => $this->menu->id,
        'menu_title' => 'Gebucht',
        'price' => '8.50',
        'comments' => 'Bitte warm halten.',
    ]);
    $lockedEntry->eatingTimes()->sync([$this->eatingTime->id]);

    RestaurantMenuPlanBooking::query()->create([
        'school_id' => $this->school->id,
        'user_id' => $this->admin->id,
        'restaurant_menu_plan_entry_id' => $lockedEntry->id,
        'restaurant_eating_time_id' => $this->eatingTime->id,
        'price' => 8.50,
        'quantity' => 1,
        'booked_at' => now(),
    ]);

    $this->actingAs($this->admin, 'sanctum')
        ->putJson("/api/admin/restaurant/menu-plans/{$plan->id}", [
            'title' => 'Konflikt',
            'start_date' => '2026-04-07',
            'end_date' => '2026-04-11',
            'is_available' => false,
            'visibility_start_mode' => 'when_available',
            'order_start_mode' => 'when_available',
            'order_end_week_offset' => 1,
            'order_end_day_of_week' => 5,
            'order_end_time' => '17:00',
            'visibility_end_mode' => 'plan_end',
            'entries' => [
                [
                    'id' => $lockedEntry->id,
                    'plan_date' => '2026-04-08',
                    'menu_id' => $this->menu->id,
                    'menu_title' => 'Gebucht veraendert',
                    'price' => '8.50',
                    'comments' => 'Bitte warm halten.',
                    'eating_time_ids' => [$this->eatingTime->id],
                ],
            ],
        ])
        ->assertStatus(409)
        ->assertJsonPath('message', 'Gebuchte Menüs sind gesperrt und können nicht geändert, verschoben oder gelöscht werden.');

    expect($lockedEntry->fresh()?->menu_title)->toBe('Gebucht');
    expect(RestaurantMenuPlanBooking::query()->where('restaurant_menu_plan_entry_id', $lockedEntry->id)->count())->toBe(1);
});

test('update can shrink the menu plan range to remove the first day', function () {
    $plan = RestaurantMenuPlan::factory()->create([
        'school_id' => $this->school->id,
        'start_date' => '2026-04-07',
        'end_date' => '2026-04-11',
    ]);

    RestaurantMenuPlanEntry::factory()->create([
        'restaurant_menu_plan_id' => $plan->id,
        'plan_date' => '2026-04-07',
        'restaurant_menu_id' => $this->menu->id,
        'menu_title' => 'Montagsmenue',
    ]);
    RestaurantMenuPlanEntry::factory()->create([
        'restaurant_menu_plan_id' => $plan->id,
        'plan_date' => '2026-04-08',
        'restaurant_menu_id' => $this->menu->id,
        'menu_title' => 'Dienstagsmenue',
    ]);

    $this->actingAs($this->admin, 'sanctum')
        ->putJson("/api/admin/restaurant/menu-plans/{$plan->id}", [
            'title' => 'Gekuerzte Woche',
            'start_date' => '2026-04-08',
            'end_date' => '2026-04-11',
            'is_available' => false,
            'visibility_start_mode' => 'when_available',
            'order_start_mode' => 'when_available',
            'order_end_week_offset' => 1,
            'order_end_day_of_week' => 5,
            'order_end_time' => '17:00',
            'visibility_end_mode' => 'plan_end',
            'entries' => [
                [
                    'plan_date' => '2026-04-08',
                    'menu_id' => $this->menu->id,
                    'menu_title' => 'Dienstagsmenue',
                    'price' => '8.50',
                    'comments' => null,
                    'eating_time_ids' => [$this->eatingTime->id],
                ],
            ],
        ])
        ->assertOk()
        ->assertJsonPath('data.start_date', '2026-04-08')
        ->assertJsonPath('data.end_date', '2026-04-11')
        ->assertJsonCount(1, 'data.entries')
        ->assertJsonPath('data.entries.0.plan_date', '2026-04-08');

    expect($plan->fresh()?->start_date?->toDateString())->toBe('2026-04-08');
    expect(
        RestaurantMenuPlanEntry::query()
            ->where('restaurant_menu_plan_id', $plan->id)
            ->pluck('plan_date')
            ->map(fn ($date) => $date->toDateString())
            ->all()
    )->toBe(['2026-04-08']);
});

test('destroy deletes plan and cascades entries', function () {
    $plan = RestaurantMenuPlan::factory()->create(['school_id' => $this->school->id, 'start_date' => '2026-04-07', 'end_date' => '2026-04-11']);
    RestaurantMenuPlanEntry::factory()->create([
        'restaurant_menu_plan_id' => $plan->id,
        'plan_date' => '2026-04-07',
        'restaurant_menu_id' => $this->menu->id,
    ]);

    $this->actingAs($this->admin, 'sanctum')
        ->deleteJson("/api/admin/restaurant/menu-plans/{$plan->id}", ['confirmation' => 'MENÜPLAN LÖSCHEN'])
        ->assertOk();

    expect(RestaurantMenuPlan::query()->find($plan->id))->toBeNull();
    expect(RestaurantMenuPlanEntry::query()->where('restaurant_menu_plan_id', $plan->id)->count())->toBe(0);
});

test('destroy removes a menu plan including its unbilled bookings', function () {
    $plan = RestaurantMenuPlan::factory()->create([
        'school_id' => $this->school->id,
        'start_date' => '2026-04-07',
        'end_date' => '2026-04-11',
    ]);

    $entry = RestaurantMenuPlanEntry::factory()->create([
        'restaurant_menu_plan_id' => $plan->id,
        'plan_date' => '2026-04-08',
        'restaurant_menu_id' => $this->menu->id,
    ]);

    RestaurantMenuPlanBooking::query()->create([
        'school_id' => $this->school->id,
        'user_id' => $this->admin->id,
        'restaurant_menu_plan_entry_id' => $entry->id,
        'restaurant_eating_time_id' => $this->eatingTime->id,
        'price' => 8.50,
        'quantity' => 1,
        'booked_at' => now(),
    ]);

    $this->actingAs($this->admin, 'sanctum')
        ->deleteJson("/api/admin/restaurant/menu-plans/{$plan->id}", ['confirmation' => 'MENÜPLAN LÖSCHEN'])
        ->assertOk();

    expect(RestaurantMenuPlan::query()->find($plan->id))->toBeNull();
    expect(RestaurantMenuPlanEntry::query()->find($entry->id))->toBeNull();
    expect(RestaurantMenuPlanBooking::query()->where('restaurant_menu_plan_entry_id', $entry->id)->exists())->toBeFalse();
});

test('entry bookings use a fallback display name and omit prices', function () {
    $plan = RestaurantMenuPlan::factory()->create([
        'school_id' => $this->school->id,
        'start_date' => '2026-04-07',
        'end_date' => '2026-04-11',
    ]);

    $entry = RestaurantMenuPlanEntry::factory()->create([
        'restaurant_menu_plan_id' => $plan->id,
        'plan_date' => '2026-04-08',
        'restaurant_menu_id' => $this->menu->id,
        'menu_title' => 'Ofenkartoffel',
    ]);

    $bookingUser = User::factory()->create([
        'school_id' => $this->school->id,
        'schoolyear_id' => null,
        'first_name' => null,
        'last_name' => null,
        'email' => 'guenther.kron@cdgym.at',
    ]);

    RestaurantMenuPlanBooking::query()->create([
        'school_id' => $this->school->id,
        'user_id' => $bookingUser->id,
        'restaurant_menu_plan_entry_id' => $entry->id,
        'restaurant_eating_time_id' => $this->eatingTime->id,
        'price' => 9.40,
        'quantity' => 1,
        'booked_at' => '2026-04-16 19:39:00',
    ]);

    $this->actingAs($this->admin, 'sanctum')
        ->getJson("/api/admin/restaurant/menu-plans/{$plan->id}/entries/{$entry->id}/bookings")
        ->assertOk()
        ->assertHeader('cache-control', 'max-age=0, no-store, private')
        ->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.user_name', 'guenther.kron@cdgym.at')
        ->assertJsonPath('data.0.user_email', 'guenther.kron@cdgym.at')
        ->assertJsonPath('data.0.ordered_for', 'guenther.kron@cdgym.at')
        ->assertJsonPath('data.0.eating_time', '11:30')
        ->assertJsonPath('data.0.quantity', 1)
        ->assertJsonPath('data.0.booked_at', '16.04.2026 19:39')
        ->assertJsonPath('meta.can_delete_bookings', true)
        ->assertJsonMissingPath('data.0.price')
        ->assertJsonMissingPath('data.0.total_price');
});

test('entry bookings report deletion as disabled for billed weeks', function () {
    $plan = RestaurantMenuPlan::factory()->create([
        'school_id' => $this->school->id,
        'start_date' => '2026-04-20',
        'end_date' => '2026-04-24',
    ]);

    $entry = RestaurantMenuPlanEntry::factory()->create([
        'restaurant_menu_plan_id' => $plan->id,
        'plan_date' => '2026-04-22',
        'restaurant_menu_id' => $this->menu->id,
        'menu_title' => 'Ofenkartoffel',
    ]);

    RestaurantBilling::factory()->create([
        'school_id' => $this->school->id,
        'created_by_user_id' => $this->admin->id,
        'start_date' => '2026-04-20',
        'end_date' => '2026-04-26',
    ]);

    $this->actingAs($this->admin, 'sanctum')
        ->getJson("/api/admin/restaurant/menu-plans/{$plan->id}/entries/{$entry->id}/bookings")
        ->assertOk()
        ->assertJsonPath('meta.can_delete_bookings', false);
});

test('entry bookings show the ordering email and append the child class from import116 when available', function () {
    $plan = RestaurantMenuPlan::factory()->create([
        'school_id' => $this->school->id,
        'start_date' => '2026-04-20',
        'end_date' => '2026-04-24',
    ]);

    $entry = RestaurantMenuPlanEntry::factory()->create([
        'restaurant_menu_plan_id' => $plan->id,
        'plan_date' => '2026-04-20',
        'restaurant_menu_id' => $this->menu->id,
        'menu_title' => 'Ofenkartoffel',
    ]);

    $bookingUser = User::factory()->create([
        'school_id' => $this->school->id,
        'schoolyear_id' => null,
        'first_name' => 'Franziska',
        'last_name' => 'Müller',
        'email' => 'petra.mueller.74@outlook.com',
    ]);

    Import116::factory()->create([
        'school_id' => $this->school->id,
        'schoolyear_id' => null,
        'class' => '1T',
        'first_name' => 'Franziska',
        'last_name' => 'Müller',
        'email' => 'franziska.mueller@cdgym.at',
        'mother_name' => 'Dr. Petra Myrta Müller',
        'mother_email' => 'petra.mueller.74@hotmail.com',
        'father_name' => 'Steffen Jörg Müller',
        'father_email' => 'steffen.j.mueller@outlook.com',
    ]);

    RestaurantMenuPlanBooking::query()->create([
        'school_id' => $this->school->id,
        'user_id' => $bookingUser->id,
        'restaurant_menu_plan_entry_id' => $entry->id,
        'restaurant_eating_time_id' => $this->eatingTime->id,
        'price' => 9.40,
        'quantity' => 1,
        'booked_at' => '2026-04-16 19:39:00',
    ]);

    $this->actingAs($this->admin, 'sanctum')
        ->getJson("/api/admin/restaurant/menu-plans/{$plan->id}/entries/{$entry->id}/bookings")
        ->assertOk()
        ->assertJsonPath('data.0.user_name', 'petra.mueller.74@outlook.com')
        ->assertJsonPath('data.0.user_email', 'petra.mueller.74@outlook.com')
        ->assertJsonPath('data.0.ordered_for', 'Franziska Müller, 1T')
        ->assertJsonPath('data.0.eating_time', '11:30')
        ->assertJsonMissingPath('data.0.price')
        ->assertJsonMissingPath('data.0.total_price');
});

test('entry bookings can resolve the child class from a unique parent mailbox match even when the stored child name differs', function () {
    $plan = RestaurantMenuPlan::factory()->create([
        'school_id' => $this->school->id,
        'start_date' => '2026-04-20',
        'end_date' => '2026-04-24',
    ]);

    $entry = RestaurantMenuPlanEntry::factory()->create([
        'restaurant_menu_plan_id' => $plan->id,
        'plan_date' => '2026-04-20',
        'restaurant_menu_id' => $this->menu->id,
        'menu_title' => 'Ofenkartoffel',
    ]);

    $bookingUser = User::factory()->create([
        'school_id' => $this->school->id,
        'schoolyear_id' => null,
        'first_name' => 'Paul',
        'last_name' => 'Ahlgrimm Siess',
        'email' => 'ahlgrimm@gmx.at',
    ]);

    Import116::factory()->create([
        'school_id' => $this->school->id,
        'schoolyear_id' => null,
        'class' => '2B',
        'first_name' => 'Paul',
        'last_name' => 'Ahlgrimm-Sieß',
        'email' => 'paul.ahlgrimm@cdgym.at',
        'mother_name' => 'Dr.med. Verena Ahlgrimm-Sieß',
        'mother_email' => 'ahlgrimm@gmx.at',
        'father_name' => 'Dr.med. Martin Laimer',
        'father_email' => 'm.laimer@salk.at',
    ]);

    RestaurantMenuPlanBooking::query()->create([
        'school_id' => $this->school->id,
        'user_id' => $bookingUser->id,
        'restaurant_menu_plan_entry_id' => $entry->id,
        'restaurant_eating_time_id' => $this->eatingTime->id,
        'price' => 9.40,
        'quantity' => 1,
        'booked_at' => '2026-04-16 19:39:00',
    ]);

    $this->actingAs($this->admin, 'sanctum')
        ->getJson("/api/admin/restaurant/menu-plans/{$plan->id}/entries/{$entry->id}/bookings")
        ->assertOk()
        ->assertJsonPath('data.0.user_name', 'ahlgrimm@gmx.at')
        ->assertJsonPath('data.0.ordered_for', 'Paul Ahlgrimm-Sieß, 2B');
});

test('entry bookings prefer legacy plan time over the linked eating time', function () {
    $plan = RestaurantMenuPlan::factory()->create([
        'school_id' => $this->school->id,
        'start_date' => '2026-04-20',
        'end_date' => '2026-04-24',
    ]);

    $entry = RestaurantMenuPlanEntry::factory()->create([
        'restaurant_menu_plan_id' => $plan->id,
        'plan_date' => '2026-04-20',
        'restaurant_menu_id' => $this->menu->id,
        'menu_title' => 'Ofenkartoffel',
    ]);

    $legacyEatingTime = RestaurantEatingTime::factory()->create([
        'school_id' => $this->school->id,
        'eating_time' => '12:30:00',
    ]);

    $bookingUser = User::factory()->create([
        'school_id' => $this->school->id,
        'schoolyear_id' => null,
        'first_name' => null,
        'last_name' => null,
        'email' => 'legacy@example.com',
    ]);

    RestaurantMenuPlanBooking::query()->create([
        'school_id' => $this->school->id,
        'user_id' => $bookingUser->id,
        'restaurant_menu_plan_entry_id' => $entry->id,
        'restaurant_eating_time_id' => $legacyEatingTime->id,
        'price' => 9.40,
        'quantity' => 1,
        'booked_at' => '2026-04-16 19:39:00',
        'metadata' => [
            'legacy_booking_id' => 1234,
            'legacy_plan_time' => '13:25:00',
        ],
    ]);

    $this->actingAs($this->admin, 'sanctum')
        ->getJson("/api/admin/restaurant/menu-plans/{$plan->id}/entries/{$entry->id}/bookings")
        ->assertOk()
        ->assertJsonPath('data.0.user_name', 'legacy@example.com')
        ->assertJsonPath('data.0.eating_time', '13:25')
        ->assertJsonPath('data.0.booked_at', '16.04.2026 19:39');
});

test('entry bookings use legacy booked at when it exists', function () {
    $plan = RestaurantMenuPlan::factory()->create([
        'school_id' => $this->school->id,
        'start_date' => '2026-04-20',
        'end_date' => '2026-04-24',
    ]);

    $entry = RestaurantMenuPlanEntry::factory()->create([
        'restaurant_menu_plan_id' => $plan->id,
        'plan_date' => '2026-04-20',
        'restaurant_menu_id' => $this->menu->id,
        'menu_title' => 'Ofenkartoffel',
    ]);

    $bookingUser = User::factory()->create([
        'school_id' => $this->school->id,
        'schoolyear_id' => null,
        'first_name' => null,
        'last_name' => null,
        'email' => 'legacy-dated@example.com',
    ]);

    RestaurantMenuPlanBooking::query()->create([
        'school_id' => $this->school->id,
        'user_id' => $bookingUser->id,
        'restaurant_menu_plan_entry_id' => $entry->id,
        'restaurant_eating_time_id' => $this->eatingTime->id,
        'price' => 9.40,
        'quantity' => 1,
        'booked_at' => '2026-04-16 19:39:00',
        'metadata' => [
            'legacy_booking_id' => 5678,
            'legacy_booked_at' => '2026-04-10 07:14:33',
        ],
    ]);

    $this->actingAs($this->admin, 'sanctum')
        ->getJson("/api/admin/restaurant/menu-plans/{$plan->id}/entries/{$entry->id}/bookings")
        ->assertOk()
        ->assertJsonPath('data.0.booked_at', '10.04.2026 07:14');
});

test('search entry booking users returns only lunch users with sepa for the current school', function () {
    $year = Schoolyear::factory()->create(['school_id' => $this->school->id]);
    SchoolTool::query()->where('school_id', $this->school->id)->update(['active_schoolyear_id' => $year->id]);
    $plan = RestaurantMenuPlan::factory()->create([
        'school_id' => $this->school->id,
        'start_date' => '2026-04-20',
        'end_date' => '2026-04-24',
    ]);

    $entry = RestaurantMenuPlanEntry::factory()->create([
        'restaurant_menu_plan_id' => $plan->id,
        'plan_date' => '2026-04-22',
        'restaurant_menu_id' => $this->menu->id,
        'menu_title' => 'Ofenkartoffel',
    ]);

    $eligibleUser = User::factory()->create([
        'school_id' => $this->school->id,
        'schoolyear_id' => null,
        'first_name' => 'Anna',
        'last_name' => 'Beispiel',
        'email' => 'anna@example.test',
        'sepa_at' => now()->subDay(),
    ]);
    $eligibleUser->assignRole('lunch_user');

    $withoutSepa = User::factory()->create([
        'school_id' => $this->school->id,
        'schoolyear_id' => null,
        'first_name' => 'Anna',
        'last_name' => 'OhneSepa',
        'email' => 'anna-ohne-sepa@example.test',
        'sepa_at' => null,
    ]);
    $withoutSepa->assignRole('lunch_user');

    Import116::factory()->create([
        'school_id' => $this->school->id,
        'schoolyear_id' => $year->id,
        'class' => '2B',
        'first_name' => 'Clara',
        'last_name' => 'Beispiel',
        'mother_email' => 'anna@example.test',
    ]);
    Import116::factory()->create([
        'school_id' => $this->school->id,
        'schoolyear_id' => $year->id,
        'class' => '2C',
        'first_name' => 'David',
        'last_name' => 'Beispiel',
        'mother_email' => 'anna@example.test',
    ]);

    $this->actingAs($this->admin, 'sanctum')
        ->getJson("/api/admin/restaurant/menu-plans/{$plan->id}/entries/{$entry->id}/booking-users?search_string=Anna")
        ->assertOk()
        ->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.id', $eligibleUser->id)
        ->assertJsonPath('data.0.email', 'anna@example.test')
        ->assertJsonPath('data.0.available_recipient_count', 2);
});

test('store entry booking creates a restaurant booking for a sepa lunch user', function () {
    $year = Schoolyear::factory()->create(['school_id' => $this->school->id]);
    SchoolTool::query()->where('school_id', $this->school->id)->update(['active_schoolyear_id' => $year->id]);
    $plan = RestaurantMenuPlan::factory()->create([
        'school_id' => $this->school->id,
        'start_date' => '2026-04-20',
        'end_date' => '2026-04-24',
    ]);

    $entry = RestaurantMenuPlanEntry::factory()->create([
        'restaurant_menu_plan_id' => $plan->id,
        'plan_date' => '2026-04-22',
        'restaurant_menu_id' => $this->menu->id,
        'menu_title' => 'Ofenkartoffel',
    ]);
    $entry->eatingTimes()->sync([$this->eatingTime->id]);

    $bookingUser = User::factory()->create([
        'school_id' => $this->school->id,
        'schoolyear_id' => null,
        'first_name' => 'Petra',
        'last_name' => 'Muster',
        'email' => 'petra@example.test',
        'sepa_at' => now()->subDay(),
    ]);
    $bookingUser->assignRole('lunch_user');

    $firstChild = Import116::factory()->create([
        'school_id' => $this->school->id,
        'schoolyear_id' => $year->id,
        'class' => '1A',
        'first_name' => 'Clara',
        'last_name' => 'Muster',
        'mother_email' => 'petra@example.test',
    ]);
    $secondChild = Import116::factory()->create([
        'school_id' => $this->school->id,
        'schoolyear_id' => $year->id,
        'class' => '1B',
        'first_name' => 'David',
        'last_name' => 'Muster',
        'mother_email' => 'petra@example.test',
    ]);

    $this->actingAs($this->admin, 'sanctum')
        ->postJson("/api/admin/restaurant/menu-plans/{$plan->id}/entries/{$entry->id}/bookings", [
            'data' => [
                'user_id' => $bookingUser->id,
                'restaurant_eating_time_id' => $this->eatingTime->id,
                'quantity' => 2,
                'recipient_type' => 'child',
                'child_ids' => [$firstChild->id, $secondChild->id],
            ],
        ])
        ->assertCreated()
        ->assertJsonPath('message', 'Buchung wurde hinzugefügt.')
        ->assertJsonPath('data.quantity', 2)
        ->assertJsonPath('data.eating_time', '11:30');

    $booking = RestaurantMenuPlanBooking::query()->latest('id')->firstOrFail();

    expect($booking->user_id)->toBe($bookingUser->id)
        ->and($booking->quantity)->toBe(2)
        ->and($booking->restaurant_eating_time_id)->toBe($this->eatingTime->id)
        ->and($booking->child_name)->toBe('Clara Muster')
        ->and($booking->metadata['recipients'][0]['import116_id'] ?? null)->toBe($firstChild->id)
        ->and($booking->metadata['recipients'][1]['import116_id'] ?? null)->toBe($secondChild->id)
        ->and($bookingUser->fresh()->restaurant_booking_defaults)->toBeNull();
});

test('store entry booking rejects billed weeks', function () {
    $plan = RestaurantMenuPlan::factory()->create([
        'school_id' => $this->school->id,
        'start_date' => '2026-04-20',
        'end_date' => '2026-04-24',
    ]);

    $entry = RestaurantMenuPlanEntry::factory()->create([
        'restaurant_menu_plan_id' => $plan->id,
        'plan_date' => '2026-04-22',
        'restaurant_menu_id' => $this->menu->id,
        'menu_title' => 'Ofenkartoffel',
    ]);
    $entry->eatingTimes()->sync([$this->eatingTime->id]);

    $bookingUser = User::factory()->create([
        'school_id' => $this->school->id,
        'schoolyear_id' => null,
        'first_name' => 'Petra',
        'last_name' => 'Muster',
        'email' => 'petra@example.test',
        'sepa_at' => now()->subDay(),
    ]);
    $bookingUser->assignRole('lunch_user');

    RestaurantBilling::factory()->create([
        'school_id' => $this->school->id,
        'created_by_user_id' => $this->admin->id,
        'start_date' => '2026-04-20',
        'end_date' => '2026-04-26',
    ]);

    $this->actingAs($this->admin, 'sanctum')
        ->postJson("/api/admin/restaurant/menu-plans/{$plan->id}/entries/{$entry->id}/bookings", [
            'data' => [
                'user_id' => $bookingUser->id,
                'restaurant_eating_time_id' => $this->eatingTime->id,
                'quantity' => 1,
                'recipient_type' => 'self',
            ],
        ])
        ->assertStatus(409)
        ->assertJsonPath('message', 'Buchungen aus bereits abgerechneten Wochen können nicht hinzugefügt werden.');

    expect(RestaurantMenuPlanBooking::query()->count())->toBe(0);
});

test('manual booking explicitly selects self or the chosen current schoolyear child', function (string $recipientType) {
    $year = Schoolyear::factory()->create(['school_id' => $this->school->id]);
    $oldYear = Schoolyear::factory()->create(['school_id' => $this->school->id]);
    $this->admin->update(['schoolyear_id' => $oldYear->id]);
    SchoolTool::query()->where('school_id', $this->school->id)->update(['active_schoolyear_id' => $year->id]);
    $parent = User::factory()->create([
        'school_id' => $this->school->id, 'schoolyear_id' => null,
        'first_name' => 'Petra', 'last_name' => 'Planer', 'sex' => 'w', 'sepa_at' => now(),
    ]);
    $parent->assignRole(['lunch_user', 'teacher']);
    $oldChild = Import116::factory()->create([
        'school_id' => $this->school->id, 'schoolyear_id' => $oldYear->id,
        'first_name' => 'Josef', 'last_name' => 'Khalil', 'class' => '5L1', 'mother_email' => $parent->email,
    ]);
    $child = Import116::factory()->create([
        'school_id' => $this->school->id, 'schoolyear_id' => $year->id,
        'first_name' => 'Josef', 'last_name' => 'Khalil', 'class' => '6L1', 'mother_email' => $parent->email,
        'student_code' => $oldChild->student_code,
    ]);
    expect(array_column(app(RestaurantBookingService::class)->getChildOptionsForUser($parent), 'id'))->toBe([$child->id]);
    $plan = RestaurantMenuPlan::factory()->create([
        'school_id' => $this->school->id, 'start_date' => '2026-10-05', 'end_date' => '2026-10-08',
    ]);
    $entry = RestaurantMenuPlanEntry::factory()->create(['restaurant_menu_plan_id' => $plan->id, 'plan_date' => '2026-10-05']);

    $this->actingAs($this->admin, 'sanctum')
        ->getJson("/api/admin/restaurant/menu-plans/{$plan->id}/entries/{$entry->id}/booking-users?search_string=Planer")
        ->assertOk()->assertJsonCount(1, 'data.0.child_options')
        ->assertJsonPath('data.0.child_options.0.id', $child->id);

    $this->postJson("/api/admin/restaurant/menu-plans/{$plan->id}/entries/{$entry->id}/bookings", ['data' => [
        'user_id' => $parent->id, 'quantity' => 1, 'recipient_type' => $recipientType,
        'child_ids' => $recipientType === 'child' ? [$child->id] : [$oldChild->id],
    ]])->assertCreated()->assertJsonPath('data.ordered_for', $recipientType === 'self' ? 'Petra Planer' : 'Josef Khalil, 6L1');

    $booking = RestaurantMenuPlanBooking::query()->sole();
    expect($booking->child_type)->toBe($recipientType)
        ->and($booking->child_name)->toBe($recipientType === 'self' ? 'Petra Planer' : 'Josef Khalil')
        ->and($booking->import116_id)->toBe($recipientType === 'self' ? null : $child->id)
        ->and($booking->metadata['recipients'][0]['type'])->toBe($recipientType)
        ->and($parent->fresh()->restaurant_booking_defaults)->toBeNull();

    $this->admin->update(['schoolyear_id' => $year->id]);
    $this->getJson('/api/admin/restaurant/bookings?week_start=2026-10-05')->assertOk()
        ->assertJsonPath('data.0.person', $recipientType === 'self' ? 'Planer Petra, Lehrerin' : 'Khalil Josef, 6L1');
})->with(['self' => ['self'], 'child' => ['child']]);

test('manual booking rejects missing choices and children outside the selected parent and schoolyear', function (string $case) {
    $year = Schoolyear::factory()->create(['school_id' => $this->school->id]);
    $oldYear = Schoolyear::factory()->create(['school_id' => $this->school->id]);
    $this->admin->update(['schoolyear_id' => $year->id]);
    SchoolTool::query()->where('school_id', $this->school->id)->update(['active_schoolyear_id' => $year->id]);
    $parent = User::factory()->create(['school_id' => $this->school->id, 'sepa_at' => now()]);
    $parent->assignRole('lunch_user');
    $child = Import116::factory()->create([
        'school_id' => $this->school->id, 'schoolyear_id' => $year->id, 'mother_email' => $parent->email,
    ]);
    $oldChild = Import116::factory()->create([
        'school_id' => $this->school->id, 'schoolyear_id' => $oldYear->id, 'mother_email' => $parent->email,
    ]);
    $unrelatedChild = Import116::factory()->create(['school_id' => $this->school->id, 'schoolyear_id' => $year->id]);
    $foreignChild = Import116::factory()->create(['school_id' => $this->otherSchool->id, 'mother_email' => $parent->email]);
    $plan = RestaurantMenuPlan::factory()->create(['school_id' => $this->school->id]);
    $entry = RestaurantMenuPlanEntry::factory()->create(['restaurant_menu_plan_id' => $plan->id]);
    $data = ['user_id' => $parent->id, 'quantity' => 1, 'recipient_type' => 'child', 'child_ids' => [$child->id]];
    $data = match ($case) {
        'missing type' => array_diff_key($data, ['recipient_type' => true]),
        'missing child' => [...$data, 'child_ids' => []],
        'old year' => [...$data, 'child_ids' => [$oldChild->id]],
        'other parent' => [...$data, 'child_ids' => [$unrelatedChild->id]],
        'other school' => [...$data, 'child_ids' => [$foreignChild->id]],
        'duplicate child' => [...$data, 'quantity' => 2, 'child_ids' => [$child->id, $child->id]],
        'quantity mismatch' => [...$data, 'quantity' => 2],
        'multiple self' => [...$data, 'recipient_type' => 'self', 'quantity' => 2],
    };

    $this->actingAs($this->admin, 'sanctum')
        ->postJson("/api/admin/restaurant/menu-plans/{$plan->id}/entries/{$entry->id}/bookings", ['data' => $data])
        ->assertUnprocessable();
    $this->assertDatabaseCount('restaurant_menu_plan_bookings', 0);
})->with(['missing type', 'missing child', 'old year', 'other parent', 'other school', 'duplicate child', 'quantity mismatch', 'multiple self']);

test('destroy entry booking deletes a booking when the week is not billed', function () {
    $plan = RestaurantMenuPlan::factory()->create([
        'school_id' => $this->school->id,
        'start_date' => '2026-04-20',
        'end_date' => '2026-04-24',
    ]);

    $entry = RestaurantMenuPlanEntry::factory()->create([
        'restaurant_menu_plan_id' => $plan->id,
        'plan_date' => '2026-04-22',
        'restaurant_menu_id' => $this->menu->id,
        'menu_title' => 'Ofenkartoffel',
    ]);

    $booking = RestaurantMenuPlanBooking::query()->create([
        'school_id' => $this->school->id,
        'user_id' => $this->admin->id,
        'restaurant_menu_plan_entry_id' => $entry->id,
        'restaurant_eating_time_id' => $this->eatingTime->id,
        'price' => 9.40,
        'quantity' => 1,
        'booked_at' => '2026-04-16 19:39:00',
    ]);

    $this->actingAs($this->admin, 'sanctum')
        ->deleteJson("/api/admin/restaurant/menu-plans/{$plan->id}/entries/{$entry->id}/bookings/{$booking->id}")
        ->assertOk()
        ->assertJsonPath('message', 'Buchung wurde gelöscht.');

    expect(RestaurantMenuPlanBooking::query()->find($booking->id))->toBeNull();
});

test('a single selected portion is removed and billing and daily orders retain the other recipient', function () {
    $plan = RestaurantMenuPlan::factory()->create(['school_id' => $this->school->id, 'start_date' => '2026-11-09', 'end_date' => '2026-11-13']);
    $entry = RestaurantMenuPlanEntry::factory()->create(['restaurant_menu_plan_id' => $plan->id, 'plan_date' => '2026-11-10',
        'restaurant_menu_id' => $this->menu->id, 'menu_title' => 'Kaspressknödel']);
    $booking = RestaurantMenuPlanBooking::query()->create(['school_id' => $this->school->id, 'user_id' => $this->admin->id,
        'restaurant_menu_plan_entry_id' => $entry->id, 'price' => 9.90, 'quantity' => 2, 'child_name' => 'Leon Beispiel',
        'child_type' => 'other_person', 'booked_at' => '2026-11-03 20:52:10',
        'metadata' => ['extra' => 'preserve', 'recipients' => [
            ['name' => 'Leon Beispiel', 'type' => 'other_person', 'import116_id' => null],
            ['name' => 'David Beispiel', 'type' => 'other_person', 'import116_id' => null],
        ]]]);
    $base = "/api/admin/restaurant/menu-plans/{$plan->id}/entries/{$entry->id}";
    $rows = $this->actingAs($this->admin, 'sanctum')->getJson($base.'/booking-portions')->assertOk()->assertJsonCount(2, 'data')->json('data');
    expect(array_column($rows, 'ordered_for'))->toBe(['Beispiel David', 'Beispiel Leon']);
    $leon = collect($rows)->firstWhere('ordered_for', 'Beispiel Leon');
    $david = collect($rows)->firstWhere('ordered_for', 'Beispiel David');
    expect($leon['quantity'])->toBe(1)->and($david['quantity'])->toBe(1);
    $before = app(RestaurantBillingService::class)->previewForUser($this->admin, ['weeks' => ['2026-11-09']]);
    expect($before->snapshot['overall_total_quantity'])->toBe(2)->and((float) $before->snapshot['overall_total_amount'])->toBe(19.8);
    $this->deleteJson($base."/bookings/{$booking->id}/portions/{$leon['portion_index']}", ['portion_token' => $leon['portion_token']])->assertOk();
    $remaining = $booking->fresh();
    expect($remaining->quantity)->toBe(1)->and((float) $remaining->total_price)->toBe(9.9)
        ->and($remaining->user_id)->toBe($this->admin->id)->and($remaining->child_name)->toBe('David Beispiel')
        ->and($remaining->metadata['extra'])->toBe('preserve')->and($remaining->metadata['recipients'])->toHaveCount(1)
        ->and($remaining->booked_at->format('Y-m-d H:i:s'))->toBe('2026-11-03 20:52:10');
    $this->deleteJson($base."/bookings/{$booking->id}/portions/{$david['portion_index']}", ['portion_token' => $david['portion_token']])->assertConflict();
    $this->getJson('/api/admin/restaurant/bookings?week_start=2026-11-09')->assertOk()->assertJsonPath('data.0.person', 'David Beispiel');
    $after = app(RestaurantBillingService::class)->previewForUser($this->admin, ['weeks' => ['2026-11-09']]);
    expect($after->snapshot['overall_total_quantity'])->toBe(1)->and((float) $after->snapshot['overall_total_amount'])->toBe(9.9);
    $fresh = $this->getJson($base.'/booking-portions')->assertOk()->assertJsonCount(1, 'data')->json('data.0');
    $this->deleteJson($base."/bookings/{$booking->id}/portions/{$fresh['portion_index']}", ['portion_token' => $fresh['portion_token']])->assertOk();
    $this->assertModelMissing($booking);
});

test('ambiguous legacy and malformed multi-portion bookings cannot be cancelled by recipient', function () {
    $plan = RestaurantMenuPlan::factory()->create(['school_id' => $this->school->id]);
    $entry = RestaurantMenuPlanEntry::factory()->create(['restaurant_menu_plan_id' => $plan->id]);
    $booking = RestaurantMenuPlanBooking::query()->create(['school_id' => $this->school->id, 'user_id' => $this->admin->id,
        'restaurant_menu_plan_entry_id' => $entry->id, 'price' => 8.50, 'quantity' => 2, 'child_name' => 'Altes Kind', 'child_type' => 'child']);
    $base = "/api/admin/restaurant/menu-plans/{$plan->id}/entries/{$entry->id}";
    $rows = $this->actingAs($this->admin, 'sanctum')->getJson($base.'/booking-portions')->assertOk()->assertJsonCount(2, 'data')->json('data');
    expect($rows[0]['ordered_for'])->toBe('Kind Altes')->and($rows[1]['ordered_for'])->toBe('Empfänger nicht einzeln erfasst')
        ->and($rows[0]['portion_token'])->toBeNull()->and($rows[1]['portion_token'])->toBeNull();
    $booking->refresh()->update(['metadata' => ['recipients' => [['name' => 'Altes Kind', 'type' => 'child']]]]);
    $this->getJson($base.'/booking-portions')->assertOk()->assertJsonPath('data.0.portion_token', null);
    $this->deleteJson($base."/bookings/{$booking->id}/portions/0", ['portion_token' => str_repeat('a', 64)])->assertConflict();
    expect($booking->fresh()->quantity)->toBe(2);
});

test('booking portions sort by last then first name without changing their removal indices', function () {
    $plan = RestaurantMenuPlan::factory()->create(['school_id' => $this->school->id]);
    $entry = RestaurantMenuPlanEntry::factory()->create(['restaurant_menu_plan_id' => $plan->id]);
    $child = Import116::factory()->forSchool($this->school)->importedBy($this->admin)->create([
        'first_name' => 'Anna', 'last_name' => 'von Adler', 'class' => '2B',
    ]);
    $booking = RestaurantMenuPlanBooking::query()->create(['school_id' => $this->school->id, 'user_id' => $this->admin->id,
        'restaurant_menu_plan_entry_id' => $entry->id, 'price' => 9.90, 'quantity' => 2, 'child_name' => 'Leon Brunkel',
        'metadata' => ['recipients' => [
            ['name' => 'Leon Brunkel', 'type' => 'other_person'], ['name' => 'David Brunkel', 'type' => 'other_person'],
        ]]]);
    $other = User::factory()->create(['school_id' => $this->school->id]);
    RestaurantMenuPlanBooking::query()->create(['school_id' => $this->school->id, 'user_id' => $other->id,
        'restaurant_menu_plan_entry_id' => $entry->id, 'price' => 9.90, 'quantity' => 1, 'child_name' => 'Anna von Adler',
        'metadata' => ['recipients' => [['name' => 'Anna von Adler', 'type' => 'child', 'import116_id' => $child->id]]]]);
    $self = User::factory()->create(['school_id' => $this->school->id, 'first_name' => 'Zoe', 'last_name' => 'Zimmer']);
    RestaurantMenuPlanBooking::query()->create(['school_id' => $this->school->id, 'user_id' => $self->id,
        'restaurant_menu_plan_entry_id' => $entry->id, 'price' => 9.90, 'quantity' => 1, 'child_name' => 'Zoe Zimmer',
        'metadata' => ['recipients' => [['name' => 'Zoe Zimmer', 'type' => 'self']]]]);
    $base = "/api/admin/restaurant/menu-plans/{$plan->id}/entries/{$entry->id}";
    $rows = $this->actingAs($this->admin, 'sanctum')->getJson($base.'/booking-portions')->assertOk()->json('data');
    expect(array_column($rows, 'ordered_for'))->toBe(['Brunkel David', 'Brunkel Leon', 'von Adler Anna, 2B', 'Zimmer Zoe'])
        ->and($rows[0]['portion_index'])->toBe(1)->and($rows[1]['portion_index'])->toBe(0);
    $this->deleteJson($base."/bookings/{$booking->id}/portions/{$rows[0]['portion_index']}", ['portion_token' => $rows[0]['portion_token']])->assertOk();
    expect($booking->fresh()->child_name)->toBe('Leon Brunkel');
});

test('portion removal enforces restaurant access and billing lock', function () {
    $plan = RestaurantMenuPlan::factory()->create(['school_id' => $this->school->id, 'start_date' => '2026-04-20', 'end_date' => '2026-04-24']);
    $entry = RestaurantMenuPlanEntry::factory()->create(['restaurant_menu_plan_id' => $plan->id, 'plan_date' => '2026-04-22']);
    $booking = RestaurantMenuPlanBooking::query()->create(['school_id' => $this->school->id, 'user_id' => $this->admin->id,
        'restaurant_menu_plan_entry_id' => $entry->id, 'price' => 8.50, 'quantity' => 1]);
    $base = "/api/admin/restaurant/menu-plans/{$plan->id}/entries/{$entry->id}";
    $row = $this->actingAs($this->admin, 'sanctum')->getJson($base.'/booking-portions')->assertOk()->json('data.0');
    $url = $base."/bookings/{$booking->id}/portions/0";
    $this->actingAs($this->teacher, 'sanctum')->deleteJson($url, ['portion_token' => $row['portion_token']])->assertForbidden();
    RestaurantBilling::factory()->create(['school_id' => $this->school->id, 'created_by_user_id' => $this->admin->id,
        'start_date' => '2026-04-20', 'end_date' => '2026-04-26']);
    $this->actingAs($this->admin, 'sanctum')->deleteJson($url, ['portion_token' => $row['portion_token']])->assertConflict();
    $this->assertModelExists($booking);
});

test('portion removal is blocked when the original price cannot be allocated safely', function () {
    $plan = RestaurantMenuPlan::factory()->create(['school_id' => $this->school->id]);
    $entry = RestaurantMenuPlanEntry::factory()->create(['restaurant_menu_plan_id' => $plan->id]);
    $booking = RestaurantMenuPlanBooking::query()->create(['school_id' => $this->school->id, 'user_id' => $this->admin->id,
        'restaurant_menu_plan_entry_id' => $entry->id, 'price' => null, 'quantity' => 2, 'total_price' => 19.80,
        'metadata' => ['recipients' => [
            ['name' => 'Leon', 'type' => 'other_person'], ['name' => 'David', 'type' => 'other_person'],
        ]]]);
    $base = "/api/admin/restaurant/menu-plans/{$plan->id}/entries/{$entry->id}";
    $rows = $this->actingAs($this->admin, 'sanctum')->getJson($base.'/booking-portions')->assertOk()->assertJsonCount(2, 'data')->json('data');
    expect($rows[0]['portion_token'])->toBeNull()->and($rows[1]['portion_token'])->toBeNull();
    $this->deleteJson($base."/bookings/{$booking->id}/portions/0", ['portion_token' => str_repeat('a', 64)])->assertConflict();
    expect($booking->fresh()->quantity)->toBe(2)->and((float) $booking->fresh()->total_price)->toBe(19.8);
});

test('destroy entry booking rejects deleting bookings from billed weeks', function () {
    $plan = RestaurantMenuPlan::factory()->create([
        'school_id' => $this->school->id,
        'start_date' => '2026-04-20',
        'end_date' => '2026-04-24',
    ]);

    $entry = RestaurantMenuPlanEntry::factory()->create([
        'restaurant_menu_plan_id' => $plan->id,
        'plan_date' => '2026-04-22',
        'restaurant_menu_id' => $this->menu->id,
        'menu_title' => 'Ofenkartoffel',
    ]);

    $booking = RestaurantMenuPlanBooking::query()->create([
        'school_id' => $this->school->id,
        'user_id' => $this->admin->id,
        'restaurant_menu_plan_entry_id' => $entry->id,
        'restaurant_eating_time_id' => $this->eatingTime->id,
        'price' => 9.40,
        'quantity' => 1,
        'booked_at' => '2026-04-16 19:39:00',
    ]);

    $this->actingAs($this->admin, 'sanctum')->getJson('/api/admin/restaurant/bookings?week_start=2026-04-20')
        ->assertSuccessful()->assertJsonPath('data.0.can_delete', true);

    RestaurantBilling::factory()->create([
        'school_id' => $this->school->id,
        'created_by_user_id' => $this->admin->id,
        'start_date' => '2026-04-20',
        'end_date' => '2026-04-26',
    ]);

    $this->getJson('/api/admin/restaurant/bookings?week_start=2026-04-20')
        ->assertSuccessful()->assertJsonPath('data.0.can_delete', false);

    $this->actingAs($this->admin, 'sanctum')
        ->deleteJson("/api/admin/restaurant/menu-plans/{$plan->id}/entries/{$entry->id}/bookings/{$booking->id}")
        ->assertStatus(409)
        ->assertJsonPath('message', 'Buchungen aus bereits abgerechneten Wochen können nicht gelöscht werden.');

    expect(RestaurantMenuPlanBooking::query()->find($booking->id))->not->toBeNull();
});

test('destroy entry booking enforces administrator access and the booking school', function () {
    $plan = RestaurantMenuPlan::factory()->create(['school_id' => $this->school->id]);
    $entry = RestaurantMenuPlanEntry::factory()->create(['restaurant_menu_plan_id' => $plan->id]);
    $booking = RestaurantMenuPlanBooking::query()->create([
        'school_id' => $this->school->id, 'user_id' => $this->admin->id,
        'restaurant_menu_plan_entry_id' => $entry->id, 'price' => 8.50, 'quantity' => 1,
    ]);
    $url = "/api/admin/restaurant/menu-plans/{$plan->id}/entries/{$entry->id}/bookings/{$booking->id}";
    $this->deleteJson($url)->assertUnauthorized();
    $this->actingAs($this->teacher, 'sanctum')->deleteJson($url)->assertForbidden();
    $booking->update(['school_id' => $this->otherSchool->id]);
    $this->actingAs($this->admin, 'sanctum')->deleteJson($url)->assertNotFound();
    $this->assertModelExists($booking);
    $booking->update(['school_id' => $this->school->id]);
    $foreignAdmin = User::factory()->create(['school_id' => $this->otherSchool->id]);
    $foreignAdmin->assignRole('admin');
    enableSchoolToolModuleForTests($this->otherSchool, 'restaurant');
    grantSchoolToolLicenceForTests($this->otherSchool, 'Restaurant');
    $this->actingAs($foreignAdmin, 'sanctum')->deleteJson($url)->assertNotFound();
    $this->assertModelExists($booking);
});

test('print downloads menu plan pdf for current school', function () {
    $plan = RestaurantMenuPlan::factory()->create(['school_id' => $this->school->id, 'start_date' => '2026-04-07', 'end_date' => '2026-04-11']);
    $tempPath = storage_path('framework/testing/menu-plan-test.pdf');

    File::ensureDirectoryExists(dirname($tempPath));
    File::put($tempPath, 'pdf-test');

    $mock = Mockery::mock(RestaurantMenuPlanPdfService::class);
    $mock->shouldReceive('createPdf')
        ->once()
        ->andReturn($tempPath);

    $this->app->instance(RestaurantMenuPlanPdfService::class, $mock);

    $this->actingAs($this->admin, 'sanctum')
        ->get("/api/admin/restaurant/menu-plans/{$plan->id}/print")
        ->assertSuccessful()
        ->assertDownload('menu-plan-test.pdf')
        ->assertHeader('content-type', 'application/pdf');
});

test('print downloads booking pdf for current school when requested', function () {
    $plan = RestaurantMenuPlan::factory()->create(['school_id' => $this->school->id, 'start_date' => '2026-04-07', 'end_date' => '2026-04-11']);
    $tempPath = storage_path('framework/testing/menu-plan-bookings-test.pdf');

    File::ensureDirectoryExists(dirname($tempPath));
    File::put($tempPath, 'pdf-test');

    $mock = Mockery::mock(RestaurantMenuPlanPdfService::class);
    $mock->shouldReceive('createBookingsPdf')
        ->once()
        ->andReturn($tempPath);

    $this->app->instance(RestaurantMenuPlanPdfService::class, $mock);

    $this->actingAs($this->admin, 'sanctum')
        ->get("/api/admin/restaurant/menu-plans/{$plan->id}/print?type=bookings")
        ->assertSuccessful()
        ->assertDownload('menu-plan-bookings-test.pdf')
        ->assertHeader('content-type', 'application/pdf');
});

test('print downloads order summary pdf for current school when requested', function () {
    $plan = RestaurantMenuPlan::factory()->create(['school_id' => $this->school->id, 'start_date' => '2026-04-07', 'end_date' => '2026-04-11']);
    $tempPath = storage_path('framework/testing/menu-plan-summary-test.pdf');

    File::ensureDirectoryExists(dirname($tempPath));
    File::put($tempPath, 'pdf-test');

    $mock = Mockery::mock(RestaurantMenuPlanPdfService::class);
    $mock->shouldReceive('createOrderSummaryPdf')
        ->once()
        ->andReturn($tempPath);

    $this->app->instance(RestaurantMenuPlanPdfService::class, $mock);

    $this->actingAs($this->admin, 'sanctum')
        ->get("/api/admin/restaurant/menu-plans/{$plan->id}/print?type=summary")
        ->assertSuccessful()
        ->assertDownload('menu-plan-summary-test.pdf')
        ->assertHeader('content-type', 'application/pdf');
});

test('cannot access plan from another school', function () {
    $plan = RestaurantMenuPlan::factory()->create(['school_id' => $this->otherSchool->id, 'start_date' => '2026-04-07', 'end_date' => '2026-04-11']);

    $this->actingAs($this->admin, 'sanctum')
        ->getJson("/api/admin/restaurant/menu-plans/{$plan->id}")
        ->assertNotFound();
});

test('cannot print plan from another school', function () {
    $plan = RestaurantMenuPlan::factory()->create(['school_id' => $this->otherSchool->id, 'start_date' => '2026-04-07', 'end_date' => '2026-04-11']);

    $this->actingAs($this->admin, 'sanctum')
        ->get("/api/admin/restaurant/menu-plans/{$plan->id}/print")
        ->assertNotFound();
});

test('whole plan deletion requires exact typed confirmation and restaurant administration in the same school', function () {
    $plan = RestaurantMenuPlan::factory()->create(['school_id' => $this->school->id]);
    $url = "/api/admin/restaurant/menu-plans/{$plan->id}";
    $this->deleteJson($url, ['confirmation' => 'MENÜPLAN LÖSCHEN'])->assertUnauthorized();
    $this->actingAs($this->teacher, 'sanctum')->deleteJson($url, ['confirmation' => 'MENÜPLAN LÖSCHEN'])->assertForbidden();
    $this->actingAs($this->admin, 'sanctum')->deleteJson($url)->assertUnprocessable();
    $this->deleteJson($url, ['confirmation' => 'löschen'])->assertUnprocessable();
    expect($plan->fresh())->not->toBeNull();
    $foreign = RestaurantMenuPlan::factory()->create(['school_id' => $this->otherSchool->id]);
    $this->deleteJson("/api/admin/restaurant/menu-plans/{$foreign->id}", ['confirmation' => 'MENÜPLAN LÖSCHEN'])->assertNotFound();
    expect($foreign->fresh())->not->toBeNull();
});

test('a stale delete confirmation cannot remove a partly billed plan or any of its bookings', function () {
    $plan = RestaurantMenuPlan::factory()->create(['school_id' => $this->school->id, 'start_date' => '2026-03-23', 'end_date' => '2026-04-03']);
    $entry = RestaurantMenuPlanEntry::factory()->create(['restaurant_menu_plan_id' => $plan->id, 'restaurant_menu_id' => $this->menu->id, 'plan_date' => '2026-03-24']);
    $entry->eatingTimes()->attach($this->eatingTime->id);
    $booking = RestaurantMenuPlanBooking::query()->create(['school_id' => $this->school->id, 'user_id' => $this->admin->id, 'restaurant_menu_plan_entry_id' => $entry->id, 'price' => 5, 'quantity' => 2, 'booked_at' => now()]);
    $this->actingAs($this->admin, 'sanctum')->getJson("/api/admin/restaurant/menu-plans/{$plan->id}")->assertOk()->assertJsonPath('data.can_delete', true);
    RestaurantBilling::factory()->create(['school_id' => $this->school->id, 'created_by_user_id' => $this->admin->id, 'start_date' => '2026-03-30', 'end_date' => '2026-04-05']);
    $this->deleteJson("/api/admin/restaurant/menu-plans/{$plan->id}", ['confirmation' => 'MENÜPLAN LÖSCHEN'])->assertConflict();
    expect($plan->fresh())->not->toBeNull()->and($booking->fresh())->not->toBeNull()->and($entry->fresh()->eatingTimes()->count())->toBe(1);
    $this->getJson("/api/admin/restaurant/menu-plans/{$plan->id}")->assertJsonPath('data.can_delete', false)->assertJsonPath('data.has_billed_entries', true);
});

test('even an empty menu plan in an already billed period cannot be deleted', function () {
    $plan = RestaurantMenuPlan::factory()->create(['school_id' => $this->school->id, 'start_date' => '2026-03-23', 'end_date' => '2026-03-27']);
    RestaurantBilling::factory()->create(['school_id' => $this->school->id, 'created_by_user_id' => $this->admin->id, 'start_date' => '2026-03-23', 'end_date' => '2026-03-29']);
    $this->actingAs($this->admin, 'sanctum')->deleteJson("/api/admin/restaurant/menu-plans/{$plan->id}", ['confirmation' => 'MENÜPLAN LÖSCHEN'])->assertConflict();
    expect($plan->fresh())->not->toBeNull();
});
