<?php

namespace App\Services\NumberSystems;

use App\Models\NumberSystemGameGuest;
use App\Models\NumberSystemGameRun;
use App\Models\NumberSystemGameSession;
use App\Models\User;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class NumberSystemPresence
{
    private const GUEST_IDLE_MINUTES = 5;

    public const TEAM_CAPACITY = 4;

    public function teamOccupancy(NumberSystemGameRun $run): int
    {
        return $run->members()->count()
            + (Schema::hasTable('number_system_game_guests')
                ? $run->guests()->where('last_seen_at', '>', now()->subMinutes(self::GUEST_IDLE_MINUTES))->count()
                : 0);
    }

    /** @return Collection<int, User|NumberSystemGameGuest> */
    public function activeTeamMembers(NumberSystemGameRun $run): Collection
    {
        $cutoff = now()->subMinutes(self::GUEST_IDLE_MINUTES);

        return $run->participants()->filter(fn (User|NumberSystemGameGuest $member): bool => $member instanceof User
            || $member->last_seen_at?->greaterThan($cutoff) === true)->values();
    }

    public function record(NumberSystemGameRun $run, User|NumberSystemGameGuest $student): bool
    {
        app(NumberSystemGameService::class)->authorizeRun($student, $run);
        if ($student instanceof NumberSystemGameGuest) {
            return DB::transaction(function () use ($run, $student): bool {
                $session = NumberSystemGameSession::query()->lockForUpdate()->findOrFail($student->session_id);
                if ($session->status === 'ended') {
                    return false;
                }

                $guest = NumberSystemGameGuest::query()->findOrFail($student->id);
                $cutoff = now()->subMinutes(self::GUEST_IDLE_MINUTES);
                if (! $guest->last_seen_at || $guest->last_seen_at->lessThanOrEqualTo($cutoff)) {
                    $occupied = NumberSystemGameGuest::query()->where('session_id', $session->id)
                        ->where('last_seen_at', '>', $cutoff)->count();
                    abort_if($occupied >= (int) config('schooltool.number_system_guest_limit', 80),
                        429, 'Diese Runde hat bereits die maximale Zahl an aktiven Gästen erreicht.');
                    abort_if($session->mode === 'teams' && $this->teamOccupancy($run) >= self::TEAM_CAPACITY,
                        422, 'Dieses Team ist vollständig (maximal vier Personen).');
                }

                return $guest->update(['last_seen_at' => now()]);
            }, 3);
        }
        if (! Schema::hasColumn('number_system_game_members', 'last_seen_at')) {
            return false;
        }
        DB::table('number_system_game_members')->where('run_id', $run->id)->where('user_id', $student->id)->update(['last_seen_at' => now()]);

        return true;
    }

    /** @return array<int, ?string> */
    public function snapshot(NumberSystemGameSession $session): array
    {
        return Schema::hasColumn('number_system_game_members', 'last_seen_at')
            ? DB::table('number_system_game_members')->where('session_id', $session->id)->pluck('last_seen_at', 'user_id')->all() : [];
    }

    /** @param array<int, ?string> $seen */
    public function members(NumberSystemGameRun $run, array $seen): array
    {
        return $run->participants()->map(function (User|NumberSystemGameGuest $member) use ($seen): array {
            $at = $member instanceof NumberSystemGameGuest ? $member->last_seen_at : (isset($seen[$member->id]) ? Carbon::parse($seen[$member->id]) : null);
            $age = $at ? max(0, now()->getTimestamp() - $at->getTimestamp()) : null;

            return ['name' => trim($member->first_name.' '.$member->last_name), 'external' => $member instanceof NumberSystemGameGuest, 'last_seen_at' => $at?->toIso8601String(),
                'status' => $age === null ? 'unknown' : ($age <= 45 ? 'connected' : ($age <= 90 ? 'delayed' : 'disconnected'))];
        })->values()->all();
    }
}
