<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\PeerTutoringOffer;
use App\Models\PeerTutoringReport;
use App\Models\PeerTutoringSetting;
use App\Models\Role;
use App\Models\User;
use App\Services\LicenceService;
use App\Services\SchoolToolModuleStatusService;
use App\Services\UserService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;

class PeerTutoringAdminController extends Controller
{
    private const GUARDIAN = 'tutoring_admin';

    private const STAFF = ['teacher', 'teaching_admin', 'admin', 'super_admin'];

    public function index(Request $request, SchoolToolModuleStatusService $modules): JsonResponse
    {
        $actor = $request->user();
        $schoolId = $this->schoolId($actor);
        $settings = PeerTutoringSetting::find($schoolId);
        $canAssign = $actor->hasAnyRole(['admin', 'super_admin']);
        $hasGuardian = PeerTutoringSetting::hasActiveGuardian($schoolId);
        $openReports = fn ($query) => $query->where('school_id', $schoolId)->whereNull('resolved_at');

        $offers = PeerTutoringOffer::query()
            ->atSchool($schoolId)
            ->where(function (Builder $query) use ($openReports) {
                $query->where(fn (Builder $current) => $current->whereNull('closed_at')->where('expires_at', '>', now()))
                    ->orWhereNotNull('hidden_at')
                    ->orWhereHas('reports', $openReports);
            })
            ->with(['reports' => fn ($query) => $openReports($query)->oldest()])
            ->latest('id')
            ->get()
            ->map(fn (PeerTutoringOffer $offer) => [
                ...$offer->only(['id', 'subject', 'description', 'grades', 'price', 'availability', 'expires_at']),
                'hidden' => $offer->hidden_at !== null,
                'closed' => $offer->closed_at !== null,
                'expired' => $offer->expires_at->isPast(),
                'reports' => $offer->reports->map(fn (PeerTutoringReport $report) => $report->only(['id', 'reason', 'created_at'])),
            ]);

        return response()->json([
            'settings' => [
                'enabled' => $hasGuardian && $settings?->enabled,
                'login_required' => $settings?->login_required ?? true,
            ],
            'has_guardian' => $hasGuardian,
            'student_login_ready' => (bool) $actor->selectedSchool->schoolTool?->active_schoolyear_id
                && $actor->selectedSchool->is_selectable
                && $modules->allowsUserAccess($modules->userStatusForModule('teaching', $actor->selectedSchool, $actor))
                && app(LicenceService::class)->isLicenceValid($actor->selectedSchool, 'Lehrertool'),
            'can_assign' => $canAssign,
            'offers' => $offers,
            ...($canAssign ? $this->staff($actor) : ['guardians' => [], 'candidates' => []]),
        ])->header('Cache-Control', 'private, no-store');
    }

    public function settings(Request $request): Response
    {
        $schoolId = $this->schoolId($request->user());
        $validated = $request->validate([
            'enabled' => ['required', 'boolean'],
            'login_required' => ['required', 'boolean'],
        ]);

        DB::transaction(function () use ($schoolId, $validated): void {
            $settings = $this->lockSettings($schoolId);
            if ($validated['enabled'] && ! PeerTutoringSetting::hasActiveGuardian($schoolId)) {
                throw ValidationException::withMessages(['enabled' => 'Bitte zuerst eine aktive Nachhilfe-Betreuung festlegen.']);
            }
            $settings->update($validated);
        });

        return response()->noContent();
    }

