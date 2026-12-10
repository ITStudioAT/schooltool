<?php

namespace App\Http\Controllers\Admin;

use App\Actions\Fortify\ResetUserPassword;
use App\Enums\AdminEmailCodePurpose;
use App\Enums\TwoFaResult;
use App\Enums\VerificationResult;
use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\ConfirmRequest;
use App\Http\Requests\Admin\EmailVerificationRequest;
use App\Http\Requests\Admin\IndexUserRequest;
use App\Http\Requests\Admin\Save2FaRequest;
use App\Http\Requests\Admin\Save2FaWithCodeRequest;
use App\Http\Requests\Admin\SavePasswordRequest;
use App\Http\Requests\Admin\SavePasswordWithCodeRequest;
use App\Http\Requests\Admin\SaveUserRolesRequest;
use App\Http\Requests\Admin\SendVerificationEmailInitializedFromUserRequest;
use App\Http\Requests\Admin\SendVerificationMailRequest;
use App\Http\Requests\Admin\StoreUserRequest;
use App\Http\Requests\Admin\UpdateProfileRequest;
use App\Http\Requests\Admin\UpdateUserRequest;
use App\Http\Requests\Admin\UpdateUserWithCodeRequest;
use App\Http\Requests\Admin\UserDeleteUsersRequest;
use App\Http\Requests\Admin\UserIndexRequest;
use App\Http\Requests\Admin\UserStoreUserRequest;
use App\Http\Requests\Admin\UserUpdateUserRequest;
use App\Http\Resources\Admin\PaginateResource;
use App\Http\Resources\Admin\UserListResource;
use App\Http\Resources\Admin\UserResource;
use App\Models\PersonalTeachingBackup;
use App\Models\TeachingBackup;
use App\Models\User;
use App\Services\AdminEmailCodes;
use App\Services\AdminService;
use App\Services\ProfileSecurityConfirmation;
use App\Services\SpecialistAdminSetup;
use App\Services\UserService;
use App\Support\TeachingBackupRestoreSelection;
use App\Traits\PaginationTrait;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Validator;

class UserController extends Controller
{
    use PaginationTrait;

    public function __construct(private readonly ProfileSecurityConfirmation $profileSecurity) {}

