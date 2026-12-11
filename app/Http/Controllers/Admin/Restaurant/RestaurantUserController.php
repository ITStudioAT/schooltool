<?php

namespace App\Http\Controllers\Admin\Restaurant;

use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\Restaurant\RestaurantUserIndexRequest;
use App\Http\Requests\Admin\Restaurant\RestaurantUserSepaUpdateRequest;
use App\Http\Resources\Admin\PaginateResource;
use App\Http\Resources\Admin\RestaurantUserListResource;
use App\Models\Import116;
use App\Models\RestaurantSepaMandate;
use App\Models\SchoolTool;
use App\Models\Teacher;
use App\Models\User;
use App\Services\ProfileSecurityConfirmation;
use App\Services\RestaurantHomepageAuthService;
use App\Services\RestaurantSepaArchive;
use App\Services\RestaurantSepaMandatePdfService;
use App\Services\UserService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;

class RestaurantUserController extends Controller
{
    public function index(RestaurantUserIndexRequest $request): JsonResponse
    {
        if (! $authUser = $this->userHasRole(['admin', 'lunch_admin'])) {
            abort(403, 'Sie haben keine Berechtigung.');
        }

        $validated = $request->validated();
        $searchString = $validated['search_string'] ?? null;
        $onlyPendingConfirmation = (bool) ($validated['only_pending_confirmation'] ?? false);
        $onlyWithoutSepa = (bool) ($validated['only_without_sepa'] ?? false);
        $pendingConfirmationTotal = $this->restaurantCandidateUsersQuery($authUser->school_id)
            ->count();

        $users = $this->restaurantUsersQuery($authUser->school_id)
            ->with('roles')
            ->when($onlyPendingConfirmation, function ($query): void {
                $query->whereHas('roles', function (Builder $roleQuery): void {
                    $roleQuery->where('name', 'lunch_candidate');
                });
            })
            ->when($onlyWithoutSepa, function ($query): void {
                $query->whereNull('sepa_at');
            })
            ->when($searchString, function ($query, $searchString) {
                $query->where(function ($nestedQuery) use ($searchString): void {
                    $nestedQuery
                        ->where('last_name', 'like', "%{$searchString}%")
                        ->orWhere('first_name', 'like', "%{$searchString}%")
                        ->orWhere('email', 'like', "%{$searchString}%")
                        ->orWhere('schoolclass', 'like', "%{$searchString}%");
                });
            })
            ->orderBy('last_name')
            ->orderBy('first_name')
            ->orderBy('email')
            ->paginate(config('schooltool.pagination'));

        $teacherEmails = $this->teacherEmailsBySchool($authUser->school_id, $users->getCollection()->pluck('email'));
        $parentEmails = $this->parentEmailsBySchool($authUser->school_id, $users->getCollection()->pluck('email'));

        $users->getCollection()->transform(function (User $user) use ($teacherEmails, $parentEmails): User {
            $normalizedEmail = mb_strtolower(trim((string) $user->email));
            $originKeys = [];

            if (isset($teacherEmails[$normalizedEmail])) {
                $originKeys[] = 'teacher_list';
            }

            if ((int) ($user->import116_id ?? 0) > 0) {
                $originKeys[] = 'import116_student';
            }

            if (isset($parentEmails[$normalizedEmail])) {
                $originKeys[] = 'import116_parent';
            }

            if ($originKeys === []) {
                $originKeys[] = 'external';
            }

            $user->setAttribute('origin_labels', array_map(
                fn (string $key): string => $this->originLabelForKey($key),
                $originKeys
            ));

            return $user;
        });

        return response()->json([
            'data' => RestaurantUserListResource::collection($users),
            'meta' => [
                ...(new PaginateResource($users))->toArray($request),
                'pending_confirmation_total' => $pendingConfirmationTotal,
                'only_pending_confirmation' => $onlyPendingConfirmation,
                'only_without_sepa' => $onlyWithoutSepa,
            ],
        ])->header('Cache-Control', 'private, no-store');
    }

    public function children(User $user): JsonResponse
    {
        if (! $authUser = $this->userHasRole(['admin', 'lunch_admin'])) {
            abort(403, 'Sie haben keine Berechtigung.');
        }

        $parent = $this->restaurantUsersQuery($authUser->school_id)->whereKey($user->id)->firstOrFail(['email']);
        $email = mb_strtolower(trim((string) $parent->email));
        $schoolyearId = SchoolTool::query()->where('school_id', $authUser->school_id)->value('active_schoolyear_id');
        $children = $email === '' ? collect() : Import116::query()
            ->where('school_id', $authUser->school_id)
            ->when($schoolyearId, fn (Builder $query) => $query->where('schoolyear_id', $schoolyearId))
            ->whereNotNull('exists_date')
            ->where(fn (Builder $query) => $query->where('mother_email', $email)->orWhere('father_email', $email))
            ->orderBy('last_name')
            ->orderBy('first_name')
            ->get(['first_name', 'last_name', 'class'])
            ->map(fn (Import116 $child): array => [
                'name' => trim(implode(' ', array_filter([$child->first_name, $child->last_name]))),
                'class' => $child->class,
            ])
            ->unique()
            ->values();

        return response()->json(['data' => $children])->header('Cache-Control', 'private, no-store');
    }

