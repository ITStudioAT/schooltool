<?php

namespace App\Http\Controllers\Admin\Restaurant;

use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\Restaurant\SearchRestaurantMenuPlanBookingUsersRequest;
use App\Http\Requests\Admin\Restaurant\StoreRestaurantMenuPlanBookingRequest;
use App\Http\Requests\Admin\Restaurant\StoreRestaurantMenuPlanRequest;
use App\Http\Requests\Admin\Restaurant\UpdateRestaurantMenuPlanRequest;
use App\Http\Resources\Admin\Restaurant\RestaurantMenuPlanResource;
use App\Models\Import116;
use App\Models\RestaurantBilling;
use App\Models\RestaurantMenuPlan;
use App\Models\RestaurantMenuPlanBooking;
use App\Models\RestaurantMenuPlanEntry;
use App\Models\School;
use App\Models\User;
use App\Services\RestaurantBookingService;
use App\Services\RestaurantMenuPlanPdfService;
use App\Services\RestaurantMenuPlanService;
use App\Services\RestaurantService;
use App\Support\RestaurantPdfFile;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

class RestaurantMenuPlanController extends Controller
{
    public function bookings(Request $request, RestaurantService $service): JsonResponse
    {
        if (! $authUser = $this->userHasRole(['admin', 'lunch_admin'])) {
            abort(403, 'Sie haben keine Berechtigung.');
        }

        $validated = $request->validate(['week_start' => ['sometimes', 'required', 'date_format:Y-m-d']]);
        $selectedWeek = null;
        $query = null;

        if (isset($validated['week_start'])) {
            $weekStart = Carbon::parse($validated['week_start'])->startOfDay();
            abort_unless($weekStart->isMonday(), 422, 'Die ausgewählte Woche muss an einem Montag beginnen.');
            $weekEnd = $weekStart->copy()->addDays(6);
            $plans = RestaurantMenuPlan::query()
                ->where('school_id', $authUser->school_id)
                ->where('start_date', '<=', $weekEnd->toDateString())
                ->where('end_date', '>=', $weekStart->toDateString())
                ->get(['id', 'start_date', 'end_date']);
            $query = RestaurantMenuPlanBooking::query()
                ->whereHas('menuPlanEntry', fn ($entries) => $entries
                    ->whereIn('restaurant_menu_plan_id', $plans->pluck('id'))
                    ->whereBetween('plan_date', [$weekStart->toDateString(), $weekEnd->toDateString()]));
            $selectedWeek = [
                'calendar_week' => $weekStart->isoWeek(),
                'week_year' => $weekStart->isoWeekYear(),
                'start_date' => $plans->isEmpty() ? $weekStart->toDateString() : Carbon::parse($plans->min('start_date'))->max($weekStart)->toDateString(),
                'end_date' => $plans->isEmpty() ? $weekEnd->toDateString() : Carbon::parse($plans->max('end_date'))->min($weekEnd)->toDateString(),
            ];
        }

        $bookings = ($query ?? $service->bookingsForOrderablePlansQuery($authUser))
            ->where('school_id', $authUser->school_id)
            ->whereHas('user', fn ($query) => $query->where('school_id', $authUser->school_id))
            ->whereHas('menuPlanEntry.menuPlan', fn ($query) => $query->where('school_id', $authUser->school_id))
            ->with(['user:id,import116_id,first_name,last_name,sex', 'user.roles', 'menuPlanEntry', 'import116:id,school_id,schoolyear_id,student_code,first_name,last_name,class'])
            ->get();

        $recipients = $this->bookingListRecipients($bookings, $authUser);
        $billings = RestaurantBilling::query()->where('school_id', $authUser->school_id)->get(['start_date', 'end_date', 'snapshot']);

        $rows = $bookings->map(function (RestaurantMenuPlanBooking $booking) use ($recipients, $billings): array {
            $recipient = $recipients[$booking->id] ?? null;
            $lastName = $recipient?->last_name ?? ($booking->child_name ?: $booking->user?->last_name);
            $firstName = $recipient?->first_name ?? ($booking->child_name ? '' : $booking->user?->first_name);
            $isBookedUser = ! $booking->child_name
                || $this->normalizeComparableString($booking->child_name) === $this->normalizeComparableString($booking->user?->full_name);

            if (! $recipient && $isBookedUser) {
                $lastName = $booking->user?->last_name;
                $firstName = $booking->user?->first_name;
            }

            $person = trim("{$lastName} {$firstName}") ?: 'Unbekannt';

            if ($recipient && filled($recipient->class)) {
                $person .= ", {$recipient->class}";
            } elseif (! $recipient && $isBookedUser && $booking->user?->hasRole('teacher')) {
                $person .= match ($booking->user->sex) {
                    'w', 'f' => ', Lehrerin',
                    'm' => ', Lehrer',
                    default => ', Lehrkraft',
                };
            }

            return [
                'id' => $booking->id,
                'person' => $person,
                'date' => $booking->menuPlanEntry->plan_date->toDateString(),
                'menu' => $booking->menuPlanEntry->menu_title,
                'plan_id' => $booking->menuPlanEntry->restaurant_menu_plan_id,
                'entry_id' => $booking->restaurant_menu_plan_entry_id,
                'can_delete' => ! $billings->contains(fn (RestaurantBilling $billing): bool => $billing->coversDate($booking->menuPlanEntry->plan_date)),
                'last_name' => $lastName,
                'first_name' => $firstName,
            ];
        })->sort(function (array $left, array $right): int {
            return strnatcasecmp((string) $left['last_name'], (string) $right['last_name'])
                ?: strnatcasecmp((string) $left['first_name'], (string) $right['first_name'])
                ?: strcmp($left['date'], $right['date'])
                ?: ($left['id'] <=> $right['id']);
        })->values()->map(fn (array $row): array => array_diff_key($row, array_flip(['last_name', 'first_name'])));

        return response()->json(['data' => $rows, 'meta' => ['selected_week' => $selectedWeek]], 200, $this->noStoreHeaders());
    }