    public function confirmProfileSecurity(Request $request): JsonResponse
    {
        $user = $request->user();
        abort_unless($user instanceof User
            && ($request->input('purpose') === ProfileSecurityConfirmation::TWO_FACTOR || $user->hasAdminShellAccess()),
            403, 'Sie haben keine Berechtigung.');
        if ($request->input('purpose') === ProfileSecurityConfirmation::SEPA_EXPORT) {
            abort_unless($user->hasAnyRole(['admin', 'lunch_admin']), 403);
        }
        if ($request->input('purpose') === ProfileSecurityConfirmation::TEACHING_BACKUP_EXPORT) {
            abort_unless($user->hasAnyRole(['admin', 'teaching_admin']), 403);
        }
        if ($request->input('purpose') === ProfileSecurityConfirmation::SPECIALIST_ADMIN_INVITATION) {
            abort_unless($user->hasAnyRole(['admin', 'super_admin']), 403);
        }
        if ($request->input('purpose') === ProfileSecurityConfirmation::USER_ADMINISTRATION) {
            abort_unless($user->hasAnyRole(['admin', 'super_admin']), 403);
        }
        $context = null;
        $purpose = $request->input('purpose');
        if (in_array($purpose, [ProfileSecurityConfirmation::ADMIN_ACCOUNT_DELETE, ProfileSecurityConfirmation::ADMIN_ACCOUNT_STATUS], true)) {
            abort_unless($user->hasAnyRole(['admin', 'super_admin']), 403);
            $input = $request->validate([
                'context' => ['required', 'array:ids,active'],
                'context.ids' => ['required', 'array', 'list', 'min:1'],
                'context.ids.*' => ['integer', 'min:1'],
                'context.active' => ['nullable', 'boolean'],
            ])['context'];
            $context = UserService::accountSelection($input['ids']);
            if ($purpose === ProfileSecurityConfirmation::ADMIN_ACCOUNT_STATUS) {
                $context['active'] = isset($input['active']) ? (bool) $input['active'] : null;
            }
        }
        if ($purpose === ProfileSecurityConfirmation::TIMETABLE_ACCOUNT_CHANGE) {
            abort_unless($user->hasAnyRole(['admin', 'super_admin', 'studentstimetables_admin']), 403);
            $input = $request->validate([
                'target_id' => ['required_unless:context.action,create', 'nullable', 'integer', 'min:1'],
                'context' => ['required', 'array:action,email,role'],
                'context.action' => ['required', 'in:create,email,role,activate,activate-existing,remove'],
                'context.email' => ['required_if:context.action,create,email,activate', 'nullable', 'email', 'max:255'],
                'context.role' => ['required_if:context.action,create', 'nullable', 'in:studentstimetables_admin,studentstimetables_moderator'],
            ])['context'];
            $context = match ($input['action']) {
                'create' => ['action' => 'create', 'email' => $input['email'], 'role' => $input['role']],
                'email', 'activate' => ['action' => $input['action'], 'email' => $input['email']],
                'role' => ['action' => 'role', 'role' => $input['role'] ?? null],
                'activate-existing', 'remove' => ['action' => $input['action']],
            };
        }
        if (in_array($request->input('purpose'), [
            ProfileSecurityConfirmation::TEACHING_BACKUP_DELETE,
            ProfileSecurityConfirmation::TEACHING_BACKUP_RESTORE,
            ProfileSecurityConfirmation::TEACHING_BACKUP_PARTIAL_RESTORE,
            ProfileSecurityConfirmation::TEACHING_BACKUP_PORTAL_RECOVERY,
        ], true)) {
            $target = $request->validate(['target_id' => ['required', 'integer', 'min:1']])['target_id'];
            $backup = TeachingBackup::findOrFail($target);
            $ability = $request->input('purpose') === ProfileSecurityConfirmation::TEACHING_BACKUP_DELETE ? 'delete' : 'restore';
            Gate::forUser($user)->authorize($ability, $backup);

            if ($request->input('purpose') === ProfileSecurityConfirmation::TEACHING_BACKUP_PARTIAL_RESTORE) {
                $context = TeachingBackupRestoreSelection::validated($request, confirmation: true);
            }
            if ($request->input('purpose') === ProfileSecurityConfirmation::TEACHING_BACKUP_PORTAL_RECOVERY) {
                $request->validate(['context' => ['required', 'array:confirm_missing_only'], 'context.confirm_missing_only' => ['accepted']]);
                $context = TeachingBackupRestoreSelection::MISSING_PORTAL_FILES;
            }
        }
        if (in_array($request->input('purpose'), [
            ProfileSecurityConfirmation::PERSONAL_TEACHING_BACKUP_EXPORT,
            ProfileSecurityConfirmation::PERSONAL_TEACHING_BACKUP_RESTORE,
        ], true)) {
            abort_unless($user->school_id && $user->hasAnyRole(['admin', 'super_admin', 'teaching_admin', 'teacher']), 403);
            $target = $request->validate(['target_id' => ['required', 'integer', 'min:1']])['target_id'];
            PersonalTeachingBackup::where('school_id', $user->school_id)->where('user_id', $user->id)->findOrFail($target);
        }

        return response()->json($this->profileSecurity->confirm($request, $user, context: $context))->header('Cache-Control', 'no-store');
    }

