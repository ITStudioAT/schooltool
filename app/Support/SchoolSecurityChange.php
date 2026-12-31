<?php

namespace App\Support;

use App\Models\User;
use App\Services\ProfileSecurityConfirmation;
use App\Services\UserService;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

final class SchoolSecurityChange
{
    public const ADMIN_ROLES = ['super_admin', 'admin', ...User::SPECIALIST_ADMIN_ROLES];

    public const LICENCE_ASSIGNABLE_ROLES = ['user', 'student', 'register_user', 'lunch_candidate', 'lunch_user', 'studentstimetables_user'];

    public static function licenceRoleConfirmation(Request $request, User $actor): array
    {
        abort_unless($actor->hasRole('super_admin'), 403);
        $input = $request->validate([
            'target_id' => ['required', 'integer', 'min:1'],
            'context' => ['required', 'array:licence_id,school_id,role_names,managed_roles'],
            'context.licence_id' => ['required', 'integer', 'min:1'],
            ...self::prefixed('context.', self::licenceRoleRules()),
        ])['context'];

        return self::licenceRoleContext((int) $input['licence_id'], $input);
    }

    public static function licenceRoleRules(): array
    {
        return [
            'school_id' => ['required', 'integer', 'min:1'],
            'role_names' => ['present', 'array', 'list', 'max:'.count(self::LICENCE_ASSIGNABLE_ROLES)],
            'role_names.*' => ['required', 'string', 'distinct', Rule::in(self::LICENCE_ASSIGNABLE_ROLES)],
            'managed_roles' => ['present', 'array', 'list', 'max:'.count(self::LICENCE_ASSIGNABLE_ROLES)],
            'managed_roles.*' => ['required', 'string', 'distinct', Rule::in(self::LICENCE_ASSIGNABLE_ROLES)],
        ];
    }

    public static function licenceRoleContext(int $licenceId, array $input): array
    {
        return [
            'licence_id' => $licenceId,
            'school_id' => (int) $input['school_id'],
            'role_names' => self::sortedRoles($input['role_names']),
            'managed_roles' => self::sortedRoles($input['managed_roles']),
        ];
    }

    public static function confirmationContext(Request $request, User $actor, string $purpose): array
    {
        abort_unless($actor->hasRole('super_admin'), 403);
        $action = $request->input('context.action');
        if ($purpose === ProfileSecurityConfirmation::SCHOOL_DELETION) {
            $input = $request->validate([
                'target_id' => ['prohibited'],
                'context' => ['required', 'array:action,ids,preview'],
                ...self::prefixed('context.', self::lifecycleRules()),
            ])['context'];

            return self::lifecycle($input);
        }

        if ($action === 'create-school') {
            $input = $request->validate([
                'target_id' => ['prohibited'],
                'context' => ['required', 'array:action,data'],
                'context.data' => ['required', 'array:long_name,short_name,email,upload_file,color,is_selectable,initial_licence'],
                ...self::prefixed('context.data.', self::createSchoolRules()),
            ])['context'];

            return self::schoolCreation($input['data']);
        }

        $creating = $action === 'create';
        $input = $request->validate([
            'target_id' => $creating ? ['prohibited'] : ['required', 'integer', 'min:1'],
            'context' => ['required', $creating
                ? 'array:action,school_id,schoolyear_id,data,roles'
                : 'array:action,school_id,account_email,roles'],
            'context.action' => ['required', Rule::in(['create', 'revoke', 'delete'])],
            ...self::prefixed('context.', $creating ? self::createAdminRules() : self::removeAdminRules()),
        ])['context'];

        return $creating ? self::adminCreation($input) : self::adminRemoval($input);
    }

    public static function createAdminRules(): array
    {
        return [
            'school_id' => ['required', 'integer', 'min:1'],
            'schoolyear_id' => ['required', 'integer', 'min:1'],
            'data' => ['required', 'array:last_name,first_name,email'],
            'data.last_name' => ['required', 'string', 'max:255'],
            'data.first_name' => ['nullable', 'string', 'max:255'],
            'data.email' => ['required', 'email', 'max:255'],
            'roles' => ['required', 'array', 'list', 'min:1', 'max:'.count(self::ADMIN_ROLES)],
            'roles.*' => ['required', 'string', 'distinct', Rule::in(self::ADMIN_ROLES)],
        ];
    }