    /**
     * @param  Collection<int, RestaurantMenuPlanBooking>  $bookings
     * @return array<int, Import116>
     */
    private function bookingListRecipients(Collection $bookings, User $authUser): array
    {
        if ($bookings->isEmpty()) {
            return [];
        }

        $imports = Import116::query()
            ->where('school_id', $authUser->school_id)
            ->where('schoolyear_id', $authUser->schoolyear_id)
            ->where(function ($query) use ($bookings): void {
                $query->whereIn('id', $bookings->pluck('import116_id')->merge($bookings->pluck('user.import116_id'))->filter())
                    ->orWhereIn('user_id', $bookings->pluck('user_id'))
                    ->orWhereIn('student_code', $bookings->pluck('import116.student_code')->filter())
                    ->orWhere(function ($nameQuery) use ($bookings): void {
                        $nameQuery->whereIn(DB::raw('LOWER(TRIM(first_name))'), $bookings->pluck('user.first_name')->map(fn ($name) => $this->normalizeComparableString($name))->filter())
                            ->whereIn(DB::raw('LOWER(TRIM(last_name))'), $bookings->pluck('user.last_name')->map(fn ($name) => $this->normalizeComparableString($name))->filter());
                    });
            })
            ->get();

        return $bookings->mapWithKeys(function (RestaurantMenuPlanBooking $booking) use ($imports, $authUser): array {
            $matches = $imports->filter(function (Import116 $import) use ($booking, $authUser, $imports): bool {
                $linkedRecipient = $booking->import116;

                if ($linkedRecipient?->school_id === $authUser->school_id) {
                    return $import->id === $linkedRecipient->id || $import->student_code === $linkedRecipient->student_code;
                }

                if ($booking->child_name) {
                    $childName = $this->normalizeComparableString($booking->child_name);

                    return $childName === $this->normalizeComparableString("{$import->first_name} {$import->last_name}")
                        || $childName === $this->normalizeComparableString("{$import->last_name} {$import->first_name}");
                }

                if ($imports->contains('id', $booking->user?->import116_id)) {
                    return $import->id === $booking->user->import116_id;
                }

                if ($imports->contains('user_id', $booking->user_id)) {
                    return $import->user_id === $booking->user_id;
                }

                return $this->normalizedStudentKey($import->first_name, $import->last_name) === $this->normalizedStudentKey($booking->user?->first_name, $booking->user?->last_name);
            })->values();

            return $matches->count() === 1 ? [$booking->id => $matches->first()] : [];
        })->all();
    }

    public function index(RestaurantMenuPlanService $service): JsonResponse
    {
        if (! $authUser = $this->userHasRole(['admin', 'lunch_admin'])) {
            abort(403, 'Sie haben keine Berechtigung.');
        }

        $plans = $service->plansForUser($authUser);

        return response()->json([
            'data' => RestaurantMenuPlanResource::collection($plans),
        ], 200, $this->noStoreHeaders());
    }

    public function show(int $id, RestaurantMenuPlanService $service): JsonResponse
    {
        if (! $authUser = $this->userHasRole(['admin', 'lunch_admin'])) {
            abort(403, 'Sie haben keine Berechtigung.');
        }

        $plan = $service->findForUser($authUser, $id);

        if (! $plan) {
            abort(404, 'Menüplan nicht gefunden.');
        }

        return response()->json([
            'data' => RestaurantMenuPlanResource::make($plan),
        ], 200, $this->noStoreHeaders());
    }

    public function store(StoreRestaurantMenuPlanRequest $request, RestaurantMenuPlanService $service): JsonResponse
    {
        if (! $authUser = $this->userHasRole(['admin', 'lunch_admin'])) {
            abort(403, 'Sie haben keine Berechtigung.');
        }

        $plan = $service->createForUser($authUser, $request->validated());

        return response()->json([
            'message' => 'Menüplan wurde gespeichert.',
            'data' => RestaurantMenuPlanResource::make($plan),
        ], 201);
    }

    public function update(UpdateRestaurantMenuPlanRequest $request, int $id, RestaurantMenuPlanService $service): JsonResponse
    {
        if (! $authUser = $this->userHasRole(['admin', 'lunch_admin'])) {
            abort(403, 'Sie haben keine Berechtigung.');
        }

        $plan = $service->updateForUser($authUser, $id, $request->validated());

        if (! $plan) {
            abort(404, 'Menüplan nicht gefunden.');
        }

        return response()->json([
            'message' => 'Menüplan wurde aktualisiert.',
            'data' => RestaurantMenuPlanResource::make($plan),
        ]);
    }