    public function loadUsers(UserIndexRequest $request)
    {
        if (! $auth_user = $this->userHasRole(['super_admin', 'admin'])) {
            abort(403, 'Sie haben keine Berechtigung');
        }

        $validated = $request->validated();
        $search_string = $validated['search_string'] ?? null;

        $role = $validated['role'] ?? null;

        $users = User::query()
            ->with('roles')
            ->where('school_id', $auth_user->school_id)
            ->when($search_string, function ($query, $search_string) {
                $query->where(function ($q) use ($search_string) {
                    $q->where('last_name', 'like', "%{$search_string}%")
                        ->orWhere('first_name', 'like', "%{$search_string}%")
                        ->orWhere('email', 'like', "%{$search_string}%")
                        ->orWhere('schoolclass', 'like', "%{$search_string}%");
                });
            })
            ->when($role, function ($query, $role) {
                $query->role($role); // Spatie Permission Methode
            })
            ->orderBy('last_name')
            ->orderBy('first_name')
            ->paginate(config('schooltool.pagination'));

        return response()->json([
            'data' => UserListResource::collection($users),
            'meta' => new PaginateResource($users),
        ]);
    }

    public function editDetails(Request $request, User $user, SpecialistAdminSetup $setup): JsonResponse
    {
        $this->ensureUserBelongsToSchool($request->user(), $user);
        Gate::authorize('update', $user);

        return response()->json([
            ...UserListResource::make($user->loadMissing('roles'))->toArray($request),
            'phone' => $user->phone,
            'login_ip' => $user->login_ip,
            'can_invite_specialist' => $setup->eligible($user),
        ])->header('Cache-Control', 'no-store');
    }

    public function inviteSpecialist(Request $request, User $user, SpecialistAdminSetup $setup): JsonResponse
    {
        $actor = $request->user();
        $this->ensureUserBelongsToSchool($actor, $user);
        Gate::authorize('update', $user);
        $this->profileSecurity->assertConfirmed($request, $actor, ProfileSecurityConfirmation::SPECIALIST_ADMIN_INVITATION);

        return response()->json(['token' => $setup->issue($actor, $user)])
            ->header('Cache-Control', 'private, no-store');
    }

    public function updateUser(UserUpdateUserRequest $request, UserService $service)
    {
        if (! $auth_user = $this->userHasRole(['super_admin', 'admin'])) {
            abort(403, 'Sie haben keine Berechtigung');
        }
        $validated = $request->validated();

        $user = $service->update($validated, $auth_user, $request);

        return response()->json(new UserResource($user), 200);
    }

    public function storeUser(UserStoreUserRequest $request, UserService $service)
    {
        if (! $auth_user = $this->userHasRole(['super_admin', 'admin'])) {
            abort(403, 'Sie haben keine Berechtigung');
        }
        $validated = $request->validated();

        $user = $service->store($auth_user->school_id, $validated, $auth_user, $request);

        return response()->json(new UserResource($user), 200);
    }

    public function deleteUsers(UserDeleteUsersRequest $request, UserService $service)
    {
        if (! $auth_user = $this->userHasRole(['super_admin', 'admin'])) {
            abort(403, 'Sie haben keine Berechtigung');
        }

        $validated = $request->validated();
        $service->delete($auth_user, $validated['data'], $request);

        return response()->noContent();
    }

    public function markAccountStatus(Request $request): JsonResponse
    {
        if (! $auth_user = $this->userHasRole(['super_admin', 'admin'])) {
            abort(403, 'Sie haben keine Berechtigung');
        }

        $validated = $request->validate([
            'user_ids' => ['required', 'array', 'min:1'],
            'user_ids.*' => ['integer', 'exists:users,id'],
            'field' => ['required', 'string', 'in:email_verified_at,confirmed_at'],
        ]);

        $userIds = collect($validated['user_ids'])
            ->map(fn ($id) => (int) $id)
            ->filter(fn ($id) => $id > 0)
            ->unique()
            ->values();

        $users = User::where('school_id', $auth_user->school_id)
            ->whereIn('id', $userIds)
            ->with('roles')
            ->get();

        if ($users->count() !== $userIds->count()) {
            abort(404);
        }

        foreach ($users as $user) {
            Gate::forUser($auth_user)->authorize('update', $user);
        }

        foreach ($users as $user) {
            if (! $user->{$validated['field']}) {
                $user->{$validated['field']} = now();
                $user->save();
            }
        }

        return response()->json([
            'data' => UserListResource::collection($users->fresh('roles')),
        ], 200);
    }

