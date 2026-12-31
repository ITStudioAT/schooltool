<?php

namespace App\Services\Teaching;

use App\Models\User;
use App\Services\AccessScopeService;
use App\Services\HopperAuthentication;
use App\Services\ImpersonationSession;
use App\Services\LicenceService;
use App\Services\SchoolToolModuleStatusService;
use App\Services\UserHopperService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Validation\ValidationException;

class TeachingToolsSchoolScope
{
    public function __construct(
        private UserHopperService $hopper,
        private AccessScopeService $access,
        private SchoolToolModuleStatusService $modules,
        private LicenceService $licences,
    ) {}

    /** @return list<array{id: int, name: string, can_target: bool}> */
    public function schools(User $active): array
    {
        return $this->accounts($active)->groupBy('school_id')->map(function (Collection $accounts) use ($active): array {
            $school = $accounts->first()->selectedSchool;

            return [
                'id' => (int) $school->id,
                'name' => $school->long_name ?: $school->short_name,
                'can_target' => (int) $school->id === (int) $active->school_id || $accounts->count() === 1,
            ];
        })->values()->all();
    }

    /** @return Collection<int, User> */
    public function selected(Request $request, User $active): Collection
    {
        $data = $request->validate([
            'school_scope' => ['sometimes', 'in:all,selected'],
            'school_ids' => ['required_if:school_scope,selected', 'prohibited_unless:school_scope,selected', 'array', 'list', 'min:1', 'max:100'],
            'school_ids.*' => ['required', 'integer', 'min:1', 'distinct'],
        ]);
        if (! isset($data['school_scope'])) {
            return collect([$active]);
        }

        $accounts = $this->accounts($active);
        if ($data['school_scope'] === 'all') {
            return $accounts;
        }

        $schoolIds = collect($data['school_ids'])->map(fn ($id): int => (int) $id);
        if ($schoolIds->diff($accounts->pluck('school_id'))->isNotEmpty()) {
            throw ValidationException::withMessages(['school_ids' => 'Mindestens eine ausgewählte Schule ist für Unterricht Tools nicht zugänglich.']);
        }

        return $accounts->whereIn('school_id', $schoolIds);
    }

    public function target(Request $request, User $active, string $field = 'school_id'): User
    {
        $data = $request->validate([$field => ['sometimes', 'required', 'integer', 'min:1']]);
        $schoolId = (int) ($data[$field] ?? $active->school_id);
        if ($schoolId === (int) $active->school_id) {
            return $active;
        }

        $accounts = $this->accounts($active)->where('school_id', $schoolId);
        if ($accounts->count() !== 1) {
            throw ValidationException::withMessages([$field => $accounts->isEmpty()
                ? 'Diese Zielschule ist für Unterricht Tools nicht zugänglich.'
                : 'Für diese Zielschule sind mehrere Konten verknüpft. Wechseln Sie zuerst zum gewünschten Konto.']);
        }

        return $accounts->first();
    }

    /** @return Collection<int, User> */
    public function linkedTimetableAccounts(Request $request, User $active, HopperAuthentication $authentication, ImpersonationSession $security): Collection
    {
        $authentication->authorizeBrowser($request, $active);
        $data = $request->validate([
            'school_scope' => ['required', 'in:selected'],
            'school_ids' => ['required', 'array', 'list', 'size:1'],
            'school_ids.0' => ['required', 'integer', 'min:1'],
        ]);
        $schoolId = (int) $data['school_ids'][0];
        $accounts = $this->teachingAccounts($this->hopper->verifiedLinkedAccounts($active))
            ->where('school_id', $schoolId);

        if ($schoolId === (int) $active->school_id || $accounts->isEmpty()) {
            throw ValidationException::withMessages(['school_ids' => 'Für diese Schule ist kein bestätigtes Hopp-Konto mit Zugriff auf das Lehrertool verfügbar.']);
        }

        if ($accounts->contains(fn (User $account): bool => $account->needsAuthenticatorSession())
            && ! $this->hasActiveTimetableProof($request, $active, $security)) {
            throw new HttpResponseException(response()->json(['code' => 'linked_timetable_confirmation_required'], 403));
        }

        return $accounts;
    }

    /** @return array{Collection<int, User>, list<string>} */
    public function calendarTimetableAccounts(Request $request, User $active, HopperAuthentication $authentication, ImpersonationSession $security): array
    {
        $request->validate(['school_ids' => ['prohibited']]);
        if (! $authentication->isAuthorizedBrowser($request, $active)) {
            return [collect([$active]), []];
        }

        $linked = $this->teachingAccounts($this->hopper->verifiedLinkedAccounts($active));
        if ($linked->isEmpty()) {
            return [collect([$active]), []];
        }

        $hasActiveProof = $this->hasActiveTimetableProof($request, $active, $security);
        [$allowed, $awaiting] = $linked->partition(fn (User $account): bool => ! $account->needsAuthenticatorSession() || $hasActiveProof);

        return [
            $allowed->prepend($active)->values(),
            $awaiting->unique('school_id')
                ->map(fn (User $account): string => $account->selectedSchool->long_name ?: $account->selectedSchool->short_name)
                ->values()
                ->all(),
        ];
    }

    private function hasActiveTimetableProof(Request $request, User $active, ImpersonationSession $security): bool
    {
        return $security->authorizePrivilegedSession($request->session(), $active)
            || $security->authorizeAdminPasswordSession($request->session(), $active);
    }

    public function owner(User $active, int $schoolId, int $ownerId): User
    {
        if ($ownerId === (int) $active->id && $schoolId === (int) $active->school_id) {
            return $active;
        }

        $owner = $this->accounts($active)->first(fn (User $account): bool => (int) $account->id === $ownerId
            && (int) $account->school_id === $schoolId);
        abort_unless($owner, 404);

        return $owner;
    }

    /** @param Collection<int, User> $accounts */
    public function constrain(Builder $query, Collection $accounts, string $ownerColumn): void
    {
        $query->where(function (Builder $query) use ($accounts, $ownerColumn): void {
            foreach ($accounts->groupBy('school_id') as $schoolId => $schoolAccounts) {
                $query->orWhere(fn (Builder $schoolQuery) => $schoolQuery->where('school_id', $schoolId)
                    ->whereIn($ownerColumn, $schoolAccounts->pluck('id')));
            }
        });
    }

    /** @return Collection<int, User> */
    private function accounts(User $active): Collection
    {
        return $this->teachingAccounts($this->hopper->switchableAccountUsers($active, request()))
            ->prepend($active)->unique('id')->values();
    }

    /** @param Collection<int, User> $accounts */
    private function teachingAccounts(Collection $accounts): Collection
    {
        $roles = $this->access->roleNamesForScope('teaching_access');

        return $accounts->filter(fn (User $account): bool => $account->selectedSchool !== null
                && $account->hasAnyRole($roles)
                && $this->modules->adminVisibleForModule('teaching', $account->selectedSchool, $account)
                && $this->licences->toolAccessStatusForUser($account, $account->selectedSchool, 'Lehrertool', $roles) === 'active');

    }
}