    private function restaurantUsersQuery(int $schoolId): Builder
    {
        return User::query()
            ->where('school_id', $schoolId)
            ->whereHas('roles', function (Builder $query): void {
                $query->whereIn('name', ['lunch_user', 'lunch_candidate']);
            });
    }

    private function restaurantCandidateUsersQuery(int $schoolId): Builder
    {
        return User::query()
            ->where('school_id', $schoolId)
            ->whereHas('roles', function (Builder $query): void {
                $query->where('name', 'lunch_candidate');
            });
    }

    private function completedSepaMandatesQuery(int $schoolId): Builder
    {
        return RestaurantSepaMandate::query()
            ->with(['user' => fn ($query) => $query->where('school_id', $schoolId)->with('roles')])
            ->where('school_id', $schoolId)
            ->whereIn('entry_point', ['login', 'register'])
            ->whereNotNull('completed_at')
            ->whereHas('user', function (Builder $userQuery) use ($schoolId): void {
                $userQuery
                    ->where('school_id', $schoolId)
                    ->whereNotNull('sepa_at')
                    ->whereHas('roles', function (Builder $roleQuery): void {
                        $roleQuery->where('name', 'lunch_user');
                    });
            });
    }

    public function updateSepa(RestaurantUserSepaUpdateRequest $request, User $user, ProfileSecurityConfirmation $security, UserService $accounts): JsonResponse
    {
        if (! $authUser = $this->userHasRole(['admin', 'lunch_admin'])) {
            abort(403, 'Sie haben keine Berechtigung.');
        }

        $hasSepa = (bool) $request->validated()['data']['has_sepa'];

        $targetUser = DB::transaction(function () use ($request, $authUser, $hasSepa, $user, $security, $accounts): User {
            $users = User::query()->where('school_id', $authUser->school_id)->whereIn('id', [$authUser->id, $user->id])
                ->orderBy('id')->lockForUpdate()->get()->keyBy('id');
            $actor = $users->get($authUser->id);
            $targetUser = $users->get($user->id);
            abort_unless($actor?->hasAnyRole(['admin', 'lunch_admin']), 403);
            abort_unless($targetUser?->hasRole('lunch_user'), 404);
            $security->assertConfirmed($request, $actor, ProfileSecurityConfirmation::SEPA_ACCOUNT_STATUS,
                $targetUser->id, consume: true, context: ['has_sepa' => $hasSepa]);
            $before = $targetUser->sepa_at !== null;

            $targetUser->sepa_at = $hasSepa ? ($targetUser->sepa_at ?? now()) : null;
            $targetUser->save();

            $removed = $hasSepa ? 0 : RestaurantSepaMandate::query()
                ->where('school_id', $actor->school_id)
                ->where('user_id', $targetUser->id)
                ->delete();
            if ($before !== $hasSepa || $removed > 0) {
                $accounts->recordSecurityEvent($actor, 'restaurant_sepa_status_changed', $targetUser->id,
                    ['has_sepa' => $before], ['has_sepa' => $hasSepa, 'removed_mandates' => $removed]);
            }

            return $targetUser;
        });

        return response()->json([
            'data' => new RestaurantUserListResource($targetUser->fresh()->load('roles')),
        ]);
    }

    public function sepaUsers(): JsonResponse
    {
        if (! $authUser = $this->userHasRole(['admin', 'lunch_admin'])) {
            abort(403, 'Sie haben keine Berechtigung.');
        }

        $page = max(1, (int) request()->integer('page', 1));
        $perPage = (int) config('schooltool.pagination');
        $mandates = $this->completedSepaMandatesPaginator($authUser->school_id, $page, $perPage);

        return response()->json([
            'data' => $mandates->getCollection()->map(function (RestaurantSepaMandate $mandate): array {
                return $this->sepaMandatePayload($mandate);
            })->all(),
            'meta' => (new PaginateResource($mandates))->toArray(request()),
        ]);
    }

    public function previewSepaMandate(
        Request $request,
        string $flowUuid,
        RestaurantSepaMandatePdfService $pdfService,
        ProfileSecurityConfirmation $profileSecurity,
    ): JsonResponse {
        $mandate = $this->confirmedSepaMandate($request, $flowUuid, $profileSecurity, 'preview');

        return response()->json([
            'preview' => $pdfService->previewHtml($mandate),
            'expires_in' => RestaurantSepaMandatePdfService::PREVIEW_SECONDS,
        ], headers: RestaurantSepaMandatePdfService::PRIVATE_HEADERS);
    }