    public function destroy(Request $request, int $id, RestaurantMenuPlanService $service): JsonResponse
    {
        if (! $authUser = $this->userHasRole(['admin', 'lunch_admin'])) {
            abort(403, 'Sie haben keine Berechtigung.');
        }

        $request->validate(['confirmation' => ['required', 'string', 'in:MENÜPLAN LÖSCHEN']]);

        $deleted = $service->deleteForUser($authUser, $id);

        if ($deleted === null) {
            abort(404, 'Menüplan nicht gefunden.');
        }

        if ($deleted === false) {
            return response()->json([
                'message' => 'Menüplan kann nicht gelöscht werden, da er bereits ganz oder teilweise verrechnet wurde.',
            ], 409);
        }

        return response()->json([
            'message' => 'Menüplan wurde gelöscht.',
        ]);
    }

    public function toggleLock(int $id, RestaurantMenuPlanService $service): JsonResponse
    {
        if (! $authUser = $this->userHasRole(['admin', 'lunch_admin'])) {
            abort(403, 'Sie haben keine Berechtigung.');
        }

        $plan = $service->toggleLockForUser($authUser, $id);

        if (! $plan) {
            abort(404, 'Menüplan nicht gefunden.');
        }

        return response()->json([
            'message' => 'Menüplan wurde aktualisiert.',
            'data' => RestaurantMenuPlanResource::make($plan),
        ]);
    }

    public function searchEntryBookingUsers(
        SearchRestaurantMenuPlanBookingUsersRequest $request,
        int $planId,
        int $entryId,
        RestaurantMenuPlanService $service,
        RestaurantBookingService $bookingService
    ): JsonResponse {
        if (! $authUser = $this->userHasRole(['admin', 'lunch_admin'])) {
            abort(403, 'Sie haben keine Berechtigung.');
        }

        [$plan, $entry] = $this->resolvePlanAndEntry($authUser, $planId, $entryId, $service);

        if ($this->weekIsBilled((int) $plan->school_id, $entry->plan_date)) {
            return response()->json([
                'message' => 'Buchungen aus bereits abgerechneten Wochen können nicht hinzugefügt werden.',
            ], 409);
        }

        $searchString = trim((string) ($request->validated()['search_string'] ?? ''));

        if ($searchString === '' || mb_strlen($searchString) < 2) {
            return response()->json([
                'data' => [],
            ], 200, $this->noStoreHeaders());
        }

        $users = User::query()
            ->where('school_id', $plan->school_id)
            ->whereNotNull('sepa_at')
            ->whereHas('roles', function ($query): void {
                $query->where('name', 'lunch_user');
            })
            ->where(function ($query) use ($searchString): void {
                $query
                    ->where('last_name', 'like', "%{$searchString}%")
                    ->orWhere('first_name', 'like', "%{$searchString}%")
                    ->orWhere('email', 'like', "%{$searchString}%")
                    ->orWhere('schoolclass', 'like', "%{$searchString}%");
            })
            ->orderBy('last_name')
            ->orderBy('first_name')
            ->orderBy('email')
            ->limit(12)
            ->get(['id', 'school_id', 'first_name', 'last_name', 'email', 'schoolclass']);

        return response()->json([
            'data' => $users->map(function (User $user) use ($bookingService, $authUser): array {
                $childOptions = $bookingService->getChildOptionsForUser($user, $authUser->schoolyear_id);

                return [
                    'id' => $user->id,
                    'name' => $user->full_name,
                    'email' => (string) $user->email,
                    'schoolclass' => filled($user->schoolclass) ? (string) $user->schoolclass : null,
                    'available_recipient_count' => max(1, count($childOptions)),
                    'child_options' => $childOptions,
                ];
            })->values(),
        ], 200, $this->noStoreHeaders());
    }

    public function entryBookings(int $planId, int $entryId, RestaurantMenuPlanService $service): JsonResponse
    {
        if (! $authUser = $this->userHasRole(['admin', 'lunch_admin'])) {
            abort(403, 'Sie haben keine Berechtigung.');
        }

        [$plan, $entry] = $this->resolvePlanAndEntry($authUser, $planId, $entryId, $service);

        $canDeleteBookings = ! $this->weekIsBilled((int) $plan->school_id, $entry->plan_date);

        $bookings = RestaurantMenuPlanBooking::query()
            ->where('restaurant_menu_plan_entry_id', $entryId)
            ->with(['user:id,first_name,last_name,email', 'eatingTime', 'import116:id,class'])
            ->get();

        $resolvedOrderedForLabels = $this->resolveOrderedForLabels($bookings, (int) $plan->school_id);

        $bookings = $bookings
            ->map(fn (RestaurantMenuPlanBooking $booking) => [
                'id' => $booking->id,
                'user_name' => $booking->user?->email ?: ($booking->user?->full_name ?: 'Unbekannt'),
                'user_email' => $booking->user?->email ?? '',
                'child_name' => $booking->child_name,
                'ordered_for' => $resolvedOrderedForLabels[$booking->id] ?? $this->orderedForFallback($booking),
                'eating_time' => $this->resolvedEatingTime($booking),
                'quantity' => $booking->quantity,
                'booked_at' => $this->resolvedBookedAt($booking),
                'notes' => $booking->notes,
            ])
            ->sortBy('ordered_for', SORT_NATURAL | SORT_FLAG_CASE)
            ->values();

        return response()->json([
            'data' => $bookings,
            'meta' => [
                'can_delete_bookings' => $canDeleteBookings,
            ],
        ], 200, $this->noStoreHeaders());
    }