    public static function createSchoolRules(): array
    {
        return [
            'long_name' => ['required', 'string', 'max:255'],
            'short_name' => ['required', 'string', 'max:255'],
            'email' => ['required', 'string', 'email', 'max:255'],
            'upload_file' => ['nullable', 'string', 'max:255'],
            'color' => ['sometimes', 'string', 'regex:/^#[0-9A-Fa-f]{6}$/'],
            'is_selectable' => ['boolean'],
            'initial_licence' => ['sometimes', 'required', 'array:licence_id,valid_until', 'required_array_keys:licence_id'],
            'initial_licence.licence_id' => ['integer', 'exists:licences,id'],
            'initial_licence.valid_until' => ['nullable', 'date_format:Y-m-d'],
        ];
    }

    public static function schoolCreation(array $input): array
    {
        return [
            'action' => 'create-school',
            'data' => [
                'long_name' => $input['long_name'],
                'short_name' => $input['short_name'],
                'email' => $input['email'],
                'upload_file' => $input['upload_file'] ?? null,
                ...isset($input['color']) ? ['color' => $input['color']] : [],
                ...isset($input['is_selectable']) ? ['is_selectable' => (bool) $input['is_selectable']] : [],
                ...isset($input['initial_licence']) ? ['initial_licence' => [
                    'licence_id' => (int) $input['initial_licence']['licence_id'],
                    'valid_until' => $input['initial_licence']['valid_until'] ?? null,
                ]] : [],
            ],
            'admin' => self::bootstrapAdmin(),
        ];
    }

    public static function bootstrapAdmin(): array
    {
        return [
            'last_name' => config('schooltool.sa_last_name') ?: 'Kron',
            'first_name' => config('schooltool.sa_first_name') ?: 'Günther',
            'email' => config('schooltool.sa_email') ?: 'kron@naturwelt.at',
        ];
    }

    public static function removeAdminRules(): array
    {
        return [
            'school_id' => ['required', 'integer', 'min:1'],
            'account_email' => ['present', 'nullable', 'string', 'max:255'],
            'roles' => ['required', 'array', 'list', 'min:1', 'max:50'],
            'roles.*' => ['required', 'string', 'distinct', 'max:255'],
        ];
    }

    public static function lifecycleRules(bool $requiresPreview = true): array
    {
        return [
            'action' => ['required', Rule::in(['archive', 'restore'])],
            'ids' => ['required', 'array', 'list', 'min:1', 'max:100'],
            'ids.*' => ['required', 'integer', 'distinct', 'min:1'],
            'preview' => $requiresPreview ? ['required', 'regex:/\A[a-f0-9]{64}\z/'] : ['prohibited'],
        ];
    }

    public static function adminCreation(array $input): array
    {
        return [
            'action' => 'create',
            'school_id' => (int) $input['school_id'],
            'schoolyear_id' => (int) $input['schoolyear_id'],
            'data' => [
                'last_name' => $input['data']['last_name'],
                'first_name' => $input['data']['first_name'] ?? null,
                'email' => $input['data']['email'],
            ],
            'roles' => self::sortedRoles($input['roles']),
        ];
    }

    public static function adminRemoval(array $input): array
    {
        return [
            'action' => $input['action'],
            'school_id' => (int) $input['school_id'],
            'account_email' => $input['account_email'],
            'roles' => self::sortedRoles($input['roles']),
        ];
    }

    public static function lifecycle(array $input): array
    {
        return ['action' => $input['action']] + UserService::accountSelection($input['ids'])
            + (isset($input['preview']) ? ['preview' => $input['preview']] : []);
    }

    private static function sortedRoles(array $roles): array
    {
        sort($roles, SORT_STRING);

        return $roles;
    }

    private static function prefixed(string $prefix, array $rules): array
    {
        $prefixed = [];
        foreach ($rules as $field => $rule) {
            $prefixed[$prefix.$field] = $rule;
        }

        return $prefixed;
    }
}
