<?php

namespace App\Http\Controllers\Admin\StudentsTimetables;

use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\StudentsTimetables\AdminUserIndexRequest;
use App\Http\Requests\Admin\StudentsTimetables\StoreTeacherRosterEntryRequest;
use App\Http\Requests\Admin\StudentsTimetables\UpdateTeacherRosterEntryRequest;
use App\Http\Resources\Admin\PaginateResource;
use App\Models\Role;
use App\Models\School;
use App\Models\Teacher;
use App\Models\TeachingCourse;
use App\Models\User;
use App\Models\UserGroupMember;
use App\Services\ProfileSecurityConfirmation;
use App\Services\TeacherBulkActionPreview;
use App\Services\TeacherListService;
use App\Services\UserService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class TeacherAccountController extends Controller
{
    private const MANAGER_ROLES = ['super_admin', 'admin', 'studentstimetables_admin'];

    private const TIMETABLE_ROLES = ['studentstimetables_admin', 'studentstimetables_moderator'];

    private const ROSTER_ROLES = ['teacher', ...self::TIMETABLE_ROLES];

    public function index(AdminUserIndexRequest $request): JsonResponse
    {
        $authUser = $this->authorizedUser();
        $validated = $request->validated();
        $searchString = $validated['search_string'] ?? null;
        $page = max(1, (int) ($validated['page'] ?? 1));
        $perPage = (int) config('schooltool.pagination');

        $teachers = Teacher::query()
            ->select(['id', 'school_id', 'short', 'last_name', 'first_name', 'email', 'is_active'])
            ->where('school_id', $authUser->school_id)
            ->whereNotExists(function ($query): void {
                $query->selectRaw('1')
                    ->from((new User)->getTable())
                    ->whereColumn('users.school_id', 'teachers.school_id')
                    ->whereRaw('LOWER(TRIM(users.email)) = LOWER(TRIM(teachers.email))');
            })
            ->when($searchString, function ($query, string $searchString): void {
                $this->applySearch($query, $searchString);
            })
            ->get()
            ->map(fn (Teacher $teacher): array => $this->teacherListItem($teacher));

        $users = $this->rosterUsersQuery($authUser)
            ->select(['id', 'school_id', 'short', 'last_name', 'first_name', 'email', 'is_active'])
            ->with('roles:id,name,is_admin')
            ->when($searchString, function ($query, string $searchString): void {
                $this->applySearch($query, $searchString);
            })
            ->get()
            ->map(fn (User $user): array => $this->userListItem($user, $authUser));

        $items = $teachers
            ->concat($users)
            ->sortBy(
                fn (array $item): string => mb_strtolower("{$item['last_name']}|{$item['first_name']}|{$item['short']}"),
                SORT_NATURAL,
            )
            ->values();

        $paginator = new LengthAwarePaginator(
            $items->forPage($page, $perPage)->values(),
            $items->count(),
            $perPage,
            $page,
            [
                'path' => $request->url(),
                'query' => $request->query(),
            ],
        );

        return response()->json([
            'data' => $paginator->items(),
            'meta' => new PaginateResource($paginator),
        ]);
    }

    public function store(StoreTeacherRosterEntryRequest $request): JsonResponse
    {
        $authUser = $this->authorizedUser();
        $validated = $request->validated();
        $this->assertTeacherEmailAvailable($authUser->school_id, $validated['email']);

        $teacher = Teacher::query()->create([
            'school_id' => $authUser->school_id,
            'short' => $validated['short'] ?? '',
            'last_name' => $validated['last_name'],
            'first_name' => $validated['first_name'] ?? null,
            'email' => $validated['email'],
            'is_active' => true,
        ]);

        return response()->json($this->teacherListItem($teacher), 201);
    }

    public function previewActiveState(Request $request): JsonResponse
    {
        $actor = $this->authorizedUser();
        $isActive = (bool) $request->validate(['is_active' => ['required', 'boolean']])['is_active'];
        $preview = DB::transaction(fn (): array => $this->activeStatePlan($actor, $isActive));

        return response()->json(['data' => [
            'is_active' => $isActive,
            'preview' => $preview['preview'],
            'registered_users' => $preview['users']->count(),
            'imported_teachers' => $preview['teachers']->count(),
        ]])->header('Cache-Control', 'private, no-store');
    }

    public function setActiveState(Request $request, ProfileSecurityConfirmation $security, UserService $accounts): JsonResponse
    {
        $authUser = $this->authorizedUser();
        $validated = $request->validate([
            'is_active' => ['required', 'boolean'],
            'preview' => ['required', 'string', 'regex:/\A[0-9a-f]{64}\z/'],
        ]);
        $isActive = (bool) $validated['is_active'];

        $updatedCounts = DB::transaction(function () use ($authUser, $isActive, $request, $security, $accounts, $validated): array {
            $plan = $this->activeStatePlan($authUser, $isActive);
            TeacherBulkActionPreview::assertMatches($plan['preview'], $validated['preview']);
            $security->assertConfirmed($request, $authUser, ProfileSecurityConfirmation::TIMETABLE_ACCOUNT_CHANGE,
                consume: true, context: ['action' => 'status', 'active' => $isActive, 'preview' => $plan['preview']]);

            foreach ($plan['users'] as $user) {
                $before = $accounts->securityState($user) + ['listed' => (bool) $user->students_timetables_teacher_listed];
                $user->forceFill([
                    'is_active' => $isActive,
                    'students_timetables_teacher_listed' => true,
                ])->save();
                $accounts->recordAdministration($authUser, $user, $before, $accounts->securityState($user) + ['listed' => true]);
            }

            foreach ($plan['teachers'] as $teacher) {
                $before = ['is_active' => $teacher->is_active];
                $teacher->update(['is_active' => $isActive]);
                $accounts->recordSecurityEvent($authUser, 'imported_teacher_status_changed', $teacher->id,
                    $before, ['is_active' => $isActive]);
            }

            return [
                'imported_teachers' => $plan['teachers']->count(),
                'registered_users' => $plan['users']->count(),
            ];
        });

        return response()->json([
            'message' => $isActive
                ? 'Alle Lehrkräfte wurden aktiviert.'
                : 'Alle deaktivierbaren Lehrkräfte wurden deaktiviert.',
            'data' => [
                'is_active' => $isActive,
                ...$updatedCounts,
            ],
        ]);
    }

    private function activeStatePlan(User $actor, bool $isActive): array
    {
        $this->lockSchool($actor->school_id);
        $teachers = Teacher::query()->where('school_id', $actor->school_id)->orderBy('id')->lockForUpdate()->get();
        $users = $this->rosterUsersQuery($actor);
        if (! $isActive) {
            $users->whereKeyNot($actor->id)->whereDoesntHave('roles', function (Builder $query): void {
                $query->whereIn('name', ['admin', 'super_admin']);
            });
        }
        $users = $users->with('roles')->orderBy('id')->lockForUpdate()->get();

        $preview = TeacherBulkActionPreview::fingerprint($actor, 'timetable-active-state', [
            'is_active' => $isActive,
            'teachers' => $teachers->map(fn (Teacher $teacher): array => [$teacher->id, $teacher->email, $teacher->is_active])->all(),
            'users' => $users->map(fn (User $user): array => [
                $user->id, $user->email, $user->is_active, $user->students_timetables_teacher_listed,
                $user->roles->pluck('name')->sort()->values()->all(),
            ])->all(),
        ]);

        return [
            'preview' => $preview,
            'users' => $users->filter(fn (User $user): bool => $user->is_active === null
                || (bool) $user->is_active !== $isActive || ! $user->students_timetables_teacher_listed),
            'teachers' => $teachers->filter(fn (Teacher $teacher): bool => $teacher->is_active !== $isActive),
        ];
    }

    public function activate(Request $request, Teacher $teacher, ProfileSecurityConfirmation $security, UserService $accounts): JsonResponse
    {
        $authUser = $this->authorizedUser();
        $this->assertSameSchool($authUser, $teacher->school_id);

        $user = DB::transaction(function () use ($request, $authUser, $teacher, $security, $accounts): User {
            $lockedTeacher = Teacher::query()
                ->whereKey($teacher->id)
                ->lockForUpdate()
                ->firstOrFail();
            $this->assertSameSchool($authUser, $lockedTeacher->school_id);
            $email = mb_strtolower(trim($lockedTeacher->email));
            $security->assertConfirmed($request, $authUser, ProfileSecurityConfirmation::TIMETABLE_ACCOUNT_CHANGE,
                $lockedTeacher->id, consume: true, context: ['action' => 'activate', 'email' => $email]);

            $user = User::query()
                ->where('school_id', $authUser->school_id)
                ->whereRaw('LOWER(TRIM(email)) = ?', [$email])
                ->lockForUpdate()
                ->first();

            $before = $user ? $accounts->securityState($user) : null;
            if (! $user) {
                $user = User::create([
                    'school_id' => $authUser->school_id,
                    'short' => $lockedTeacher->short ?: null,
                    'last_name' => $lockedTeacher->last_name,
                    'first_name' => $lockedTeacher->first_name,
                    'email' => $email,
                    'password' => null,
                ]);
                $user->confirmed_at = now();
            }

            $user->is_active = true;
            $user->students_timetables_teacher_listed = true;
            $user->save();

            Role::firstOrCreate(['name' => 'teacher', 'guard_name' => 'web']);
            $user->assignRole('teacher');
            if ($before === null) {
                $accounts->recordAdministration($authUser, $user, ['created' => false]);
            } elseif ($before !== $accounts->securityState($user)) {
                $accounts->finishAdministration($authUser, $user, $before, emailChanged: false);
            }
            $lockedTeacher->delete();

            return $user->fresh()->load('roles');
        }, attempts: 3);

        return response()->json($this->userListItem($user, $authUser));
    }

    public function toggleActive(Request $request, User $teacherUser, ProfileSecurityConfirmation $security, UserService $accounts): JsonResponse
    {
        $authUser = $this->authorizedUser();
        $this->assertManageableRosterUser($authUser, $teacherUser);

        DB::transaction(function () use ($request, $teacherUser, $authUser, $security, $accounts): void {
            $teacherUser = User::query()->lockForUpdate()->findOrFail($teacherUser->id);
            $this->assertManageableRosterUser($authUser, $teacherUser);
            $newState = ! (bool) $teacherUser->is_active;
            if (! $newState && ($teacherUser->is($authUser) || $teacherUser->hasAnyRole(['admin', 'super_admin']))) {
                abort(403, 'Dieses Konto kann hier nicht deaktiviert werden.');
            }

            $before = $accounts->securityState($teacherUser);
            $addsTeacherRole = ! in_array('teacher', $before['roles'], true);
            if ($addsTeacherRole) {
                $security->assertConfirmed($request, $authUser, ProfileSecurityConfirmation::TIMETABLE_ACCOUNT_CHANGE,
                    $teacherUser->id, consume: true, context: ['action' => 'activate-existing']);
            }

            $teacherUser->is_active = $newState;
            $teacherUser->students_timetables_teacher_listed = true;
            $teacherUser->save();
            if ($addsTeacherRole) {
                Role::firstOrCreate(['name' => 'teacher', 'guard_name' => 'web']);
                $teacherUser->assignRole('teacher');
                $accounts->finishAdministration($authUser, $teacherUser, $before, emailChanged: false);
            }
        }, attempts: 3);

        return response()->json($this->userListItem($teacherUser->fresh()->load('roles'), $authUser));
    }

    public function toggleTeacherRole(User $teacherUser): JsonResponse
    {
        $authUser = $this->authorizedUser();
        $this->assertManageableRosterUser($authUser, $teacherUser);

        abort(409, 'Die Lehrerrolle ist für Einträge der Lehrerliste verpflichtend.');
    }

    public function setRole(Request $request, User $teacherUser, ProfileSecurityConfirmation $security, UserService $accounts): JsonResponse
    {
        $authUser = $this->authorizedUser();
        $this->assertManageableRosterUser($authUser, $teacherUser);

        if ($teacherUser->is($authUser)) {
            abort(403, 'Die eigene TT-Rolle kann hier nicht geändert werden.');
        }

        if (! $teacherUser->is_active) {
            abort(409, 'Die Rolle kann nur einem aktiven Konto zugewiesen werden.');
        }

        $validated = $request->validate([
            'role' => ['nullable', 'string', Rule::in(self::TIMETABLE_ROLES)],
        ]);
        $roleName = $validated['role'] ?? null;

        DB::transaction(function () use ($request, $roleName, $teacherUser, $authUser, $security, $accounts): void {
            $teacherUser = User::query()->lockForUpdate()->findOrFail($teacherUser->id);
            $this->assertManageableRosterUser($authUser, $teacherUser);
            abort_unless($teacherUser->is_active, 409);
            if ($teacherUser->hasRole('super_admin')) {
                Gate::forUser($authUser)->authorize('update', $teacherUser);
            }
            $security->assertConfirmed($request, $authUser, ProfileSecurityConfirmation::TIMETABLE_ACCOUNT_CHANGE,
                $teacherUser->id, consume: true, context: ['action' => 'role', 'role' => $roleName]);
            $before = $accounts->securityState($teacherUser);
            Role::firstOrCreate(['name' => 'teacher', 'guard_name' => 'web']);
            $teacherUser->assignRole('teacher');

            foreach (self::TIMETABLE_ROLES as $timetableRole) {
                Role::firstOrCreate(['name' => $timetableRole, 'guard_name' => 'web']);

                if ($timetableRole !== $roleName && $teacherUser->hasRole($timetableRole)) {
                    $teacherUser->removeRole($timetableRole);
                }
            }

            if ($roleName !== null) {
                $teacherUser->assignRole($roleName);
            }

            $teacherUser->students_timetables_teacher_listed = true;
            $teacherUser->save();
            if ($before !== $accounts->securityState($teacherUser)) {
                $accounts->finishAdministration($authUser, $teacherUser, $before, emailChanged: false);
            }
        }, attempts: 3);

        return response()->json($this->userListItem($teacherUser->fresh()->load('roles'), $authUser));
    }

    public function update(
        UpdateTeacherRosterEntryRequest $request,
        Teacher $teacher,
    ): JsonResponse {
        $authUser = $this->authorizedUser();
        $this->assertSameSchool($authUser, $teacher->school_id);
        $validated = $request->validated();
        $this->assertTeacherEmailAvailable($authUser->school_id, $validated['email'], teacherToIgnore: $teacher);

        $teacher->update([
            'short' => $validated['short'] ?? '',
            'last_name' => $validated['last_name'],
            'first_name' => $validated['first_name'] ?? null,
            'email' => $validated['email'],
        ]);

        return response()->json($this->teacherListItem($teacher->fresh()));
    }

    public function updateUser(
        UpdateTeacherRosterEntryRequest $request,
        User $teacherUser,
        ProfileSecurityConfirmation $security,
        UserService $accounts,
    ): JsonResponse {
        $authUser = $this->authorizedUser();
        $this->assertManageableRosterUser($authUser, $teacherUser);
        $validated = $request->validated();

        DB::transaction(function () use ($request, $authUser, $teacherUser, $validated, $security, $accounts): void {
            $users = User::query()->whereKey([$authUser->id, $teacherUser->id])->orderBy('id')->lockForUpdate()->get()->keyBy('id');
            $authUser = $users->get($authUser->id) ?? abort(403);
            $teacherUser = $users->get($teacherUser->id) ?? abort(404);
            abort_unless($authUser->hasAnyRole(self::MANAGER_ROLES), 403);
            $this->assertManageableRosterUser($authUser, $teacherUser);
            $previousEmail = mb_strtolower(trim($teacherUser->email));
            $gate = Gate::forUser($authUser);
            if ($teacherUser->hasRole('super_admin')) {
                $gate->authorize('update', $teacherUser);
            }
            $emailChanged = $previousEmail !== $validated['email'];
            if ($emailChanged) {
                $gate->authorize('updateTimetableLoginEmail', $teacherUser);
                $this->assertTeacherEmailAvailable($authUser->school_id, $validated['email'],
                    userToIgnore: $teacherUser, teacherEmailToIgnore: $previousEmail);
            }
            $before = $accounts->securityState($teacherUser);
            if ($emailChanged || ! in_array('teacher', $before['roles'], true)) {
                $security->assertConfirmed($request, $authUser, ProfileSecurityConfirmation::TIMETABLE_ACCOUNT_CHANGE,
                    $teacherUser->id, consume: true, context: ['action' => 'email', 'email' => $validated['email']]);
            }
            Teacher::query()
                ->where('school_id', $authUser->school_id)
                ->whereRaw('LOWER(TRIM(email)) = ?', [$previousEmail])
                ->update([
                    'short' => $validated['short'] ?? '',
                    'last_name' => $validated['last_name'],
                    'first_name' => $validated['first_name'] ?? null,
                    ...($emailChanged ? ['email' => $validated['email']] : []),
                ]);

            $teacherUser->update([
                'short' => $validated['short'] ?? null,
                'last_name' => $validated['last_name'],
                'first_name' => $validated['first_name'] ?? null,
                ...($emailChanged ? ['email' => $validated['email']] : []),
            ]);
            $teacherUser->students_timetables_teacher_listed = true;
            $teacherUser->save();

            Role::firstOrCreate(['name' => 'teacher', 'guard_name' => 'web']);
            $teacherUser->assignRole('teacher');
            if ($before !== $accounts->securityState($teacherUser)) {
                $accounts->finishAdministration($authUser, $teacherUser, $before, $emailChanged);
            }
        }, attempts: 3);

        return response()->json($this->userListItem($teacherUser->fresh()->load('roles'), $authUser));
    }

    public function previewImportedTeacherRemoval(Teacher $teacher, TeacherListService $teachers): JsonResponse
    {
        $authUser = $this->authorizedUser();
        $this->assertSameSchool($authUser, $teacher->school_id);

        return response()->json(['data' => $teachers->previewDeletion($authUser, [$teacher->id])])
            ->header('Cache-Control', 'private, no-store');
    }

    public function destroy(Request $request, Teacher $teacher, TeacherListService $teachers): JsonResponse
    {
        $authUser = $this->authorizedUser();
        $this->assertSameSchool($authUser, $teacher->school_id);
        $preview = $request->validate(['preview' => ['required', 'regex:/\A[a-f0-9]{64}\z/']])['preview'];
        $teachers->deleteTeachers($request, $authUser, [$teacher->id], $preview, timetable: true);

        return response()->json([
            'message' => 'Die Lehrkraft wurde aus der Lehrerliste entfernt.',
        ]);
    }

    public function destroyUser(Request $request, User $teacherUser, ProfileSecurityConfirmation $security, UserService $accounts): JsonResponse
    {
        $authUser = $this->authorizedUser();
        $this->assertManageableRosterUser($authUser, $teacherUser);

        if ($teacherUser->is($authUser)) {
            abort(403, 'Sie können sich nicht selbst aus der Lehrerliste entfernen.');
        }

        DB::transaction(function () use ($request, $authUser, $teacherUser, $security, $accounts): void {
            $this->lockSchool($authUser->school_id);

            $lockedUser = User::query()
                ->whereKey($teacherUser->id)
                ->with('roles')
                ->lockForUpdate()
                ->firstOrFail();
            $this->assertManageableRosterUser($authUser, $lockedUser);

            if ($lockedUser->is($authUser)) {
                abort(403, 'Sie können sich nicht selbst aus der Lehrerliste entfernen.');
            }

            $matchingTeachers = Teacher::query()
                ->where('school_id', $authUser->school_id)
                ->whereRaw('LOWER(TRIM(email)) = ?', [mb_strtolower(trim($lockedUser->email))])
                ->lockForUpdate()
                ->get();
            $teacherIds = $matchingTeachers->pluck('id')->map(fn ($id): int => (int) $id)->all();

            $courseDependencyCount = TeachingCourse::query()
                ->where('school_id', $authUser->school_id)
                ->where('user_id', $lockedUser->id)
                ->lockForUpdate()
                ->pluck('id')
                ->count();

            $this->assertNoTeacherDependencies(
                $this->teacherGroupDependencyCount($authUser->school_id, $teacherIds),
                $courseDependencyCount,
            );
            $before = $accounts->securityState($lockedUser);
            if ($lockedUser->hasRole('super_admin')) {
                Gate::forUser($authUser)->authorize('update', $lockedUser);
            }
            $security->assertConfirmed($request, $authUser, ProfileSecurityConfirmation::TIMETABLE_ACCOUNT_CHANGE,
                $lockedUser->id, consume: true, context: ['action' => 'remove']);

            foreach ($matchingTeachers as $teacher) {
                $accounts->recordSecurityEvent($authUser, 'imported_teacher_deleted', $teacher->id,
                    $teacher->only(['short', 'last_name', 'first_name', 'email', 'is_active']), ['deleted' => true]);
                $teacher->delete();
            }

            $wasListed = (bool) $lockedUser->students_timetables_teacher_listed;
            $lockedUser->students_timetables_teacher_listed = false;
            $lockedUser->save();
            if ($wasListed) {
                $accounts->recordSecurityEvent($authUser, 'timetable_roster_member_removed', $lockedUser->id,
                    ['listed' => true], ['listed' => false]);
            }

            foreach (self::ROSTER_ROLES as $roleName) {
                if ($lockedUser->hasRole($roleName)) {
                    $lockedUser->removeRole($roleName);
                }
            }
            if ($before !== $accounts->securityState($lockedUser)) {
                $accounts->finishAdministration($authUser, $lockedUser, $before, emailChanged: false);
            }
        }, attempts: 3);

        return response()->json([
            'message' => 'Die Lehrkraft wurde aus der Lehrerliste entfernt. Das Benutzerkonto bleibt erhalten.',
        ]);
    }

    private function authorizedUser(): User
    {
        if (! $authUser = $this->userHasRole(self::MANAGER_ROLES)) {
            abort(403, 'Sie haben keine Berechtigung');
        }

        return $authUser;
    }

    private function assertManageableRosterUser(User $authUser, User $teacherUser): void
    {
        $this->assertSameSchool($authUser, $teacherUser->school_id);

        $matchesImportedTeacher = Teacher::query()
            ->where('school_id', $authUser->school_id)
            ->whereRaw('LOWER(TRIM(email)) = ?', [mb_strtolower(trim($teacherUser->email))])
            ->exists();

        if (! $teacherUser->students_timetables_teacher_listed
            && ! $teacherUser->hasAnyRole(self::ROSTER_ROLES)
            && ! $matchesImportedTeacher) {
            abort(403, 'Dieses Konto gehört nicht zur Lehrerliste.');
        }
    }

    private function rosterUsersQuery(User $authUser): Builder
    {
        return User::query()
            ->where('school_id', $authUser->school_id)
            ->where(function (Builder $query): void {
                $query->where('students_timetables_teacher_listed', true)
                    ->orWhereHas('roles', function (Builder $query): void {
                        $query->whereIn('name', self::ROSTER_ROLES);
                    })
                    ->orWhereExists(function ($query): void {
                        $query->selectRaw('1')
                            ->from((new Teacher)->getTable())
                            ->whereColumn('teachers.school_id', 'users.school_id')
                            ->whereRaw('LOWER(TRIM(teachers.email)) = LOWER(TRIM(users.email))');
                    });
            });
    }

    private function assertSameSchool(User $authUser, int $schoolId): void
    {
        if ($authUser->school_id !== $schoolId) {
            abort(403, 'Diese Änderung kann nicht durchgeführt werden.');
        }
    }

    private function lockSchool(int $schoolId): void
    {
        School::query()
            ->whereKey($schoolId)
            ->lockForUpdate()
            ->firstOrFail();
    }

    /** @param array<int, int> $teacherIds */
    private function teacherGroupDependencyCount(int $schoolId, array $teacherIds): int
    {
        if ($teacherIds === []) {
            return 0;
        }

        $memberReferences = array_map(
            fn (int $teacherId): string => 'teacher_list.teacher:'.$teacherId,
            $teacherIds,
        );

        return UserGroupMember::query()
            ->where('member_provider', UserGroupMember::PROVIDER_TEACHER_LIST_TEACHER)
            ->whereIn('member_ref', $memberReferences)
            ->whereHas('group', fn (Builder $query): Builder => $query->where('school_id', $schoolId))
            ->lockForUpdate()
            ->pluck('id')
            ->count();
    }

    private function assertNoTeacherDependencies(int $groupCount, int $courseCount = 0): void
    {
        if ($groupCount === 0 && $courseCount === 0) {
            return;
        }

        $dependencies = [];

        if ($groupCount > 0) {
            $dependencies[] = $groupCount === 1
                ? '1 Gruppenmitgliedschaft'
                : "{$groupCount} Gruppenmitgliedschaften";
        }

        if ($courseCount > 0) {
            $dependencies[] = $courseCount === 1
                ? '1 Unterrichtskurs'
                : "{$courseCount} Unterrichtskurse";
        }

        abort(
            409,
            'Die Lehrkraft kann nicht entfernt werden. Abhängigkeiten: '.implode(' und ', $dependencies).'.',
        );
    }

    private function assertTeacherEmailAvailable(
        int $schoolId,
        string $email,
        ?Teacher $teacherToIgnore = null,
        ?User $userToIgnore = null,
        ?string $teacherEmailToIgnore = null,
    ): void {
        $normalizedEmail = mb_strtolower(trim($email));

        $teacherExists = Teacher::query()
            ->where('school_id', $schoolId)
            ->when($teacherToIgnore, fn (Builder $query, Teacher $teacher): Builder => $query->whereKeyNot($teacher->id))
            ->when($teacherEmailToIgnore, function (Builder $query, string $emailToIgnore): void {
                $query->whereRaw('LOWER(TRIM(email)) <> ?', [mb_strtolower(trim($emailToIgnore))]);
            })
            ->whereRaw('LOWER(TRIM(email)) = ?', [$normalizedEmail])
            ->exists();

        $userExists = User::query()
            ->where('school_id', $schoolId)
            ->when($userToIgnore, fn (Builder $query, User $user): Builder => $query->whereKeyNot($user->id))
            ->whereRaw('LOWER(TRIM(email)) = ?', [$normalizedEmail])
            ->exists();

        if ($teacherExists || $userExists) {
            throw ValidationException::withMessages([
                'email' => ['Diese E-Mail-Adresse wird bereits verwendet.'],
            ]);
        }
    }

    private function applySearch(Builder $query, string $searchString): void
    {
        $query->where(function ($query) use ($searchString): void {
            $query->where('short', 'like', "%{$searchString}%")
                ->orWhere('last_name', 'like', "%{$searchString}%")
                ->orWhere('first_name', 'like', "%{$searchString}%")
                ->orWhere('email', 'like', "%{$searchString}%");
        });
    }

    /** @return array<string, mixed> */
    private function teacherListItem(Teacher $teacher): array
    {
        return [
            'id' => "teacher-{$teacher->id}",
            'teacher_id' => $teacher->id,
            'user_id' => null,
            'short' => $teacher->short,
            'last_name' => $teacher->last_name,
            'first_name' => $teacher->first_name,
            'email' => $teacher->email,
            'can_change_login_email' => true,
            'is_active' => (bool) $teacher->is_active,
            'can_toggle_active' => false,
            'can_manage_timetable_role' => true,
            'can_remove' => true,
            'roles' => ['teacher'],
        ];
    }

    /** @return array<string, mixed> */
    private function userListItem(User $user, User $authUser): array
    {
        $roles = $user->roles->sortBy('name')->pluck('name')->values();

        return [
            'id' => "user-{$user->id}",
            'teacher_id' => null,
            'user_id' => $user->id,
            'short' => $user->short,
            'last_name' => $user->last_name,
            'first_name' => $user->first_name,
            'email' => $user->email,
            'can_change_login_email' => Gate::forUser($authUser)->allows('updateTimetableLoginEmail', $user),
            'is_active' => (bool) $user->is_active,
            'can_toggle_active' => ! $user->is($authUser)
                && (! $user->is_active || $roles->intersect(['admin', 'super_admin'])->isEmpty()),
            'can_manage_timetable_role' => ! $user->is($authUser),
            'can_remove' => ! $user->is($authUser),
            'roles' => $roles,
        ];
    }
}