    public function entryBookingPortions(int $planId, int $entryId, RestaurantMenuPlanService $service, RestaurantBookingService $bookingService): JsonResponse
    {
        if (! $authUser = $this->userHasRole(['admin', 'lunch_admin'])) {
            abort(403, 'Sie haben keine Berechtigung.');
        }
        [$plan, $entry] = $this->resolvePlanAndEntry($authUser, $planId, $entryId, $service);
        $bookings = RestaurantMenuPlanBooking::query()->where('school_id', $authUser->school_id)
            ->whereHas('user', fn ($users) => $users->where('school_id', $authUser->school_id))
            ->where('restaurant_menu_plan_entry_id', $entryId)
            ->with(['user:id,first_name,last_name,email', 'eatingTime', 'import116:id,first_name,last_name,class'])->get();
        $labels = $this->resolveOrderedForLabels($bookings, (int) $plan->school_id);
        $recipientIds = $bookings->flatMap(fn (RestaurantMenuPlanBooking $booking): array => collect(data_get($booking->metadata, 'recipients', []))
            ->pluck('import116_id')->filter()->all())->unique()->values()->all();
        $students = Import116::query()->where('school_id', $authUser->school_id)->whereIn('id', $recipientIds)
            ->get(['id', 'first_name', 'last_name', 'class'])->keyBy('id');
        $rows = [];
        foreach ($bookings as $booking) {
            $row = ['id' => $booking->id, 'user_name' => $booking->user?->email ?: ($booking->user?->full_name ?: 'Unbekannt'),
                'user_email' => $booking->user?->email ?? '', 'child_name' => $booking->child_name,
                'ordered_for' => $labels[$booking->id] ?? $this->orderedForFallback($booking),
                'eating_time' => $this->resolvedEatingTime($booking), 'booked_at' => $this->resolvedBookedAt($booking), 'notes' => $booking->notes];
            $recipients = $this->bookingPortions($booking, $bookingService);
            for ($index = 0; $index < $booking->quantity; $index++) {
                $recipient = $recipients[$index] ?? null;
                $label = $recipient['name'] ?? 'Empfänger nicht eindeutig';
                $student = $recipient && $recipient['import116_id'] ? $students->get($recipient['import116_id']) : null;
                $class = null;
                if (! data_get($booking->metadata, 'recipients')) {
                    if ($index === 0) {
                        [$label, $class] = array_pad(explode(', ', $row['ordered_for'], 2), 2, null);
                        $student = $booking->import116;
                    } else {
                        $label = 'Empfänger nicht einzeln erfasst';
                    }
                }
                $name = $this->portionDisplayName($label, $student, $booking->user, $class);
                $rows[] = [...$row, 'ordered_for' => $name['display'], 'sort_last' => $name['last'], 'sort_first' => $name['first'],
                    'quantity' => 1, 'portion_index' => $index,
                    'portion_token' => $recipients === null || ! $this->hasConsistentPortionPrice($booking)
                        ? null : $this->bookingPortionToken($booking, $index)];
            }
        }
        $collator = class_exists(\Collator::class) ? new \Collator('de_AT') : null;
        usort($rows, fn (array $a, array $b): int => ($collator?->compare($a['sort_last'], $b['sort_last']) ?? strnatcasecmp($a['sort_last'], $b['sort_last']))
            ?: ($collator?->compare($a['sort_first'], $b['sort_first']) ?? strnatcasecmp($a['sort_first'], $b['sort_first']))
            ?: ($a['id'] <=> $b['id']) ?: ($a['portion_index'] <=> $b['portion_index']));
        $rows = array_map(fn (array $row): array => array_diff_key($row, array_flip(['sort_last', 'sort_first'])), $rows);

        return response()->json(['data' => $rows, 'meta' => [
            'can_delete_bookings' => ! $this->weekIsBilled((int) $plan->school_id, $entry->plan_date),
        ]], 200, $this->noStoreHeaders());
    }

    /** @return array{display: string, last: string, first: string} */
    private function portionDisplayName(string $name, ?Import116 $student, ?User $user, ?string $class): array
    {
        $name = trim(preg_replace('/\s+/u', ' ', $name));
        if (in_array($name, ['Empfänger nicht eindeutig', 'Empfänger nicht einzeln erfasst'], true)) {
            return ['display' => $name, 'last' => 'zzzzzzzz', 'first' => $name];
        }
        foreach ([$student, $user] as $person) {
            if (! $person) {
                continue;
            }
            $first = trim((string) $person->first_name);
            $last = trim((string) $person->last_name);
            $normalized = $this->normalizeComparableString($name);
            if ($first !== '' && $last !== '' && in_array($normalized, [
                $this->normalizeComparableString($first.' '.$last), $this->normalizeComparableString($last.' '.$first),
            ], true)) {
                $class ??= $person instanceof Import116 ? $this->trimNullableString($person->class) : null;

                return ['display' => trim($last.' '.$first).($class ? ', '.$class : ''), 'last' => $last, 'first' => $first];
            }
        }
        if (str_contains($name, '@')) {
            return ['display' => $name.($class ? ', '.$class : ''), 'last' => $name, 'first' => ''];
        }
        if (str_contains($name, ',')) {
            [$last, $first] = array_map('trim', explode(',', $name, 2));
        } else {
            $parts = preg_split('/\s+/u', $name);
            $last = array_pop($parts) ?? '';
            $first = implode(' ', $parts);
        }

        return ['display' => trim($last.' '.$first).($class ? ', '.$class : ''), 'last' => $last, 'first' => $first];
    }