    public function archiveSepaMandate(
        Request $request,
        string $flowUuid,
        RestaurantSepaArchive $archive,
        ProfileSecurityConfirmation $profileSecurity,
    ): JsonResponse {
        $mandate = $this->confirmedSepaMandate($request, $flowUuid, $profileSecurity, 'archive');

        return response()->json([
            ...$archive->create($mandate),
            'expires_in' => RestaurantSepaMandatePdfService::PREVIEW_SECONDS,
        ], headers: RestaurantSepaMandatePdfService::PRIVATE_HEADERS);
    }

    private function confirmedSepaMandate(
        Request $request,
        string $flowUuid,
        ProfileSecurityConfirmation $profileSecurity,
        string $operation,
    ): RestaurantSepaMandate {
        if (! $authUser = $this->userHasRole(['admin', 'lunch_admin'])) {
            abort(403, 'Sie haben keine Berechtigung.');
        }

        $mandate = $this->completedSepaMandatesQuery($authUser->school_id)
            ->where('flow_uuid', $flowUuid)
            ->firstOrFail();
        abort_unless($mandate->user, 404);

        Gate::authorize('viewSensitive', $mandate);
        $profileSecurity->assertConfirmed($request, $authUser, ProfileSecurityConfirmation::SEPA_EXPORT,
            consume: true, context: ['flow_uuid' => $mandate->flow_uuid, 'operation' => $operation]);

        return $mandate;
    }

    private function completedSepaMandatesPaginator(int $schoolId, int $page, int $perPage): LengthAwarePaginator
    {
        $mandates = $this->completedSepaMandatesQuery($schoolId)
            ->get()
            ->filter(fn (RestaurantSepaMandate $mandate): bool => $mandate->user !== null)
            ->unique('user_id')
            ->sort(function (RestaurantSepaMandate $left, RestaurantSepaMandate $right): int {
                $leftUser = $left->user;
                $rightUser = $right->user;

                $lastNameComparison = strcmp(
                    mb_strtolower(trim((string) ($leftUser?->last_name ?? ''))),
                    mb_strtolower(trim((string) ($rightUser?->last_name ?? '')))
                );

                if ($lastNameComparison !== 0) {
                    return $lastNameComparison;
                }

                $firstNameComparison = strcmp(
                    mb_strtolower(trim((string) ($leftUser?->first_name ?? ''))),
                    mb_strtolower(trim((string) ($rightUser?->first_name ?? '')))
                );

                if ($firstNameComparison !== 0) {
                    return $firstNameComparison;
                }

                return strcmp(
                    mb_strtolower(trim((string) ($leftUser?->email ?? ''))),
                    mb_strtolower(trim((string) ($rightUser?->email ?? '')))
                );
            })
            ->values();

        $items = $mandates->forPage($page, $perPage)->values();

        return new LengthAwarePaginator(
            $items,
            $mandates->count(),
            $perPage,
            $page,
            [
                'path' => request()->url(),
                'query' => request()->query(),
            ]
        );
    }

    private function sepaMandatePayload(RestaurantSepaMandate $mandate): array
    {
        $user = $mandate->user;
        $fullName = trim(implode(' ', array_filter([
            trim((string) $user?->first_name),
            trim((string) $user?->last_name),
        ])));

        return [
            'id' => (int) ($user?->id ?? 0),
            'name' => $fullName !== '' ? $fullName : trim((string) ($user?->email ?? '')),
            'email' => trim((string) ($user?->email ?? '')),
            'schoolclass' => $user?->schoolclass ? (string) $user->schoolclass : null,
            'flow_uuid' => $mandate->flow_uuid,
            'entry_point' => $mandate->entry_point,
            'entry_point_label' => $mandate->entry_point === 'register' ? 'Registrierung' : 'Login',
            'completed_at' => $mandate->completed_at?->format('d.m.Y H:i'),
        ];
    }