    public function guardian(Request $request, int $guardianId, UserService $users): Response
    {
        $actor = $request->user();
        $schoolId = $this->schoolId($actor);
        abort_unless($actor->hasAnyRole(['admin', 'super_admin']), 403);
        $assigned = (bool) $request->validate(['assigned' => ['required', 'boolean']])['assigned'];

        DB::transaction(function () use ($schoolId, $actor, $guardianId, $assigned, $request, $users): void {
            $settings = $this->lockSettings($schoolId);
            $target = User::where('school_id', $schoolId)->lockForUpdate()->findOrFail($guardianId);
            Gate::forUser($actor)->authorize('update', $target);
            if ($assigned) {
                if (! $this->isEligible($target)) {
                    throw ValidationException::withMessages(['assigned' => 'Bitte eine aktive Lehrkraft oder eine Person aus der Schuladministration auswählen.']);
                }

                $role = $this->guardianRole();
                if (! $target->hasRole($role)) {
                    $before = $users->securityState($target);
                    $target->assignRole($role);
                    $users->finishAdministration($actor, $target, $before, emailChanged: false);
                }

                return;
            }

            $users->setNewUserRoles([$target->id], [
                ['id' => (int) $this->guardianRole()->id, 'role_check' => 2],
            ], $actor, $request);

            if (! PeerTutoringSetting::hasActiveGuardian($schoolId)) {
                $settings->update(['enabled' => false]);
            }
        });

        return response()->noContent();
    }

    public function moderate(Request $request, int $offer): Response
    {
        $schoolId = $this->schoolId($request->user());
        $hidden = (bool) $request->validate(['hidden' => ['required', 'boolean']])['hidden'];

        DB::transaction(function () use ($schoolId, $offer, $hidden): void {
            $this->lockSettings($schoolId);
            $target = PeerTutoringOffer::query()->atSchool($schoolId)->lockForUpdate()->findOrFail($offer);
            $target->hidden_at = $hidden ? ($target->hidden_at ?? now()) : null;
            $target->save();
        });

        return response()->noContent();
    }

    public function resolve(Request $request, int $report): Response
    {
        $schoolId = $this->schoolId($request->user());
        DB::transaction(function () use ($schoolId, $report): void {
            $this->lockSettings($schoolId);
            $target = PeerTutoringReport::where('school_id', $schoolId)
                ->whereHas('offer', fn (Builder $query) => $query->atSchool($schoolId))
                ->lockForUpdate()
                ->findOrFail($report);
            $target->resolved_at ??= now();
            $target->save();
        });

        return response()->noContent();
    }

    private function schoolId(User $actor): int
    {
        abort_unless($actor->school_id && $actor->selectedSchool, 403);
        abort_unless(Schema::hasTable('peer_tutoring_settings')
            && Schema::hasTable('peer_tutoring_offers')
            && Schema::hasTable('peer_tutoring_reports'), 503, 'Die Datenbankmigration für die Nachhilfe steht noch aus.');

        return (int) $actor->school_id;
    }

    private function lockSettings(int $schoolId): PeerTutoringSetting
    {
        PeerTutoringSetting::firstOrCreate(['school_id' => $schoolId]);

        return PeerTutoringSetting::lockForUpdate()->findOrFail($schoolId);
    }

    private function guardianRole(): Role
    {
        return Role::where('name', self::GUARDIAN)->where('guard_name', 'web')->firstOrFail();
    }

    private function isEligible(User $person): bool
    {
        return $person->is_active && $person->hasAnyRole(self::STAFF) && ! $person->hasRole('student');
    }

    /** @return array{guardian_role_id: int, guardians: list<array>, candidates: list<array>} */
    private function staff(User $actor): array
    {
        $people = User::where('school_id', $actor->school_id)
            ->whereHas('roles', fn (Builder $query) => $query->whereIn('name', [self::GUARDIAN, ...self::STAFF]))
            ->with('roles')
            ->orderBy('last_name')->orderBy('first_name')
            ->get(['id', 'school_id', 'first_name', 'last_name', 'email', 'is_active']);
        $gate = Gate::forUser($actor);
        $guardians = [];
        $candidates = [];
        foreach ($people as $person) {
            $account = ['id' => $person->id, 'name' => $person->full_name, 'email' => $person->email];
            if ($person->hasRole(self::GUARDIAN)) {
                $guardians[] = $account + ['active' => (bool) $person->is_active, 'can_remove' => $gate->allows('update', $person)];
            } elseif ($this->isEligible($person) && $gate->allows('update', $person)) {
                $candidates[] = $account;
            }
        }

        return ['guardian_role_id' => (int) $this->guardianRole()->id, 'guardians' => $guardians, 'candidates' => $candidates];
    }
}