    /** @return list<array{name: string, type: string, import116_id: ?int}>|null */
    private function bookingPortions(RestaurantMenuPlanBooking $booking, RestaurantBookingService $service): ?array
    {
        $raw = data_get($booking->metadata, 'recipients');
        $recipients = $service->recipientsForBooking($booking);
        if (is_array($raw) && $raw !== []) {
            if (! array_is_list($raw) || count($raw) !== $booking->quantity || count($recipients) !== $booking->quantity
                || collect($raw)->contains(fn (mixed $recipient): bool => ! is_array($recipient))) {
                return null;
            }

            return $recipients;
        }
        if ($raw !== null && $raw !== []) {
            return null;
        }

        return count($recipients) === 1 && $booking->quantity === 1 ? $recipients : null;
    }

    private function bookingPortionToken(RestaurantMenuPlanBooking $booking, int $index): string
    {
        return hash('sha256', json_encode([$booking->getAttributes(), $index], JSON_THROW_ON_ERROR));
    }

    private function hasConsistentPortionPrice(RestaurantMenuPlanBooking $booking): bool
    {
        if ($booking->quantity === 1) {
            return true;
        }
        if ($booking->price === null) {
            return false;
        }

        return $booking->total_price === null
            || (int) round((float) $booking->total_price * 100) === (int) round((float) $booking->price * 100) * $booking->quantity;
    }

    public function storeEntryBooking(
        StoreRestaurantMenuPlanBookingRequest $request,
        int $planId,
        int $entryId,
        RestaurantMenuPlanService $service,
        RestaurantBookingService $bookingService
    ): JsonResponse {
        if (! $authUser = $this->userHasRole(['admin', 'lunch_admin'])) {
            abort(403, 'Sie haben keine Berechtigung.');
        }

        [$plan, $entry] = $this->resolvePlanAndEntry($authUser, $planId, $entryId, $service);

        if ($this->weekIsBilled((int) $plan->school_id, $entry->plan_date)) {
            return response()->json([
                'message' => 'Buchungen aus bereits abgerechneten Wochen können nicht hinzugefügt werden.',
            ], 409);
        }

        $validated = $request->validated()['data'];
        $targetUser = $this->eligibleBookingUser((int) $plan->school_id, (int) $validated['user_id']);

        if (! $targetUser) {
            return response()->json([
                'message' => 'Der ausgewählte Benutzer ist kein aktiver Restaurantbenutzer mit SEPA.',
            ], 422);
        }

        $selectedEatingTimeId = isset($validated['restaurant_eating_time_id'])
            ? (int) $validated['restaurant_eating_time_id']
            : null;
        $entryEatingTimeIds = $entry->eatingTimes
            ->pluck('id')
            ->map(fn (mixed $id): int => (int) $id)
            ->all();

        if ($entryEatingTimeIds !== [] && $selectedEatingTimeId === null) {
            return response()->json([
                'message' => 'Bitte wählen Sie eine Speisezeit aus.',
            ], 422);
        }

        if ($selectedEatingTimeId !== null && ! in_array($selectedEatingTimeId, $entryEatingTimeIds, true)) {
            return response()->json([
                'message' => 'Die ausgewählte Speisezeit gehört nicht zu diesem Menü.',
            ], 422);
        }

        if ($bookingService->hasUserBookedEntry($targetUser, $entry, $selectedEatingTimeId)) {
            return response()->json([
                'message' => 'Für diesen Benutzer existiert bereits eine Buchung für dieses Menü und diese Speisezeit.',
            ], 422);
        }

        $quantity = (int) $validated['quantity'];
        $recipients = $this->recipientsForManualBooking($targetUser, $bookingService, $validated, $authUser->schoolyear_id);

        if ($recipients === null) {
            return response()->json([
                'message' => 'Bitte wählen Sie für sich selbst genau ein Menü oder für jedes Menü ein zugeordnetes Kind aus dem aktuellen Schuljahr.',
            ], 422);
        }

        $booking = $bookingService->createBooking($targetUser, $entry, [
            'restaurant_eating_time_id' => $selectedEatingTimeId,
            'quantity' => $quantity,
            'recipients' => $recipients,
            'single_recipient_customized' => false,
            'remember_defaults' => false,
            'booked_at' => now(),
        ])->load(['user:id,first_name,last_name,email', 'eatingTime', 'import116:id,class']);

        $resolvedOrderedForLabels = $this->resolveOrderedForLabels(new Collection([$booking]), (int) $plan->school_id);

        return response()->json([
            'message' => 'Buchung wurde hinzugefügt.',
            'data' => [
                'id' => $booking->id,
                'user_name' => $booking->user?->email ?: ($booking->user?->full_name ?: 'Unbekannt'),
                'user_email' => $booking->user?->email ?? '',
                'ordered_for' => $resolvedOrderedForLabels[$booking->id] ?? $this->orderedForFallback($booking),
                'eating_time' => $this->resolvedEatingTime($booking),
                'quantity' => $booking->quantity,
                'booked_at' => $this->resolvedBookedAt($booking),
            ],
        ], 201);
    }

