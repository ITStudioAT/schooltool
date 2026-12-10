<?php

// app/Models/Role.php

namespace App\Models;

use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Relations\MorphToMany;
use Illuminate\Support\Carbon;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role as SpatieRole;

/**
 * @property int $id
 * @property bool $is_admin
 * @property string $name
 * @property string $guard_name
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read Collection<int, Permission> $permissions
 * @property-read int|null $permissions_count
 * @property-read Collection<int, User> $users
 * @property-read int|null $users_count
 *
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Role newModelQuery()
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Role newQuery()
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Role permission($permissions, $without = false)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Role query()
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Role whereCreatedAt($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Role whereGuardName($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Role whereId($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Role whereName($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Role whereUpdatedAt($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Role withoutPermission($permissions)
 *
 * @mixin IdeHelperRole
 * @mixin \Eloquent
 */
class Role extends SpatieRole
{
    public const PROVISIONED_NAMES = [
        'super_admin', 'admin', 'register_admin', 'register_user', 'teacher',
        'lunch_admin', 'lunch_candidate', 'lunch_user', 'teaching_admin',
        'materials_admin', 'student', 'materials_moderator', 'aba_teacher',
        'studentstimetables_admin', 'studentstimetables_moderator', 'studentstimetables_user', 'Director',
    ];

    public static function isSystemName(string $name): bool
    {
        return in_array(strtolower(trim($name)), ['user', 'tutoring_admin', ...array_map(strtolower(...), self::PROVISIONED_NAMES)], true);
    }

    public static function catalogChangeContext(string $action, string $name, bool $isAdmin): array
    {
        return ['action' => $action, 'name' => $name, 'is_admin' => $isAdmin];
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'is_admin' => 'boolean',
        ];
    }

    public function users(): MorphToMany
    {
        // 'model' ist der Morph-Name in Spaties Tabelle model_has_roles
        return $this->morphedByMany(User::class, 'model', 'model_has_roles', 'role_id', 'model_id');
    }

    public function shouldDelete(): bool
    {

        // Irgend ein User hat die Rolle noch zugeordnet
        if ($this->users()->exists()) {
            return false;
        }

        if (self::isSystemName($this->name)) {
            return false;
        }

        $this->delete();

        return true;
    }
}