    public function index(IndexUserRequest $request)
    {
        if (! $auth_user = $this->userHasRole(['admin'])) {
            abort(403, 'Sie haben keine Berechtigung');
        }
        $validated = $request->validated();
        $search_model = $validated['search_model'] ?? [];
        $query = User::query()
            ->with('roles')
            ->where('school_id', $auth_user->school_id)
            ->orderBy('last_name')
            ->orderBy('first_name');

        // is_active
        if (isset($search_model['is_active'])) {
            if ($search_model['is_active'] === '1') {
                $query->where('is_active', true);
            } elseif ($search_model['is_active'] === '2') {
                $query->where('is_active', false);
            }
        }

        // is_confirmed (based on confirmed_at)
        if (isset($search_model['is_confirmed'])) {
            if ($search_model['is_confirmed'] === '1') {
                $query->whereNotNull('confirmed_at');
            } elseif ($search_model['is_confirmed'] === '2') {
                $query->whereNull('confirmed_at');
            }
        }

        // is_verified (based on email_verified_at)
        if (isset($search_model['is_verified'])) {
            if ($search_model['is_verified'] === '1') {
                $query->whereNotNull('email_verified_at');
            } elseif ($search_model['is_verified'] === '2') {
                $query->whereNull('email_verified_at');
            }
        }

        // is_2fa
        if (isset($search_model['is_2fa'])) {
            if ($search_model['is_2fa'] === '1') {
                $query->where('is_2fa', true);
            } elseif ($search_model['is_2fa'] === '2') {
                $query->where('is_2fa', false);
            }
        }

        // search_string (optional)
        if (! empty($search_model['search_string'])) {
            $search = $search_model['search_string'];
            $query->where(function ($q) use ($search) {
                $q->where('first_name', 'like', "%{$search}%")
                    ->orWhere('last_name', 'like', "%{$search}%")
                    ->orWhere('email', 'like', "%{$search}%");
            });
        }

        $pagination = UserListResource::collection($query->paginate(config('schooltool.pagination')));

        return response()->json($this->makePagination($pagination), 200);
    }

    public function store(StoreUserRequest $request)
    {

        if (! $auth_user = $this->userHasRole(['admin'])) {
            abort(403, 'Sie haben keine Berechtigung');
        }
        $validated = $request->validated();

        $validated = $this->convertConfirmedVerified($validated);
        $validated['school_id'] = $auth_user->school_id;
        $validated['password'] = null;

        $user = User::create($validated);

        return response()->json(new UserResource($user), 200);
    }

    public function show(User $user)
    {
        $this->ensureUserBelongsToSchool(request()->user(), $user);
        Gate::authorize('view', $user);

        $request = request();
        $user->load('roles');

        if ($request->user()->is($user)) {
            return response()->json([
                ...UserResource::make($user)->toArray($request),
                'has_password' => $user->getAuthPassword() !== null,
            ])->header('Cache-Control', 'no-store');
        }

        return response()->json(UserListResource::make($user))->header('Cache-Control', 'no-store');
    }

    public function update(UpdateUserRequest $request, User $user, UserService $service)
    {
        $this->ensureUserBelongsToSchool($request->user(), $user);
        $validated = $request->validated();
        Gate::authorize('update', [$user, $validated['email']]);

        $validated = $this->convertConfirmedVerified($validated, $user);

        $user = $service->updateManagedProfile($user, $validated, $request->user(), $request);

        return response()->json(new UserResource($user), 200);
    }