    public function destroyEntryBooking(int $planId, int $entryId, int $bookingId, RestaurantMenuPlanService $service): JsonResponse
    {
        if (! $authUser = $this->userHasRole(['admin', 'lunch_admin'])) {
            abort(403, 'Sie haben keine Berechtigung.');
        }

        [$plan, $entry] = $this->resolvePlanAndEntry($authUser, $planId, $entryId, $service);

        return DB::transaction(function () use ($authUser, $plan, $entry, $entryId, $bookingId): JsonResponse {
            $booking = RestaurantMenuPlanBooking::query()
                ->where('school_id', $authUser->school_id)
                ->whereHas('user', fn ($users) => $users->where('school_id', $authUser->school_id))
                ->where('restaurant_menu_plan_entry_id', $entryId)
                ->lockForUpdate()
                ->find($bookingId);

            if (! $booking) {
                abort(404, 'Buchung nicht gefunden.');
            }

            if ($this->weekIsBilled((int) $plan->school_id, $entry->plan_date, true)) {
                return response()->json([
                    'message' => 'Buchungen aus bereits abgerechneten Wochen können nicht gelöscht werden.',
                ], 409);
            }

            $booking->delete();

            return response()->json(['message' => 'Buchung wurde gelöscht.']);
        });
    }

    public function destroyEntryBookingPortion(Request $request, int $planId, int $entryId, int $bookingId, int $portionIndex,
        RestaurantMenuPlanService $service, RestaurantBookingService $bookingService): JsonResponse
    {
        if (! $authUser = $this->userHasRole(['admin', 'lunch_admin'])) {
            abort(403, 'Sie haben keine Berechtigung.');
        }
        $validated = $request->validate(['portion_token' => ['required', 'string', 'regex:/\A[a-f0-9]{64}\z/']]);
        [$plan, $entry] = $this->resolvePlanAndEntry($authUser, $planId, $entryId, $service);

        return DB::transaction(function () use ($authUser, $plan, $entry, $entryId, $bookingId, $portionIndex, $validated, $bookingService): JsonResponse {
            School::query()->whereKey($plan->school_id)->lockForUpdate()->firstOrFail();
            $booking = RestaurantMenuPlanBooking::query()->where('school_id', $authUser->school_id)
                ->whereHas('user', fn ($users) => $users->where('school_id', $authUser->school_id))
                ->where('restaurant_menu_plan_entry_id', $entryId)->with('user:id,first_name,last_name,email')
                ->lockForUpdate()->find($bookingId);
            abort_unless($booking, 404, 'Buchung nicht gefunden.');
            if ($this->weekIsBilled((int) $plan->school_id, $entry->plan_date, true)) {
                return response()->json(['message' => 'Buchungen aus bereits abgerechneten Wochen können nicht gelöscht werden.'], 409);
            }
            $recipients = $this->bookingPortions($booking, $bookingService);
            abort_unless($recipients !== null && $this->hasConsistentPortionPrice($booking) && isset($recipients[$portionIndex])
                && hash_equals($this->bookingPortionToken($booking, $portionIndex), $validated['portion_token']), 409,
                'Die Buchung hat sich geändert. Bitte die Liste erneut laden.');
            if ($booking->quantity === 1) {
                $booking->delete();

                return response()->json(['message' => 'Portion wurde gelöscht.']);
            }
            $metadata = $booking->metadata ?? [];
            if (! empty($metadata['recipients'])) {
                array_splice($metadata['recipients'], $portionIndex, 1);
                $booking->metadata = $metadata;
                $remaining = $bookingService->recipientsForBooking($booking)[0];
                $booking->child_name = $remaining['name'];
                $booking->child_type = $remaining['type'];
                $booking->import116_id = $remaining['import116_id'];
            }
            $booking->quantity--;
            $booking->save();

            return response()->json(['message' => 'Portion wurde gelöscht.']);
        }, attempts: 3);
    }

    public function print(Request $request, int $id, RestaurantMenuPlanService $service, RestaurantMenuPlanPdfService $pdfService): BinaryFileResponse
    {
        if (! $authUser = $this->userHasRole(['admin', 'lunch_admin'])) {
            abort(403, 'Sie haben keine Berechtigung.');
        }

        $plan = $service->findForUser($authUser, $id);

        if (! $plan) {
            abort(404, 'Menüplan nicht gefunden.');
        }

        $path = match ((string) $request->query('type', 'plan')) {
            'bookings' => $pdfService->createBookingsPdf($plan),
            'summary' => $pdfService->createOrderSummaryPdf($plan),
            default => $pdfService->createPdf($plan),
        };

        return response()
            ->download($path, RestaurantPdfFile::downloadName($path), [
                'Content-Type' => 'application/pdf',
                'Cache-Control' => 'private, no-store, max-age=0',
                'X-Content-Type-Options' => 'nosniff',
            ])
            ->deleteFileAfterSend(true);
    }

