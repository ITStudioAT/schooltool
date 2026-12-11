<?php

namespace App\Services;

use App\Models\QueueTest;
use App\Models\School;
use App\Models\User;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Storage;
use Spatie\Permission\Models\Role;

class InstallUpdateService
{
    public function createRoles($roles)
    {
        foreach ($roles as $role) {
            Role::firstOrCreate(['name' => $role, 'guard_name' => 'web']);
        }
    }

    public function clearModels()
    {
        //
        QueueTest::query()->delete();
    }

    public function clearDebugbar()
    {
        $debugbarPath = storage_path('debugbar');

        if (File::exists($debugbarPath)) {
            File::cleanDirectory($debugbarPath);  // empty everything inside
        }
    }

    /**
     * @return array{restaurant_confirmed_backfilled: int, lunch_user_roles_assigned: int, lunch_candidate_roles_removed: int}
     */
    public function normalizeRestaurantUserRoles(): array
    {
        $summary = [
            'restaurant_confirmed_backfilled' => 0,
            'lunch_user_roles_assigned' => 0,
            'lunch_candidate_roles_removed' => 0,
        ];

        User::query()
            ->with('roles')
            ->whereHas('roles', function ($query): void {
                $query->whereIn('name', ['lunch_user', 'lunch_candidate']);
            })
            ->orderBy('id')
            ->chunkById(200, function ($users) use (&$summary): void {
                foreach ($users as $user) {
                    $hasLunchUserRole = $user->hasRole('lunch_user');
                    $hasLunchCandidateRole = $user->hasRole('lunch_candidate');

                    if ($hasLunchUserRole && ! $user->restaurant_confirmed_at) {
                        $user->restaurant_confirmed_at = now();
                        $user->save();
                        $summary['restaurant_confirmed_backfilled']++;
                    }

                    if (! $user->restaurant_confirmed_at) {
                        continue;
                    }

                    if (! $hasLunchUserRole) {
                        $user->assignRole('lunch_user');
                        $summary['lunch_user_roles_assigned']++;
                    }

                    if ($hasLunchCandidateRole) {
                        $user->removeRole('lunch_candidate');
                        $summary['lunch_candidate_roles_removed']++;
                    }
                }
            });

        return $summary;
    }

    /** @return list<int> */
    public function checkSuperAdmins(): array
    {
        return School::query()
            ->whereDoesntHave('users.roles', fn ($query) => $query->where('name', 'super_admin')->where('guard_name', 'web'))
            ->orderBy('id')->pluck('id')->all();
    }

    public function findOrCreateFolders(): void
    {
        $disk = Storage::disk('local');
        foreach (School::query()->pluck('id') as $schoolId) {
            foreach (['temp', 'excel', 'pdf'] as $directory) {
                $path = "{$schoolId}/{$directory}";
                if (! $disk->directoryExists($path)) {
                    $disk->makeDirectory($path);
                }
            }
        }

        $path = 'images'; // relative to storage/app/public
        if (! Storage::disk('public')->exists($path)) {
            Storage::disk('public')->makeDirectory($path);
        }

        $path = 'images/logos'; // relative to storage/app/public
        if (! Storage::disk('public')->exists($path)) {
            Storage::disk('public')->makeDirectory($path);
        }
    }

    /**
     * @return array{orphans: list<string>, quarantined: list<string>, retained: list<string>, restored: list<string>, failed: list<string>}
     */
    public function pruneOrphanPrivateSchoolFolders(bool $apply = true): array
    {
        return app(SchoolFolderQuarantine::class)->scan($apply);
    }
}