    public function destroy(Request $request, User $user, UserService $users)
    {
        $actor = $request->user();
        $this->ensureUserBelongsToSchool($actor, $user);
        Gate::authorize('delete', $user);

        DB::transaction(function () use ($request, $actor, $user, $users): void {
            $target = User::query()->lockForUpdate()->findOrFail($user->id);
            $this->ensureUserBelongsToSchool($actor, $target);
            Gate::forUser($actor)->authorize('delete', $target);
            abort_if($target->roles()->exists(), 403, 'Benutzer kann nicht gelöscht werden, da er noch Rollen inne hat.');
            $this->profileSecurity->assertConfirmed($request, $actor, ProfileSecurityConfirmation::ADMIN_ACCOUNT_DELETE,
                consume: true, context: UserService::accountSelection([$target->id]));
            $users->recordDeletion($actor, $target);
            $target->shouldDelete();
        });

        return response()->noContent();
    }

    public function destroyMultiple(Request $request, UserService $accounts)
    {
        if (! $auth_user = $this->userHasRole(['admin'])) {
            abort(403, 'Sie haben keine Berechtigung');
        }
        $validated = Validator::make(['ids' => $request->all()], [
            'ids' => ['present', 'array', 'list'],
            'ids.*' => ['required', 'integer'],
        ])->validate();
        $ids = array_unique(array_map('intval', $validated['ids']));

        if ($ids === []) {
            return response()->noContent();
        }
        DB::transaction(function () use ($ids, $auth_user, $request, $accounts): void {
            $users = User::query()
                ->where('school_id', $auth_user->school_id)
                ->whereIn('id', $ids)
                ->orderBy('id')
                ->lockForUpdate()
                ->get();
            abort_unless($users->count() === count($ids), 403, 'Mindestens ein Benutzer gehört nicht zu Ihrer Schule.');

            $gate = Gate::forUser($auth_user);
            foreach ($users as $user) {
                $gate->authorize('delete', $user);
                abort_if($user->roles()->exists(), 403, 'Benutzer kann nicht gelöscht werden, da er noch Rollen inne hat.');
                abort_if($user->hasDependencies(), 403, 'Benutzer kann nicht gelöscht werden, da noch Daten verknüpft sind.');
            }

            $this->profileSecurity->assertConfirmed($request, $auth_user, ProfileSecurityConfirmation::ADMIN_ACCOUNT_DELETE,
                consume: true, context: UserService::accountSelection($ids));
            foreach ($users as $user) {
                $accounts->recordDeletion($auth_user, $user);
                $user->shouldDelete();
            }
        });

        return response()->noContent();
    }

    private function convertConfirmedVerified($validated, $user = null)
    {

        // Benutzer is_confirmed?
        if (isset($validated['is_confirmed']) && $validated['is_confirmed']) {
            if ($user) {
                if (! $user->confirmed_at) {
                    $validated['confirmed_at'] = now();
                }
            } else {
                $validated['confirmed_at'] = now();
            }
        } else {
            $validated['confirmed_at'] = null;
        }
        unset($validated['is_confirmed']);

        // E-Mail is_validated
        if (isset($validated['is_verified']) && $validated['is_verified']) {
            if ($user) {
                if (! $user->email_verified_at) {
                    $validated['email_verified_at'] = now();
                }
            } else {
                $validated['email_verified_at'] = now();
            }
        } else {
            $validated['email_verified_at'] = null;
        }
        unset($validated['is_verified']);

        return $validated;
    }

    public function updateProfile(UpdateProfileRequest $request, User $user, AdminService $adminService, UserService $users)
    {
        $actor = $this->authorizedProfileUser();
        $validated = $request->validated();
        abort_unless($actor && $actor->is($user) && (int) $validated['id'] === $actor->id, 403, 'Sie können nur Ihr eigenes Profil bearbeiten.');

        if ($user->email === $validated['email']) {
            $user->update($request->safe()->only(['last_name', 'first_name']));

            return response()->json(new UserResource($user));
        }

        $this->profileSecurity->assertConfirmed($request, $actor, ProfileSecurityConfirmation::EMAIL);
        abort_unless($users->isEmailInSchoolAvailable($actor->school_id, $validated['email']), 422, 'Diese E-Mail-Adresse wird bereits verwendet.');
        $adminService->sendEmailCode($actor, AdminEmailCodePurpose::ProfileEmail, $validated['email'], 'Code für E-Mail-Änderung');

        return response()->json(['answer' => 'INPUT_CODE', 'email' => $actor->email, 'email_new' => $validated['email']]);
    }