    public function confirm(User $user, RestaurantHomepageAuthService $restaurantHomepageAuthService): JsonResponse
    {
        if (! $authUser = $this->userHasRole(['admin', 'lunch_admin'])) {
            abort(403, 'Sie haben keine Berechtigung.');
        }

        $targetUser = User::query()
            ->whereKey($user->id)
            ->where('school_id', $authUser->school_id)
            ->whereHas('roles', function (Builder $query): void {
                $query->where('name', 'lunch_candidate');
            })
            ->with('roles')
            ->firstOrFail();

        if (! $targetUser->email_verified_at) {
            abort(422, 'Die E-Mail-Adresse muss zuerst bestätigt werden.');
        }

        abort_if($targetUser->isExplicitlyInactive(), 422, 'Dieses Benutzerkonto ist gesperrt.');

        if ($targetUser->roles->every(fn ($role) => $role->name === 'lunch_candidate')) {
            $targetUser->confirmed_at ??= now();
        }
        $targetUser->restaurant_confirmed_at = $targetUser->restaurant_confirmed_at ?? now();
        $targetUser->save();

        if ($targetUser->hasRole('lunch_candidate')) {
            $targetUser->removeRole('lunch_candidate');
        }

        if (! $targetUser->hasRole('lunch_user')) {
            $targetUser->assignRole('lunch_user');
        }

        $restaurantHomepageAuthService->sendRestaurantConfirmationEmail($targetUser);

        return response()->json([
            'data' => new RestaurantUserListResource($targetUser->fresh()->load('roles')),
        ]);
    }

    public function destroy(Request $request, User $user, ProfileSecurityConfirmation $security, UserService $accounts): Response
    {
        if (! $authUser = $this->userHasRole(['admin', 'lunch_admin'])) {
            abort(403, 'Sie haben keine Berechtigung.');
        }

        DB::transaction(function () use ($request, $authUser, $user, $security, $accounts): void {
            $users = User::query()->where('school_id', $authUser->school_id)->whereIn('id', [$authUser->id, $user->id])
                ->orderBy('id')->lockForUpdate()->get()->keyBy('id');
            $actor = $users->get($authUser->id);
            $target = $users->get($user->id);
            abort_unless($actor?->hasAnyRole(['admin', 'lunch_admin']), 403);
            abort_unless($target?->hasRole('lunch_candidate'), 404);
            abort_if($actor->is($target) || $target->hasRole('super_admin')
                || ($target->requiresAuthenticator() && ! $actor->hasRole('admin')), 403);

            $removeRoleOnly = $target->roles->count() > 1;
            $security->assertConfirmed($request, $actor, ProfileSecurityConfirmation::RESTAURANT_CANDIDATE_DELETE, $target->id,
                consume: true, context: ['action' => $removeRoleOnly ? 'remove-role' : 'delete-account']);

            if ($removeRoleOnly) {
                $before = $accounts->securityState($target);
                $target->removeRole('lunch_candidate');
                $accounts->finishAdministration($actor, $target, $before, emailChanged: false);

                return;
            }

            $accounts->recordDeletion($actor, $target);
            $target->syncRoles([]);
            $target->delete();
        });

        return response()->noContent();
    }

    /**
     * @param  Collection<int, string|null>  $emails
     * @return array<string, true>
     */
    private function teacherEmailsBySchool(int $schoolId, Collection $emails): array
    {
        $normalizedEmails = $this->normalizedEmails($emails);

        if ($normalizedEmails->isEmpty()) {
            return [];
        }

        return Teacher::query()
            ->where('school_id', $schoolId)
            ->whereIn('email', $normalizedEmails->all())
            ->get(['email'])
            ->map(fn (Teacher $teacher): string => mb_strtolower(trim((string) $teacher->email)))
            ->filter(fn (string $email): bool => $email !== '')
            ->unique()
            ->mapWithKeys(fn (string $email): array => [$email => true])
            ->all();
    }

    /**
     * @param  Collection<int, string|null>  $emails
     * @return array<string, true>
     */
    private function parentEmailsBySchool(int $schoolId, Collection $emails): array
    {
        $normalizedEmails = $this->normalizedEmails($emails);

        if ($normalizedEmails->isEmpty()) {
            return [];
        }

        return Import116::query()
            ->where('school_id', $schoolId)
            ->where(function ($query) use ($normalizedEmails): void {
                $query->whereIn('mother_email', $normalizedEmails->all())
                    ->orWhereIn('father_email', $normalizedEmails->all());
            })
            ->get(['mother_email', 'father_email'])
            ->flatMap(function (Import116 $import): array {
                return [
                    mb_strtolower(trim((string) $import->mother_email)),
                    mb_strtolower(trim((string) $import->father_email)),
                ];
            })
            ->filter(fn (string $email): bool => $email !== '')
            ->unique()
            ->mapWithKeys(fn (string $email): array => [$email => true])
            ->all();
    }

    /**
     * @param  Collection<int, string|null>  $emails
     * @return Collection<int, string>
     */
    private function normalizedEmails(Collection $emails): Collection
    {
        return $emails
            ->filter(fn (?string $email): bool => filled($email))
            ->map(fn (string $email): string => mb_strtolower(trim($email)))
            ->filter(fn (string $email): bool => $email !== '')
            ->unique()
            ->values();
    }

    private function originLabelForKey(string $originKey): string
    {
        return match ($originKey) {
            'teacher_list' => 'Lehrerliste',
            'import116_student' => 'Import116',
            'import116_parent' => 'Eltern',
            default => 'Extern',
        };
    }
}
