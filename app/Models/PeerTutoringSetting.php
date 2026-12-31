<?php

namespace App\Models;

use App\Services\LicenceService;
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

    public static function availableFor(?School $school, ?User $user = null): bool
    {
        return $school !== null && static::forBoard($school, user: $user) !== null;
    }

    public static function forBoard(School $school, bool $lock = false, ?User $user = null): ?self
    {
        $modules = app(SchoolToolModuleStatusService::class);
        $decision = $modules->rolloutDecision('tutoring_dashboard', $user, $user?->selectedSchool);
        if (! $school->is_selectable
            || $school->trashed()
            || ($decision === true && $user && $modules->isPilotRollout('tutoring_dashboard') && (int) $user->school_id !== $school->id)
            || ! ($decision ?? $modules->versionFourFeatures()['tutoring_dashboard'])
            || ! app(LicenceService::class)->isLicenceValid($school, LicenceModule::PEER_TUTORING)
            || ! Schema::hasTable('peer_tutoring_settings')) {
            return null;
        }

        $settings = static::query()->where('enabled', true)
            ->when($lock, fn ($query) => $query->sharedLock())
            ->find($school->id);

        return $settings && static::hasActiveGuardian($school->id) ? $settings : null;
    }
}