    public function updateWithCode(UpdateUserWithCodeRequest $request, AdminEmailCodes $codes, UserService $users)
    {
        $actor = $this->authorizedProfileUser();
        $validated = $request->validated();
        abort_unless($actor && (int) $validated['id'] === $actor->id, 403, 'Sie können nur Ihr eigenes Profil bearbeiten.');

        $user = DB::transaction(function () use ($request, $actor, $validated, $codes, $users): ?User {
            $user = User::whereKey($actor->id)->where('school_id', $actor->school_id)->lockForUpdate()->firstOrFail();
            $this->profileSecurity->assertConfirmed($request, $user, ProfileSecurityConfirmation::EMAIL);
            abort_unless($users->isEmailInSchoolAvailable($user->school_id, $validated['email']), 422, 'Diese E-Mail-Adresse wird bereits verwendet.');
            if (! $codes->verify($user, AdminEmailCodePurpose::ProfileEmail, $validated['email'], $validated['token_2fa'])) {
                return null;
            }

            $user->fill($request->safe()->only(['last_name', 'first_name', 'email']))
                ->forceFill(['email_verified_at' => now()])
                ->save();

            return $user;
        });

        abort_unless($user, 401, 'Der Code ist falsch oder abgelaufen.');

        return response()->json(new UserResource($user));
    }

    public function savePassword(SavePasswordRequest $request, AdminService $adminService, ResetUserPassword $reset): JsonResponse
    {
        $actor = $this->authorizedProfileUser();
        abort_unless($actor, 403, 'Sie haben keine Berechtigung');

        $this->profileSecurity->ensureBrowserIdentity($request, $actor);
        $password = $request->validated('password');
        $changed = DB::transaction(function () use ($request, $actor, $password, $adminService, $reset): ?User {
            $user = User::whereKey($actor->id)->where('school_id', $actor->school_id)->lockForUpdate()->firstOrFail();
            $this->profileSecurity->ensureBrowserIdentity($request, $user);

            if ($user->getAuthPassword() === null) {
                abort_if($user->requiresAuthenticator(), 428, 'Wenden Sie sich für die Kontoeinrichtung an die zuständige Administration.');
                $adminService->sendEmailCode(
                    $user, AdminEmailCodePurpose::ProfilePassword, $user->email, 'Code für Kennwort-Einrichtung',
                    $adminService->passwordSetupContext($request, $password),
                );

                return null;
            }

            $this->profileSecurity->assertConfirmed($request, $user, ProfileSecurityConfirmation::PASSWORD);
            $reset->reset($user, ['password' => $password, 'password_confirmation' => $password]);

            return $user;
        });

        if ($changed) {
            $adminService->finishPasswordChange($changed);
        }

        return response()->json(['step' => $changed ? 'PASSWORD_CHANGED' : 'PASSWORD_ENTER_TOKEN'])
            ->header('Cache-Control', 'no-store');
    }

    public function savePasswordWithCode(SavePasswordWithCodeRequest $request, AdminService $adminService)
    {
        $user = $this->authorizedProfileUser();
        abort_unless($user, 403, 'Sie haben keine Berechtigung');

        $adminService->finishPasswordChange($adminService->setInitialPasswordWithCode($request, $user, $request->validated()));

        return response()->noContent();
    }

