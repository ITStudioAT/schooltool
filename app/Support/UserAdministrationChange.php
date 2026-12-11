<?php

namespace App\Support;

use App\Models\User;
use App\Services\UserService;
use Illuminate\Http\Request;

final class UserAdministrationChange
{
    public static function fromRequest(Request $request, User $actor): array
    {
        $input = $request->validate([
            'target_id' => ['prohibited'],
            'context' => ['required', 'array:action,id,email,roles,ids,role_ids,school_id'],
            'context.school_id' => ['prohibited_unless:context.action,create,update', 'nullable', 'integer', 'min:1'],
            'context.action' => ['required', 'in:create,update,profile,roles,bulk-roles'],
            'context.id' => ['required_if:context.action,update,profile,roles', 'integer', 'min:1'],
            'context.email' => ['required_if:context.action,create,update,profile', 'string', 'max:255'],
            'context.roles' => ['sometimes', 'array', 'list'],
            'context.ids' => ['required_if:context.action,bulk-roles', 'array', 'list'],
            'context.ids.*' => ['required', 'integer', 'min:1'],
            'context.role_ids' => ['required_if:context.action,bulk-roles', 'array', 'list'],
            'context.role_ids.*' => ['required', 'array:id,role_check'],
            'context.role_ids.*.id' => ['required', 'integer', 'min:1'],
            'context.role_ids.*.role_check' => ['required', 'integer', 'in:1,2'],
        ])['context'];

        match ($input['action']) {
            'create', 'update' => $request->validate([
                'context.roles.*' => ['required', 'array:name,checked'],
                'context.roles.*.name' => ['required', 'string', 'max:255'],
                'context.roles.*.checked' => ['required', 'boolean'],
            ]),
            'roles' => $request->validate(['context.roles.*' => ['required', 'string', 'max:255']]),
            default => null,
        };

        $context = match ($input['action']) {
            'create', 'update' => self::account($input['action'], $input['email'], $input['roles'] ?? [], (int) ($input['id'] ?? 0)),
            'profile' => self::account('profile', $input['email'], id: (int) $input['id']),
            'roles' => self::roles((int) $input['id'], $input['roles'] ?? []),
            'bulk-roles' => self::bulkRoles($input['ids'], $input['role_ids']),
        };

        return isset($input['school_id'])
            ? $context + UserAdministrationSchool::context($actor, UserAdministrationSchool::resolve($request, $actor, 'context.school_id'))
            : $context;
    }

    public static function account(string $action, string $email, array $roles = [], int $id = 0): array
    {
        return [
            'action' => $action,
            'id' => $id,
            'email' => $email,
            'roles' => array_values(array_map(fn (array $role): array => [
                'name' => $role['name'],
                'checked' => (bool) ($role['checked'] ?? false),
            ], $roles)),
        ];
    }

    public static function roles(int $id, array $roles): array
    {
        $roles = array_values(array_unique($roles));
        sort($roles, SORT_STRING);

        return ['action' => 'roles', 'id' => $id, 'roles' => $roles];
    }

    public static function bulkRoles(array $ids, array $roles): array
    {
        return ['action' => 'bulk-roles'] + UserService::accountSelection($ids) + [
            'role_ids' => array_values(array_map(fn (array $role): array => [
                'id' => (int) $role['id'],
                'role_check' => (int) $role['role_check'],
            ], $roles)),
        ];
    }
}