    /**
     * @return array<string, string>
     */
    private function noStoreHeaders(): array
    {
        return [
            'Cache-Control' => 'private, no-store, max-age=0',
            'Pragma' => 'no-cache',
            'Expires' => '0',
        ];
    }

    private function weekIsBilled(int $schoolId, mixed $planDate, bool $lock = false): bool
    {
        if (! $planDate) {
            return false;
        }

        $date = $planDate instanceof Carbon
            ? $planDate->copy()->startOfDay()
            : Carbon::parse((string) $planDate)->startOfDay();

        $query = RestaurantBilling::query()
            ->where('school_id', $schoolId)
            ->coveringDate($date);

        return $lock ? $query->lockForUpdate()->first(['id']) !== null : $query->exists();
    }

    /**
     * @return array{0: RestaurantMenuPlan, 1: RestaurantMenuPlanEntry}
     */
    private function resolvePlanAndEntry(User $authUser, int $planId, int $entryId, RestaurantMenuPlanService $service): array
    {
        $plan = $service->findForUser($authUser, $planId);

        if (! $plan) {
            abort(404, 'Menüplan nicht gefunden.');
        }

        $entry = $plan->entries->firstWhere('id', $entryId);

        if (! $entry) {
            abort(404, 'Eintrag nicht gefunden.');
        }

        return [$plan, $entry];
    }

    private function eligibleBookingUser(int $schoolId, int $userId): ?User
    {
        return User::query()
            ->whereKey($userId)
            ->where('school_id', $schoolId)
            ->whereNotNull('sepa_at')
            ->whereHas('roles', function ($query): void {
                $query->where('name', 'lunch_user');
            })
            ->first();
    }

    /**
     * @return array<int, array{name:string,type:string,import116_id:int|null}>|null
     */
    private function recipientsForManualBooking(User $user, RestaurantBookingService $bookingService, array $data, ?int $schoolyearId): ?array
    {
        $quantity = (int) $data['quantity'];

        if ($data['recipient_type'] === 'self') {
            return $quantity === 1 ? [[
                'name' => $user->full_name,
                'type' => 'self',
                'import116_id' => null,
            ]] : null;
        }

        $childIds = array_map('intval', $data['child_ids']);
        $childOptions = collect($bookingService->getChildOptionsForUser($user, $schoolyearId))->keyBy('id');

        if (count($childIds) !== $quantity || count(array_unique($childIds)) !== $quantity || array_diff($childIds, $childOptions->keys()->all()) !== []) {
            return null;
        }

        return collect($childIds)
            ->map(fn (int $id): array => $childOptions->get($id))
            ->map(function (array $child): array {
                return [
                    'name' => $child['name'],
                    'type' => 'child',
                    'import116_id' => $child['id'],
                ];
            })
            ->values()
            ->all();
    }

    /**
     * @param  Collection<int, RestaurantMenuPlanBooking>  $bookings
     * @return array<int, string>
     */
    private function resolveOrderedForLabels(Collection $bookings, int $schoolId): array
    {
        $bookingUsers = $bookings
            ->map(function (RestaurantMenuPlanBooking $booking): ?array {
                if ($booking->child_type === 'self') {
                    return null;
                }

                $firstName = $this->normalizeComparableString($booking->user?->first_name);
                $lastName = $this->normalizeComparableString($booking->user?->last_name);
                $email = $this->normalizeEmail($booking->user?->email);

                if ($firstName === null || $lastName === null || $email === null) {
                    return null;
                }

                return [
                    'booking_id' => (int) $booking->id,
                    'first_name' => $firstName,
                    'last_name' => $lastName,
                    'email' => $email,
                ];
            })
            ->filter()
            ->values();

        if ($bookingUsers->isEmpty()) {
            return [];
        }

        $candidateImports = Import116::query()
            ->where('school_id', $schoolId)
            ->where(function ($query) use ($bookingUsers): void {
                $firstNames = $bookingUsers->pluck('first_name')->unique()->all();
                $lastNames = $bookingUsers->pluck('last_name')->unique()->all();
                $emails = $bookingUsers->pluck('email')->unique()->all();

                $query
                    ->where(function ($nameQuery) use ($firstNames, $lastNames): void {
                        $nameQuery
                            ->whereIn(DB::raw('LOWER(TRIM(first_name))'), $firstNames)
                            ->whereIn(DB::raw('LOWER(TRIM(last_name))'), $lastNames);
                    })
                    ->orWhereIn(DB::raw('LOWER(TRIM(email))'), $emails)
                    ->orWhereIn(DB::raw('LOWER(TRIM(mother_email))'), $emails)
                    ->orWhereIn(DB::raw('LOWER(TRIM(father_email))'), $emails);
            })
            ->get(['first_name', 'last_name', 'class', 'email', 'mother_name', 'mother_email', 'father_name', 'father_email']);

        return $bookingUsers
            ->mapWithKeys(function (array $bookingUser) use ($candidateImports): array {
                $importsForMailbox = $candidateImports
                    ->filter(fn (Import116 $import): bool => $this->importMatchesBookingMailbox($import, $bookingUser['email']))
                    ->values();

                $matchedOrderedForLabels = $importsForMailbox
                    ->filter(function (Import116 $import) use ($bookingUser): bool {
                        return $this->normalizedStudentKey($import->first_name, $import->last_name) === $this->normalizedStudentKey($bookingUser['first_name'], $bookingUser['last_name']);
                    })
                    ->map(function (Import116 $import): ?string {
                        return $this->orderedForLabelFromImport($import);
                    })
                    ->filter()
                    ->unique()
                    ->values();

                if ($matchedOrderedForLabels->count() !== 1) {
                    $matchedOrderedForLabels = $importsForMailbox
                        ->map(function (Import116 $import): ?string {
                            return $this->orderedForLabelFromImport($import);
                        })
                        ->filter()
                        ->unique()
                        ->values();
                }

                if ($matchedOrderedForLabels->count() !== 1) {
                    return [];
                }

                return [(int) $bookingUser['booking_id'] => (string) $matchedOrderedForLabels->first()];
            })
            ->all();
    }