    public function save2Fa(Save2FaRequest $request)
    {
        if (! $user = $this->authorizedProfileUser()) {
            abort(403, 'Sie haben keine Berechtigung');
        }

        $validated = $request->validated();
        $validated['email_2fa'] = $validated['email_2fa'] ?? null;

        if ($user->id != $validated['id']) {
            abort(403, 'Sie haben keine Berechtigung');
        }

        $result = DB::transaction(function () use ($request, $user, $validated): TwoFaResult {
            $lockedUser = User::query()->lockForUpdate()->findOrFail($user->id);
            $this->profileSecurity->assertConfirmed($request, $lockedUser, ProfileSecurityConfirmation::TWO_FACTOR);
            $userService = new UserService;
            $result = $userService->check2Fa($lockedUser, $validated['is_2fa'], $validated['email_2fa']);
            if ($result === TwoFaResult::TWO_FA_EMAIL_AND_2FA_EMAIL_MUST_NOT_BE_EQUAL) {
                abort(422, 'Die E-Mail und die E-Mail für die 2-Faktoren-Authentifizierung dürfen nicht gleich sein');
            }
            if ($result === TwoFaResult::TWO_FA_ERROR) {
                abort(422, 'Fehler bei der 2-Faktoren-Authentifizierung');
            }
            $userService->check2FaStep2($result, $lockedUser, $validated['email_2fa']);

            return $result;
        });

        $data = ['result' => $result];

        return response()->json($data, 200);
    }

    public function save2FaWithCode(Save2FaWithCodeRequest $request, AdminEmailCodes $codes, UserService $users)
    {
        $actor = $this->authorizedProfileUser();
        $validated = $request->validated();
        abort_unless($actor && (int) $validated['id'] === $actor->id, 403, 'Sie haben keine Berechtigung');

        $result = DB::transaction(function () use ($request, $actor, $validated, $codes, $users): ?TwoFaResult {
            $user = User::whereKey($actor->id)->where('school_id', $actor->school_id)->lockForUpdate()->firstOrFail();
            $this->profileSecurity->assertConfirmed($request, $user, ProfileSecurityConfirmation::TWO_FACTOR);
            $address = $validated['email_2fa'] ?? null;
            abort_unless($validated['is_2fa'] && filled($address) && $address !== $user->email, 422, 'Die Zwei-Faktor-Adresse ist ungültig.');
            if (! $codes->verify($user, AdminEmailCodePurpose::ProfileTwoFactorEmail, $address, $validated['token_2fa'])) {
                return null;
            }

            return $users->update2Fa($user, $address);
        });

        abort_unless($result, 401, 'Der Code ist falsch oder abgelaufen');

        return response()->json(['result' => $result]);
    }

    public function confirm(ConfirmRequest $request)
    {
        if (! $user = $this->userHasRole(['admin'])) {
            abort(403, 'Sie haben keine Berechtigung');
        }

        $validated = $request->validated();

        $userService = new UserService;
        $userService->confirm($validated['ids'], $user);

        // XXXXXXX
        return response()->json(VerificationResult::EMAIL_SENT, 200);
    }

    public function sendVerificationEmail(SendVerificationMailRequest $request)
    {
        if (! $user = $this->userHasRole(['admin'])) {
            abort(403, 'Sie haben keine Berechtigung');
        }
        $validated = $request->validated();

        $userService = new UserService;
        $userService->sendVerificationEmail($validated['ids'], $user);

        return response()->json(VerificationResult::EMAIL_SENT, 200);
    }

    public function emailVerification(EmailVerificationRequest $request)
    {
        $validated = $request->validated();

        $verified = User::redeemEmailVerificationToken($validated['token']);

        return response()->json($verified ? VerificationResult::VERIFICATION_SUCCESS : VerificationResult::ALREADY_VERIFIED)
            ->header('Cache-Control', 'no-store');
    }

    public function sendVerificationEmailInitializedFromUser(SendVerificationEmailInitializedFromUserRequest $request)
    {
        $validated = $request->validated();
        app(UserService::class)->resendUnverifiedEmail($validated['email']);

        return response()->json(VerificationResult::EMAIL_SENT, 200);
    }

