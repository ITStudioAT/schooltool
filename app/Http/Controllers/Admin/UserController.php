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
use App\Http\Requests\Admin\Restaurant\RestaurantSepaSettingsUpdateRequest;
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
use App\Models\Import116Run;
use App\Models\PersonalTeachingBackup;
use App\Models\RestaurantSepaMandate;
use App\Models\Role;
use App\Models\School;
use App\Models\TeachingBackup;
use App\Models\User;
use App\Services\AdminEmailCodes;
use App\Services\AdminService;
use App\Services\HopperAuthentication;
use App\Services\ImpersonationSession;
use App\Services\ManagedAccountRecovery;
use App\Services\ManagedAuthenticatorRecovery;
use App\Services\ManagedPasswordThrottleRecovery;
use App\Services\PersonalTeachingBackupRecoveryService;
use App\Services\ProfileSecurityConfirmation;
use App\Services\SpecialistAdminSetup;
use App\Services\UserService;
use App\Support\SchoolSecurityChange;
use App\Support\SchoolyearDeletion;
use App\Support\TeachingBackupRestoreSelection;
use App\Support\UserAdministrationChange;
use App\Support\UserAdministrationSchool;
use App\Traits\PaginationTrait;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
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
        if ($request->input('purpose') === ProfileSecurityConfirmation::TEACHING_BACKUP_EXPORT) {
            abort_unless($user->hasAnyRole(['admin', 'teaching_admin']), 403);
            $target = $request->validate(['target_id' => ['required', 'integer', 'min:1']])['target_id'];
            Gate::forUser($user)->authorize('download', TeachingBackup::findOrFail($target));
        }
        if ($request->input('purpose') === ProfileSecurityConfirmation::SPECIALIST_ADMIN_INVITATION) {
            abort_unless($user->hasAnyRole(['admin', 'super_admin']), 403);
        }
        $context = null;
        $purpose = $request->input('purpose');
        if ($purpose === ProfileSecurityConfirmation::HOPPER_LINK) {
            $authentication = app(HopperAuthentication::class);
            $authentication->authorizeBrowser($request, $user);
            $target = $request->validate([
                'context.school_id' => ['required', 'integer', 'min:1', 'max:999999999999999'],
                'context.email' => ['required', 'string', 'email', 'max:255'],
            ])['context'];
            $context = $authentication->linkConfirmationContext((int) $target['school_id'], $target['email']);
        }
        if (in_array($purpose, [ProfileSecurityConfirmation::MANAGED_ACCOUNT_RECOVERY, ProfileSecurityConfirmation::MANAGED_PASSWORD_THROTTLE_RECOVERY], true)) {
            $targetId = $request->validate(['target_id' => ['required', 'integer', 'min:1']])['target_id'];
            $schoolId = UserAdministrationSchool::resolve($request, $user, 'context.school_id');
            $target = User::where('school_id', $schoolId)->findOrFail($targetId);
            Gate::forUser($user)->authorize('updateManagedAccount', [$target, $schoolId]);
            $context = $purpose === ProfileSecurityConfirmation::MANAGED_ACCOUNT_RECOVERY
                ? app(ManagedAccountRecovery::class)->confirmationContext($target)
                : app(ManagedPasswordThrottleRecovery::class)->confirmationContext($user, $target);
        }
        if ($purpose === ProfileSecurityConfirmation::MANAGED_AUTHENTICATOR_RECOVERY) {
            abort_unless($user->hasRole('super_admin'), 403);
            $account = $request->validate(['target_id' => ['required', 'integer', 'min:1']])['target_id'];
            $context = app(ManagedAuthenticatorRecovery::class)->confirmationContext($request, $user, (int) $account);
        }
        if ($purpose === ProfileSecurityConfirmation::SPECIALIST_ADMIN_INVITATION && $request->filled('context.school_id')) {
            $schoolId = UserAdministrationSchool::resolve($request, $user, 'context.school_id');
            $targetId = $request->validate(['context.user_id' => ['required', 'integer', 'min:1']])['context']['user_id'];
            $target = User::where('school_id', $schoolId)->findOrFail($targetId);
            Gate::forUser($user)->authorize('updateManagedAccount', [$target, $schoolId]);
            $context = ['school_id' => $schoolId, 'user_id' => (int) $target->id];
        }
        if ($purpose === ProfileSecurityConfirmation::SEPA_EXPORT) {
            abort_unless($user->hasAnyRole(['admin', 'lunch_admin']), 403);
            $input = $request->validate([
                'target_id' => ['prohibited'],
                'context' => ['required', 'array:flow_uuid,operation'],
                'context.flow_uuid' => ['required', 'string', 'max:255'],
                'context.operation' => ['required', 'in:preview,archive'],
            ])['context'];
            $mandate = RestaurantSepaMandate::query()
                ->where('school_id', $user->school_id)
                ->where('flow_uuid', $input['flow_uuid'])
                ->whereNotNull('completed_at')
                ->whereHas('user', fn ($query) => $query->where('school_id', $user->school_id))
                ->firstOrFail();
            Gate::forUser($user)->authorize('viewSensitive', $mandate);
            $context = ['flow_uuid' => $mandate->flow_uuid, 'operation' => $input['operation']];
        }
        if ($purpose === ProfileSecurityConfirmation::USER_ADMINISTRATION) {
            abort_unless($user->hasAnyRole(['admin', 'super_admin']), 403);
            $context = UserAdministrationChange::fromRequest($request, $user);
        }
        if (in_array($purpose, [ProfileSecurityConfirmation::SCHOOL_ADMIN_CHANGE, ProfileSecurityConfirmation::SCHOOL_DELETION], true)) {
            $context = SchoolSecurityChange::confirmationContext($request, $user, $purpose);
        }
        if ($purpose === ProfileSecurityConfirmation::SCHOOL_LICENCE_ROLE_CHANGE) {
            $context = SchoolSecurityChange::licenceRoleConfirmation($request, $user);
        }
        if ($purpose === ProfileSecurityConfirmation::SCHOOLYEAR_DELETE) {
            $context = SchoolyearDeletion::confirmationContext($request, $user);
        }
        if ($purpose === ProfileSecurityConfirmation::SEPA_SETTINGS_CHANGE) {
            abort_unless($user->hasAnyRole(['admin', 'lunch_admin']), 403);
            $input = $request->validate(RestaurantSepaSettingsUpdateRequest::settingsRules('context') + ['target_id' => ['prohibited']]);
            $context = RestaurantSepaSettingsUpdateRequest::confirmationContext($input['context']);
        }
        if ($purpose === ProfileSecurityConfirmation::SEPA_ACCOUNT_STATUS) {
            abort_unless($user->hasAnyRole(['admin', 'lunch_admin']), 403);
            $input = $request->validate([
                'target_id' => ['required', 'integer', 'min:1'],
                'context' => ['required', 'array:has_sepa'],
                'context.has_sepa' => ['required', 'boolean'],
            ]);
            User::query()->bySchoolAndRole($user->school_id, 'lunch_user')->findOrFail($input['target_id']);
            $context = ['has_sepa' => (bool) $input['context']['has_sepa']];
        }
        if ($purpose === ProfileSecurityConfirmation::RESTAURANT_CANDIDATE_DELETE) {
            abort_unless($user->hasAnyRole(['admin', 'lunch_admin']), 403);
            $input = $request->validate([
                'target_id' => ['required', 'integer', 'min:1'],
                'context' => ['required', 'array:action'],
                'context.action' => ['required', 'in:delete-account,remove-role'],
            ]);
            User::query()->bySchoolAndRole($user->school_id, 'lunch_candidate')->findOrFail($input['target_id']);
            $context = $input['context'];
        }
        if ($purpose === ProfileSecurityConfirmation::IMPORT116_SOURCE_DOWNLOAD) {
            abort_unless($user->hasAnyRole(['admin', 'super_admin']), 403);
            $input = $request->validate(['target_id' => ['required', 'integer', 'min:1'], 'context' => ['prohibited']]);
            Import116Run::query()->where('school_id', $user->school_id)
                ->where('schoolyear_id', $user->schoolyear_id)->findOrFail($input['target_id']);
        }
        if ($purpose === ProfileSecurityConfirmation::STUDENT_EMAIL_IMPORT) {
            abort_unless($user->hasAnyRole(['admin', 'super_admin']), 403);
            $input = $request->validate([
                'target_id' => ['required', 'integer', 'min:1'],
                'context' => ['required', 'array:preview'],
                'context.preview' => ['required', 'regex:/\A[a-f0-9]{64}\z/'],
            ]);
            abort_unless((int) $input['target_id'] === (int) $user->schoolyear_id, 403);
            $context = $input['context'];
        }
        if (in_array($purpose, [
            ProfileSecurityConfirmation::TEACHER_ROSTER_IMPORT, ProfileSecurityConfirmation::IMPORT116_RESET,
            ProfileSecurityConfirmation::IMPORT116_HISTORY_DELETE,
        ], true)) {
            $roles = $purpose === ProfileSecurityConfirmation::TEACHER_ROSTER_IMPORT
                ? ['admin', 'super_admin']
                : ['admin', 'super_admin', 'teaching_admin', 'studentstimetables_admin'];
            abort_unless($user->hasAnyRole($roles), 403);
            $context = $request->validate([
                'target_id' => $purpose === ProfileSecurityConfirmation::IMPORT116_HISTORY_DELETE
                    ? ['required', 'integer', 'min:1']
                    : ['prohibited'],
                'context' => ['required', 'array:preview'],
                'context.preview' => ['required', 'regex:/\A[a-f0-9]{64}\z/'],
            ])['context'];
        }
        if ($purpose === ProfileSecurityConfirmation::ADMIN_ACCOUNT_APPROVAL) {
            abort_unless($user->hasAnyRole(['admin', 'super_admin']), 403);
            $input = $request->validate([
                'context' => ['required', 'array:ids,field,reason,school_id'],
                'context.ids' => ['required', 'array', 'list', 'min:1', 'max:100'],
                'context.ids.*' => ['required', 'integer', 'min:1'],
                'context.field' => ['required', 'in:confirmed_at,verification_link'],
                'context.reason' => ['required', 'string', 'min:8', 'max:500'],
                'context.school_id' => ['nullable', 'integer', 'min:1'],
            ])['context'];
            $context = UserService::accountSelection($input['ids']) + ['field' => $input['field'], 'reason' => $input['reason']];
            if (isset($input['school_id'])) {
                $context += UserAdministrationSchool::context($user, UserAdministrationSchool::resolve($request, $user, 'context.school_id'));
            }
        }
        if ($purpose === ProfileSecurityConfirmation::ROLE_CATALOG_CHANGE) {
            abort_unless($user->hasRole('super_admin'), 403);
            $input = $request->validate([
                'target_id' => ['required_if:context.action,update', 'nullable', 'integer', 'min:1'],
                'context' => ['required', 'array:action,ids,name,is_admin'],
                'context.action' => ['required', 'in:store,update,delete'],
                'context.ids' => ['required_if:context.action,delete', 'array', 'list', 'max:100'],
                'context.ids.*' => ['required', 'integer', 'min:1'],
                'context.name' => ['required_if:context.action,store,update', 'string', 'max:255'],
                'context.is_admin' => ['required_if:context.action,store,update', 'boolean'],
            ])['context'];
            $context = $input['action'] === 'delete'
                ? ['action' => 'delete'] + UserService::accountSelection($input['ids'])
                : Role::catalogChangeContext($input['action'], $input['name'], (bool) $input['is_admin']);
        }
        if (in_array($purpose, [ProfileSecurityConfirmation::ADMIN_ACCOUNT_DELETE, ProfileSecurityConfirmation::ADMIN_ACCOUNT_STATUS], true)) {
            abort_unless($user->hasAnyRole(['admin', 'super_admin']), 403);
            $input = $request->validate([
                'context' => ['required', 'array:ids,active,scope,preview,school_id'],
                'context.ids' => ['required', 'array', 'list', 'min:1'],
                'context.ids.*' => ['integer', 'min:1'],
                'context.active' => ['nullable', 'boolean'],
                'context.scope' => ['sometimes', 'in:teachers,teacher_list'],
                'context.preview' => ['required_with:context.scope', 'prohibited_unless:context.scope,teachers,teacher_list', 'regex:/\A[a-f0-9]{64}\z/'],
                'context.school_id' => ['prohibited_if:context.scope,teachers,teacher_list', 'nullable', 'integer', 'min:1'],
            ])['context'];
            $context = UserService::accountSelection($input['ids']);
            if ($purpose === ProfileSecurityConfirmation::ADMIN_ACCOUNT_STATUS) {
                $context['active'] = isset($input['active']) ? (bool) $input['active'] : null;
            } elseif (isset($input['scope'])) {
                $context += ['scope' => $input['scope'], 'preview' => $input['preview']];
            }
            if (isset($input['school_id'])) {
                $context += UserAdministrationSchool::context($user, UserAdministrationSchool::resolve($request, $user, 'context.school_id'));
            }
        }
        if ($purpose === ProfileSecurityConfirmation::TIMETABLE_ACCOUNT_CHANGE) {
            abort_unless($user->hasAnyRole(['admin', 'super_admin', 'studentstimetables_admin']), 403);
            $input = $request->validate([
                'target_id' => ['required_unless:context.action,create,status', 'nullable', 'integer', 'min:1'],
                'context' => ['required', 'array:action,email,role,active,preview'],
                'context.action' => ['required', 'in:create,email,teacher-email,role,activate,activate-existing,remove,remove-imported,status,managed-status'],
                'context.email' => ['required_if:context.action,create,email,teacher-email,activate', 'nullable', 'email', 'max:255'],
                'context.role' => ['required_if:context.action,create,managed-status', 'nullable', 'in:studentstimetables_admin,studentstimetables_moderator'],
                'context.active' => ['required_if:context.action,status,managed-status', 'boolean'],
                'context.preview' => ['required_if:context.action,status,remove-imported', 'regex:/\A[a-f0-9]{64}\z/'],
            ])['context'];
            if ($input['action'] === 'teacher-email') {
                abort_unless($user->hasAnyRole(['admin', 'super_admin']), 403);
            }
            $context = match ($input['action']) {
                'create' => ['action' => 'create', 'email' => $input['email'], 'role' => $input['role']],
                'email', 'teacher-email', 'activate' => ['action' => $input['action'], 'email' => $input['email']],
                'role' => ['action' => 'role', 'role' => $input['role'] ?? null],
                'activate-existing', 'remove' => ['action' => $input['action']],
                'remove-imported' => ['action' => 'remove-imported', 'preview' => $input['preview']],
                'status' => ['action' => 'status', 'active' => (bool) $input['active'], 'preview' => $input['preview']],
                'managed-status' => ['action' => 'managed-status', 'active' => (bool) $input['active'], 'role' => $input['role']],
            };
        }
        if ($purpose === ProfileSecurityConfirmation::TEACHING_BACKUP_LEGACY_IMPORT) {
            abort_unless($user->school_id && $user->schoolyear_id && $user->hasAnyRole(['admin', 'super_admin']), 403);
            $context = $request->validate([
                'context' => ['required', 'array:archive_sha256'],
                'context.archive_sha256' => ['required', 'regex:/\A[a-f0-9]{64}\z/'],
            ])['context'];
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
            if ($request->input('purpose') === ProfileSecurityConfirmation::TEACHING_BACKUP_RESTORE) {
                $request->validate(['context' => ['nullable', 'array:'.TeachingBackupRestoreSelection::LEGACY_FIELDS]]);
                $context = TeachingBackupRestoreSelection::validatedLegacy($request, confirmation: true) ?: null;
            }
            if ($request->input('purpose') === ProfileSecurityConfirmation::TEACHING_BACKUP_PORTAL_RECOVERY) {
                $request->validate(['context' => ['required', 'array:confirm_missing_only,'.TeachingBackupRestoreSelection::LEGACY_DIGEST], 'context.confirm_missing_only' => ['accepted']]);
                $context = TeachingBackupRestoreSelection::MISSING_PORTAL_FILES + TeachingBackupRestoreSelection::validatedLegacy($request, confirmation: true, missingFilesOnly: true);
            }
        }
        if (in_array($request->input('purpose'), [
            ProfileSecurityConfirmation::PERSONAL_TEACHING_BACKUP_EXPORT,
            ProfileSecurityConfirmation::PERSONAL_TEACHING_BACKUP_RESTORE,
            ProfileSecurityConfirmation::PERSONAL_TEACHING_BACKUP_DELETE,
        ], true)) {
            abort_unless($user->school_id && $user->hasAnyRole(['admin', 'super_admin', 'teaching_admin', 'teacher']), 403);
            $target = $request->validate(['target_id' => ['required', 'integer', 'min:1']])['target_id'];
            $backup = PersonalTeachingBackup::where('school_id', $user->school_id)->where('user_id', $user->id)->findOrFail($target);
            if ($purpose === ProfileSecurityConfirmation::PERSONAL_TEACHING_BACKUP_EXPORT && $request->filled('context')) {
                $context = $request->validate([
                    'context' => ['required', 'array:delivery'],
                    'context.delivery' => ['required', 'in:email'],
                ])['context'];
            }
            if ($purpose === ProfileSecurityConfirmation::PERSONAL_TEACHING_BACKUP_RESTORE) {
                $expected = $request->validate([
                    'context.mapping_digest' => ['required', 'regex:/\A[a-f0-9]{64}\z/'],
                ])['context']['mapping_digest'];
                $context = app(PersonalTeachingBackupRecoveryService::class)->restoreContext($backup);
                abort_unless(hash_equals($context['mapping_digest'], $expected), 409, 'Die Zuordnungen wurden geändert. Laden Sie die Vorschau erneut.');
            }
        }
        if ($purpose === ProfileSecurityConfirmation::PERSONAL_TEACHING_BACKUP_MAPPING) {
            abort_unless($user->hasAnyRole(['admin', 'super_admin']), 403);
            $target = $request->validate(['target_id' => ['required', 'integer', 'min:1']])['target_id'];
            $backup = PersonalTeachingBackup::where('school_id', $user->school_id)->findOrFail($target);
            $context = app(PersonalTeachingBackupRecoveryService::class)->mappingActionContext($request, $user, $backup, confirmation: true);
        }

        return response()->json($this->profileSecurity->confirm($request, $user, context: $context))->header('Cache-Control', 'no-store');
    }

    public function managementSchools(Request $request): JsonResponse
    {
        $actor = $request->user();
        abort_unless($actor->hasRole('super_admin'), 403);

        return response()->json([
            'schools' => School::query()->orderBy('long_name')->orderBy('id')->get(['id', 'long_name', 'short_name']),
            'current_school_id' => $actor->school_id,
        ]);
    }

    public function loadUsers(UserIndexRequest $request): JsonResponse
    {
        if (! $auth_user = $this->userHasRole(['super_admin', 'admin'])) {
            abort(403, 'Sie haben keine Berechtigung');
        }

        $schoolId = UserAdministrationSchool::resolve($request, $auth_user);
        $validated = $request->validated();
        $search_string = $validated['search_string'] ?? null;

        $role = $validated['role'] ?? null;

        $users = User::query()
            ->with('roles')
            ->where('school_id', $schoolId)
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

    public function editDetails(Request $request, string $account, SpecialistAdminSetup $setup, ManagedAccountRecovery $recovery, ManagedAuthenticatorRecovery $authenticatorRecovery): JsonResponse
    {
        $schoolId = UserAdministrationSchool::resolve($request, $request->user());
        $user = User::where('school_id', $schoolId)->findOrFail($account);
        Gate::authorize('updateManagedAccount', [$user, $schoolId]);

        return response()->json([
            ...UserListResource::make($user->loadMissing('roles'))->toArray($request),
            'phone' => $user->phone,
            'login_ip' => $user->login_ip,
            'can_invite_specialist' => $setup->eligible($user),
            'can_recover_account' => $recovery->eligible($user),
            'can_release_password_throttle' => app(ManagedPasswordThrottleRecovery::class)->eligible($request->user(), $user),
            'can_recover_authenticator' => $authenticatorRecovery->canIssueFor($request->user(), $user),
        ])->header('Cache-Control', 'no-store');
    }

    public function inviteSpecialist(Request $request, string $account, SpecialistAdminSetup $setup): JsonResponse
    {
        $actor = $request->user();
        $schoolId = UserAdministrationSchool::resolve($request, $actor);
        $user = User::where('school_id', $schoolId)->findOrFail($account);
        Gate::authorize('updateManagedAccount', [$user, $schoolId]);
        $context = $request->filled('school_id') ? ['school_id' => $schoolId, 'user_id' => (int) $user->id] : null;
        $this->profileSecurity->assertConfirmed($request, $actor, ProfileSecurityConfirmation::SPECIALIST_ADMIN_INVITATION,
            consume: $context !== null, context: $context);

        return response()->json(['token' => $setup->issue($actor, $user, $schoolId)])
            ->header('Cache-Control', 'private, no-store');
    }

    public function updateUser(UserUpdateUserRequest $request, UserService $service)
    {
        if (! $auth_user = $this->userHasRole(['super_admin', 'admin'])) {
            abort(403, 'Sie haben keine Berechtigung');
        }
        $validated = $request->validated();

        $user = $service->update($validated, $auth_user, $request, UserAdministrationSchool::resolve($request, $auth_user));

        return response()->json(new UserResource($user), 200);
    }

    public function storeUser(UserStoreUserRequest $request, UserService $service)
    {
        if (! $auth_user = $this->userHasRole(['super_admin', 'admin'])) {
            abort(403, 'Sie haben keine Berechtigung');
        }
        $validated = $request->validated();

        $user = $service->store(UserAdministrationSchool::resolve($request, $auth_user), $validated, $auth_user, $request);

        return response()->json(new UserResource($user), 200);
    }

    public function deleteUsers(UserDeleteUsersRequest $request, UserService $service)
    {
        if (! $auth_user = $this->userHasRole(['super_admin', 'admin'])) {
            abort(403, 'Sie haben keine Berechtigung');
        }

        $validated = $request->validated();
        $service->delete($auth_user, $validated['data'], $request, UserAdministrationSchool::resolve($request, $auth_user));

        return response()->noContent();
    }

    public function markAccountStatus(Request $request, UserService $accounts): JsonResponse
    {
        if (! $auth_user = $this->userHasRole(['super_admin', 'admin'])) {
            abort(403, 'Sie haben keine Berechtigung');
        }

        $validated = $request->validate([
            'user_ids' => ['required', 'array', 'list', 'min:1', 'max:100'],
            'user_ids.*' => ['required', 'integer', 'min:1'],
            'field' => ['required', 'in:confirmed_at,verification_link'],
            'reason' => ['required', 'string', 'min:8', 'max:500'],
        ]);
        $schoolId = UserAdministrationSchool::resolve($request, $auth_user);
        $context = UserService::accountSelection($validated['user_ids']) + [
            'field' => $validated['field'], 'reason' => $validated['reason'],
        ] + UserAdministrationSchool::context($auth_user, $schoolId);
        $users = DB::transaction(function () use ($request, $auth_user, $context, $accounts, $schoolId) {
            $users = User::query()->where('school_id', $schoolId)->whereIn('id', $context['ids'])
                ->orderBy('id')->lockForUpdate()->get();
            abort_unless($users->count() === count($context['ids']), 404);
            foreach ($users as $user) {
                Gate::forUser($auth_user)->authorize('updateManagedAccount', [$user, $schoolId]);
            }

            $this->profileSecurity->assertConfirmed($request, $auth_user, ProfileSecurityConfirmation::ADMIN_ACCOUNT_APPROVAL,
                consume: true, context: $context);

            foreach ($users as $user) {
                if ($context['field'] === 'verification_link') {
                    if ($user->hasVerifiedEmail() || $user->isExplicitlyInactive() || blank($user->email)) {
                        continue;
                    }
                    $accounts->recordSecurityEvent($auth_user, 'verification_link_requested', $user->id,
                        ['email_verified' => false], ['reason' => $context['reason']], $schoolId);
                    DB::afterCommit(fn () => $accounts->resendUnverifiedEmailForUser($user->id, $user->school_id, $user->email));
                } elseif ($user->confirmed_at === null) {
                    $user->forceFill(['confirmed_at' => now()])->save();
                    $accounts->recordSecurityEvent($auth_user, 'account_approved', $user->id,
                        ['confirmed_at' => null], ['confirmed_at' => (string) $user->confirmed_at, 'reason' => $context['reason']], $schoolId);
                }
            }

            return $users;
        });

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

        unset($validated['is_confirmed'], $validated['is_verified']);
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
                'password_requires_security_confirmation' => app(AdminService::class)->profilePasswordRequiresConfirmation($user),
            ])->header('Cache-Control', 'no-store');
        }

        $details = $request->user()->hasAnyRole(['admin', 'super_admin'])
            ? UserListResource::make($user)
            : $user->only(['id', 'first_name', 'last_name', 'schoolclass']);

        return response()->json($details)->header('Cache-Control', 'no-store');
    }

    public function update(UpdateUserRequest $request, User $user, UserService $service)
    {
        $this->ensureUserBelongsToSchool($request->user(), $user);
        $validated = $request->validated();
        Gate::authorize('update', [$user, $validated['email']]);

        unset($validated['is_confirmed'], $validated['is_verified']);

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
            abort_if($target->hasDependencies(), 403, 'Benutzer kann nicht gelöscht werden, da noch Abhängigkeiten bestehen.');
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

    public function updateWithCode(UpdateUserWithCodeRequest $request, AdminEmailCodes $codes, UserService $users, ImpersonationSession $mfa)
    {
        $actor = $this->authorizedProfileUser();
        $validated = $request->validated();
        abort_unless($actor && (int) $validated['id'] === $actor->id, 403, 'Sie können nur Ihr eigenes Profil bearbeiten.');

        $change = DB::transaction(function () use ($request, $actor, $validated, $codes, $users): ?array {
            $user = User::whereKey($actor->id)->where('school_id', $actor->school_id)->lockForUpdate()->firstOrFail();
            $this->profileSecurity->assertConfirmed($request, $user, ProfileSecurityConfirmation::EMAIL);
            abort_unless($users->isEmailInSchoolAvailable($user->school_id, $validated['email']), 422, 'Diese E-Mail-Adresse wird bereits verwendet.');
            if (! $codes->verify($user, AdminEmailCodePurpose::ProfileEmail, $validated['email'], $validated['token_2fa'])) {
                return null;
            }

            $previous = clone $user;
            $user->fill($request->safe()->only(['last_name', 'first_name', 'email']));
            $users->revokeAfterEmailChange($user, verified: true);

            return [$previous, $user];
        });

        abort_unless($change, 401, 'Der Code ist falsch oder abgelaufen.');
        [$previous, $user] = $change;
        $session = $request->session();
        $mfa->rebindMfaAfterEmailChange($session, $previous, $user);
        $session->regenerate(true);
        $session->put($user->authSessionKey('web'), $user->auth_session_version);
        ProfileSecurityConfirmation::clear($session);
        Auth::guard('web')->setUser($user);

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

            $hasPassword = $user->getAuthPassword() !== null;
            if (! $hasPassword || ! $adminService->profilePasswordRequiresConfirmation($user)) {
                abort_if(! $hasPassword && $user->requiresAuthenticator(), 428, 'Wenden Sie sich für die Kontoeinrichtung an die zuständige Administration.');
                $adminService->sendEmailCode(
                    $user, $hasPassword ? AdminEmailCodePurpose::ProfilePasswordChange : AdminEmailCodePurpose::ProfilePassword,
                    $user->email, $hasPassword ? 'Code für Kennwortänderung' : 'Code für Kennwort-Einrichtung',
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

        $adminService->finishPasswordChange($adminService->setPasswordWithCode($request, $user, $request->validated(), fromProfile: true));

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
        app(UserService::class)->resendUnverifiedEmail((int) $validated['school_id'], $validated['email']);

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
            'user_id' => ['nullable', 'integer', 'min:1'],
            'user_ids' => ['nullable', 'array', 'min:1'],
            'user_ids.*' => ['integer', 'min:1'],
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

        $schoolId = null;
        $usersQuery = User::whereIn('id', $userIds);
        if ($request->has('school_id') || ! $auth_user->hasRole('super_admin')) {
            $schoolId = UserAdministrationSchool::resolve($request, $auth_user);
            $usersQuery->where('school_id', $schoolId);
        }

        $forceActive = isset($validated['is_active']) ? (bool) $validated['is_active'] : null;
        $context = UserService::accountSelection($userIds->all()) + ['active' => $forceActive]
            + ($schoolId === null ? [] : UserAdministrationSchool::context($auth_user, $schoolId));
        [$users, $changed] = DB::transaction(function () use ($usersQuery, $userIds, $forceActive, $request, $auth_user, $accounts, $context): array {
            $users = $usersQuery->orderBy('id')->lockForUpdate()->get();
            if ($users->count() !== $userIds->count()) {
                abort(403, 'Mindestens ein Benutzer wurde nicht gefunden oder gehört nicht zu deiner Schule.');
            }

            foreach ($users as $user) {
                Gate::forUser($auth_user)->authorize('updateManagedAccount', [$user, (int) $user->school_id]);
                $newState = $forceActive ?? ! $user->is_active;
                abort_if(! $newState && $user->hasAnyRole(['super_admin', 'admin']), 403,
                    'Der Super-Admin oder Admin kann nicht deaktiviert werden');
            }
            $this->profileSecurity->assertConfirmed($request, $auth_user, ProfileSecurityConfirmation::ADMIN_ACCOUNT_STATUS,
                consume: true, context: $context);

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