    private function orderedForLabelFromImport(Import116 $import): ?string
    {
        $studentName = trim(implode(' ', array_filter([
            $this->trimNullableString($import->first_name),
            $this->trimNullableString($import->last_name),
        ])));
        $class = $this->trimNullableString($import->class);

        if ($studentName === '') {
            return null;
        }

        return $class !== null ? "{$studentName}, {$class}" : $studentName;
    }

    private function orderedForFallback(RestaurantMenuPlanBooking $booking): string
    {
        $importClass = $this->trimNullableString($booking->import116?->class);

        if ($booking->child_name) {
            return $importClass !== null ? "{$booking->child_name}, {$importClass}" : $booking->child_name;
        }

        $name = trim((string) $booking->user?->full_name);

        if ($name === '') {
            $name = 'Unbekannt';
        }

        return $importClass !== null ? "{$name}, {$importClass}" : $name;
    }

    private function resolvedEatingTime(RestaurantMenuPlanBooking $booking): ?string
    {
        $legacyPlanTime = data_get($booking->metadata, 'legacy_plan_time');

        if (is_string($legacyPlanTime) && trim($legacyPlanTime) !== '') {
            return $this->formatTimeValue($legacyPlanTime);
        }

        return $this->formatTimeValue($booking->eatingTime?->eating_time);
    }

    private function resolvedBookedAt(RestaurantMenuPlanBooking $booking): ?string
    {
        $legacyBookedAt = data_get($booking->metadata, 'legacy_booked_at');

        if (is_string($legacyBookedAt) && trim($legacyBookedAt) !== '') {
            return $this->formatDateTimeValue($legacyBookedAt);
        }

        return $booking->booked_at?->format('d.m.Y H:i');
    }

    private function normalizedStudentKey(?string $firstName, ?string $lastName): string
    {
        return implode('|', array_filter([
            $this->normalizeComparableString($firstName),
            $this->normalizeComparableString($lastName),
        ]));
    }

    private function emailsReferToSameMailbox(?string $left, ?string $right): bool
    {
        $normalizedLeft = $this->normalizeEmail($left);
        $normalizedRight = $this->normalizeEmail($right);

        if ($normalizedLeft === null || $normalizedRight === null) {
            return false;
        }

        if ($normalizedLeft === $normalizedRight) {
            return true;
        }

        return $this->emailLocalPart($normalizedLeft) !== null
            && $this->emailLocalPart($normalizedLeft) === $this->emailLocalPart($normalizedRight);
    }

    private function importMatchesBookingMailbox(Import116 $import, string $bookingEmail): bool
    {
        return $this->emailsReferToSameMailbox($import->email, $bookingEmail)
            || $this->emailsReferToSameMailbox($import->mother_email, $bookingEmail)
            || $this->emailsReferToSameMailbox($import->father_email, $bookingEmail);
    }

    private function emailLocalPart(string $email): ?string
    {
        $parts = explode('@', $email, 2);
        $localPart = trim((string) ($parts[0] ?? ''));

        return $localPart !== '' ? $localPart : null;
    }

    private function normalizeEmail(?string $email): ?string
    {
        $normalized = trim(mb_strtolower((string) $email));

        return $normalized !== '' ? $normalized : null;
    }

    private function normalizeComparableString(?string $value): ?string
    {
        $normalized = trim(mb_strtolower((string) $value));

        return $normalized !== '' ? $normalized : null;
    }

    private function trimNullableString(?string $value): ?string
    {
        $normalized = trim((string) $value);

        return $normalized !== '' ? $normalized : null;
    }

    private function formatTimeValue(?string $value): ?string
    {
        $normalized = trim((string) $value);

        if ($normalized === '') {
            return null;
        }

        if (preg_match('/^\d{2}:\d{2}/', $normalized, $matches) === 1) {
            return $matches[0];
        }

        return $normalized;
    }

    private function formatDateTimeValue(?string $value): ?string
    {
        $normalized = trim((string) $value);

        if ($normalized === '') {
            return null;
        }

        try {
            return Carbon::parse($normalized)->format('d.m.Y H:i');
        } catch (\Throwable) {
            return $normalized;
        }
    }
}