    public function saveUserRoles(SaveUserRolesRequest $request)
    {
        if (! $user = $this->userHasRole(['super_admin'])) {
            abort(403, 'Sie haben keine Berechtigung');
        }

        $validated = $request->validated();
        $user_ids = $validated['user_ids'];
        $role_ids = $validated['role_ids'] ?? [];

        $userService = new UserService;
        $userService->setNewUserRoles($user_ids, $role_ids, $user, $request);

        return response()->noContent();
    }

    public function toggleIsActive(Request $request, AdminService $service, UserService $accounts)
    {
        if (! $auth_user = $this->userHasRole(['super_admin', 'admin'])) {
            abort(403, 'Sie haben keine Berechtigung');
        }

        $validated = $request->validate([
            'user_id' => ['nullable', 'integer', 'exists:users,id'],
            'user_ids' => ['nullable', 'array', 'min:1'],
            'user_ids.*' => ['integer', 'exists:users,id'],
            'is_active' => ['nullable', 'boolean'],
        ]);

        $userIds = collect($validated['user_ids'] ?? []);
        if (isset($validated['user_id'])) {
            $userIds->push((int) $validated['user_id']);
        }
        $userIds = $userIds
            ->map(fn ($id) => (int) $id)
            ->filter(fn ($id) => $id > 0)
            ->unique()
            ->values();

        if ($userIds->isEmpty()) {
            abort(422, 'Keine Benutzer ausgewählt.');
        }

        $usersQuery = User::whereIn('id', $userIds);
        if (! $auth_user->hasRole('super_admin')) {
            $usersQuery->where('school_id', $auth_user->school_id);
        }

        $forceActive = isset($validated['is_active']) ? (bool) $validated['is_active'] : null;
        [$users, $changed] = DB::transaction(function () use ($usersQuery, $userIds, $forceActive, $request, $auth_user, $accounts): array {
            $users = $usersQuery->orderBy('id')->lockForUpdate()->get();
            if ($users->count() !== $userIds->count()) {
                abort(403, 'Mindestens ein Benutzer wurde nicht gefunden oder gehört nicht zu deiner Schule.');
            }

            foreach ($users as $user) {
                $newState = $forceActive ?? ! $user->is_active;
                abort_if(! $newState && $user->hasAnyRole(['super_admin', 'admin']), 403,
                    'Der Super-Admin oder Admin kann nicht deaktiviert werden');
            }
            $this->profileSecurity->assertConfirmed($request, $auth_user, ProfileSecurityConfirmation::ADMIN_ACCOUNT_STATUS,
                consume: true, context: UserService::accountSelection($userIds->all()) + ['active' => $forceActive]);

            $changed = [];
            foreach ($users as $user) {
                $newState = $forceActive ?? ! $user->is_active;
                if ((bool) $user->is_active === $newState) {
                    continue;
                }

                $before = $accounts->securityState($user);
                $user->is_active = $newState;
                $user->save();
                $accounts->recordAdministration($auth_user, $user, $before);
                $changed[] = $user;
            }

            return [$users, $changed];
        });

        foreach ($changed as $user) {
            $service->informUserToBeBlockedOrNot($user);
        }

        if ($users->count() === 1) {
            return response()->json(new UserResource($users->first()), 200);
        }

        return response()->json([
            'updated_count' => count($changed),
            'selected_count' => $users->count(),
            'ids' => $users->pluck('id')->values(),
        ], 200);
    }

    private function authorizedProfileUser(): User|false
    {
        $user = $this->userHasAtLeastOneRole();
        if (! $user) {
            return false;
        }

        return $user->hasAdminShellAccess() ? $user : false;
    }

    private function ensureUserBelongsToSchool(User $authUser, User $user): void
    {
        if ((int) $authUser->school_id !== (int) $user->school_id) {
            abort(404);
        }
    }
}
