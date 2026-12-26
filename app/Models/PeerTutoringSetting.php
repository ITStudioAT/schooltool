<?php

namespace App\Models;

use App\Services\SchoolToolModuleStatusService;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Schema;

class PeerTutoringSetting extends Model
{
    protected $primaryKey = 'school_id';

    public $incrementing = false;

    protected $fillable = ['school_id', 'enabled', 'login_required'];

    protected function casts(): array
    {
        return ['enabled' => 'boolean', 'login_required' => 'boolean'];
    }

    public static function hasActiveGuardian(int $schoolId): bool
    {
        return User::bySchoolAndRole($schoolId, 'tutoring_admin')->where('is_active', true)->exists();
    }

    public static function availableFor(int $schoolId): bool
    {
        return static::forBoard($schoolId) !== null && School::selectables()->whereKey($schoolId)->exists();
    }

    public static function forBoard(int $schoolId, bool $lock = false): ?self
    {
        if (! app(SchoolToolModuleStatusService::class)->versionFourFeatures()['tutoring_dashboard']
            || ! Schema::hasTable('peer_tutoring_settings')) {
            return null;
        }

        $settings = static::query()->where('enabled', true)
            ->when($lock, fn ($query) => $query->sharedLock())
            ->find($schoolId);

        return $settings && static::hasActiveGuardian($schoolId) ? $settings : null;
    }
}
