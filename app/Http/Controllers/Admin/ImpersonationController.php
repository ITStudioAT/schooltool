<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Http\Middleware\RestrictStudentsTimetablesImpersonation;
use App\Http\Resources\Admin\PaginateResource;
use App\Models\Import116;
use App\Models\School;
use App\Models\SchoolTool;
use App\Models\TeachingCourse;
use App\Models\User;
use App\Services\ParentStudentAccessService;
use App\Services\StudentService;
use App\Traits\HasRoleTrait;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Lab404\Impersonate\Services\ImpersonateManager;

class ImpersonationController extends Controller
{
    use HasRoleTrait;

    private const RETURN_URL_SESSION_KEY = 'impersonation.return_url';

    public function status(Request $request, ImpersonateManager $manager)
    {
        if (! Auth::check()) {
            return response()->json([
                'is_impersonating' => false,
                'is_students_timetables_restricted' => false,
                'impersonator' => null,
                'current_user' => null,
            ], 200);
        }

        $isImpersonating = $manager->isImpersonating();
        $impersonator = null;
        $currentUser = Auth::user()?->loadMissing('selectedSchool:id,long_name,short_name');

        if ($isImpersonating) {
            $impersonatorId = $manager->getImpersonatorId();
            if ($impersonatorId) {
                $impersonator = User::query()
                    ->with('selectedSchool:id,long_name,short_name')
                    ->select(['id', 'school_id', 'last_name', 'first_name', 'email'])
                    ->find($impersonatorId);
            }
        }

        return response()->json([
            'is_impersonating' => $isImpersonating,
            'is_students_timetables_restricted' => $isImpersonating
                && (bool) $request->session()->get(RestrictStudentsTimetablesImpersonation::SESSION_KEY, false),
            'impersonator' => $impersonator ? [
                'id' => $impersonator->id,
                'last_name' => $impersonator->last_name,
                'first_name' => $impersonator->first_name,
                'email' => $impersonator->email,
                'school_id' => $impersonator->school_id,
                'school_name' => trim((string) ($impersonator->selectedSchool?->long_name ?: $impersonator->selectedSchool?->short_name)),
            ] : null,
            'current_user' => $currentUser ? [
                'id' => $currentUser->id,
                'last_name' => $currentUser->last_name,
                'first_name' => $currentUser->first_name,
                'email' => $currentUser->email,
                'school_id' => $currentUser->school_id,
                'school_name' => trim((string) ($currentUser->selectedSchool?->long_name ?: $currentUser->selectedSchool?->short_name)),
            ] : null,
        ], 200);
    }

    public function users(Request $request)
    {
        if (! $authUser = $this->userHasRole(['super_admin'])) {
            abort(403, 'Sie haben keine Berechtigung');
        }

        $validated = $request->validate([
            'search_string' => ['nullable', 'string', 'max:255'],
            'school_id' => ['nullable', 'integer', 'exists:schools,id'],
            'page' => ['nullable', 'integer', 'min:1'],
            'per_page' => ['nullable', 'integer', 'min:10', 'max:200'],
        ]);

        $searchString = trim((string) ($validated['search_string'] ?? ''));
        $schoolId = isset($validated['school_id']) ? (int) $validated['school_id'] : null;
        $perPage = (int) ($validated['per_page'] ?? config('schooltool.pagination'));

        $users = User::query()
            ->with(['roles', 'selectedSchool:id,long_name,short_name'])
            ->where('id', '!=', $authUser->id)
            ->where('is_active', true)
            ->when($schoolId, fn ($query) => $query->where('school_id', $schoolId))
            ->where(function ($query) {
                $query->whereNull('import116_id')
                    ->orWhereRaw(
                        'users.id = (
                            SELECT MAX(import_users.id)
                            FROM users AS import_users
                            WHERE import_users.school_id = users.school_id
                              AND import_users.import116_id = users.import116_id
                        )'
                    );
            })
            ->where(function ($query) {
                $query->whereNull('email')
                    ->orWhere('email', 'not like', '%@schooltool.noemail');
            })
            ->when($searchString !== '', function ($query) use ($searchString) {
                $query->where(function ($q) use ($searchString) {
                    $q->where('last_name', 'like', "%{$searchString}%")
                        ->orWhere('first_name', 'like', "%{$searchString}%")
                        ->orWhere('email', 'like', "%{$searchString}%")
                        ->orWhere('short', 'like', "%{$searchString}%")
                        ->orWhereHas('selectedSchool', function ($schoolQuery) use ($searchString) {
                            $schoolQuery->where('long_name', 'like', "%{$searchString}%")
                                ->orWhere('short_name', 'like', "%{$searchString}%");
                        });
                });
            })
            ->orderBy('last_name')
            ->orderBy('first_name')
            ->paginate($perPage);

        $users->setCollection(
            $users->getCollection()->map(function (User $user) {
                $fullName = trim((string) ($user->last_name ?? '').' '.(string) ($user->first_name ?? ''));
                $schoolName = trim((string) ($user->selectedSchool?->long_name ?? $user->selectedSchool?->short_name ?? ''));
                $baseLabel = trim($fullName !== '' ? "{$fullName} ({$user->email})" : $user->email);
                $displayName = $schoolName !== '' ? "{$baseLabel} - {$schoolName}" : $baseLabel;

                return [
                    'id' => $user->id,
                    'last_name' => $user->last_name,
                    'first_name' => $user->first_name,
                    'email' => $user->email,
                    'school_id' => $user->school_id,
                    'school_name' => $schoolName,
                    'roles' => $user->roles->sortBy('name')->pluck('name')->values(),
                    'display_name' => $displayName,
                ];
            })
        );

        return response()->json([
            'data' => $users->items(),
            'meta' => new PaginateResource($users),
        ], 200);
    }

    public function schools(Request $request)
    {
        if (! $this->userHasRole(['super_admin'])) {
            abort(403, 'Sie haben keine Berechtigung');
        }

        $schools = School::query()
            ->select(['id', 'long_name', 'short_name'])
            ->orderBy('long_name')
            ->get()
            ->map(function (School $school) {
                return [
                    'id' => $school->id,
                    'long_name' => $school->long_name,
                    'short_name' => $school->short_name,
                    'display_name' => trim((string) ($school->long_name ?: $school->short_name)),
                ];
            })
            ->values();

        return response()->json([
            'data' => $schools,
        ], 200);
    }

    public function start(Request $request, ImpersonateManager $manager)
    {
        if (! $authUser = $this->userHasRole(['super_admin'])) {
            abort(403, 'Sie haben keine Berechtigung');
        }

        $validated = $request->validate([
            'user_id' => ['required', 'integer', 'exists:users,id'],
            'teaching_course_id' => ['nullable', 'integer', 'exists:teaching_courses,id'],
            'return_url' => ['nullable', 'string', 'max:4096'],
        ]);

        if ($manager->isImpersonating()) {
            abort(409, 'Es läuft bereits eine Benutzer-Übernahme.');
        }

        $targetUser = User::findOrFail((int) $validated['user_id']);
        if ((int) $targetUser->id === (int) $authUser->id) {
            abort(422, 'Sie können sich nicht selbst übernehmen.');
        }

        if (! $authUser->canImpersonate()) {
            abort(403, 'Sie dürfen keine Benutzer übernehmen.');
        }
        if (! $targetUser->canBeImpersonated() || (! isset($validated['teaching_course_id']) && ! $targetUser->is_active)) {
            abort(422, 'Dieser Benutzer kann nicht übernommen werden.');
        }

        if (isset($validated['teaching_course_id'])) {
            $activeSchoolyearId = SchoolTool::query()
                ->where('school_id', $targetUser->school_id)
                ->value('active_schoolyear_id') ?? $targetUser->schoolyear_id;
            $course = TeachingCourse::query()
                ->whereKey($validated['teaching_course_id'])
                ->where('school_id', $targetUser->school_id)
                ->where('schoolyear_id', $activeSchoolyearId)
                ->first();
            $courseStudent = $course?->teachingCourseStudents()
                ->where('user_id', $targetUser->id)
                ->whereNull('canceled_at')
                ->first();

            if (! $courseStudent) {
                abort(422, 'Dieser Schüleraccount kann den gewählten Kurs nicht öffnen. Der Accountwechsel wurde nicht gestartet.');
            }

            if (! app(ParentStudentAccessService::class)->isActiveStudentUser($targetUser)) {
                if ($targetUser->roles()->exists() && $targetUser->is_active !== null && ! (bool) $targetUser->is_active) {
                    abort(422, 'Dieser Account ist nicht als aktiver Schüleraccount freigeschaltet. Der Accountwechsel wurde nicht gestartet.');
                }

                $importStudent = Import116::query()
                    ->whereKey($courseStudent->import116_id)
                    ->where('id', $targetUser->import116_id)
                    ->where('user_id', $targetUser->id)
                    ->where('school_id', $targetUser->school_id)
                    ->where('schoolyear_id', $activeSchoolyearId)
                    ->whereNotNull('exists_date')
                    ->first();

                if (! $importStudent) {
                    abort(422, 'Für diesen Account fehlt die eindeutige aktuelle Schülerzuordnung. Der Accountwechsel wurde nicht gestartet.');
                }

                $targetUser = app(StudentService::class)->createUserFromImport116($importStudent, preserveExistingProfile: true);
            }
        }

        $redirect = isset($validated['teaching_course_id']) || ! $targetUser->hasAdminShellAccess() ? '/' : '/admin';
        if (! $manager->take($authUser, $targetUser, 'web')) {
            $manager->clear();
            abort(500, 'Benutzer-Übernahme konnte nicht gestartet werden.');
        }

        $request->session()->forget([
            RestrictStudentsTimetablesImpersonation::SESSION_KEY,
            RestrictStudentsTimetablesImpersonation::RETURN_URL_SESSION_KEY,
        ]);
        $request->session()->put(self::RETURN_URL_SESSION_KEY, $this->adminReturnUrl($validated['return_url'] ?? null));
        $request->session()->forget([
            'auth.password_confirmed_at',
            'login.id',
            'login.remember',
            'login.two_factor_started_at',
            'login.context',
            'two_factor_empty_at',
            'two_factor_confirming_at',
        ]);
        $request->session()->regenerate();

        return response()->json([
            'message' => 'Benutzer-Übernahme gestartet.',
            'redirect' => $redirect,
        ], 200);
    }

    public function stop(Request $request, ImpersonateManager $manager)
    {
        if (! Auth::check()) {
            abort(401, 'Nicht angemeldet.');
        }

        if (! $manager->isImpersonating()) {
            abort(409, 'Es läuft aktuell keine Benutzer-Übernahme.');
        }

        $returnUrl = (string) $request->session()->get(
            RestrictStudentsTimetablesImpersonation::RETURN_URL_SESSION_KEY,
            $this->adminReturnUrl($request->session()->get(self::RETURN_URL_SESSION_KEY)),
        );

        if (! $manager->leave()) {
            $manager->clear();
            $request->session()->forget([
                self::RETURN_URL_SESSION_KEY,
                RestrictStudentsTimetablesImpersonation::SESSION_KEY,
                RestrictStudentsTimetablesImpersonation::RETURN_URL_SESSION_KEY,
            ]);
            abort(500, 'Benutzer-Übernahme konnte nicht beendet werden.');
        }

        $request->session()->forget([
            self::RETURN_URL_SESSION_KEY,
            RestrictStudentsTimetablesImpersonation::SESSION_KEY,
            RestrictStudentsTimetablesImpersonation::RETURN_URL_SESSION_KEY,
        ]);
        $request->session()->forget([
            'auth.password_confirmed_at',
            'login.id',
            'login.remember',
            'login.two_factor_started_at',
            'login.context',
            'two_factor_empty_at',
            'two_factor_confirming_at',
        ]);
        $request->session()->regenerate();

        return response()->json([
            'message' => 'Benutzer-Übernahme beendet.',
            'redirect' => $returnUrl,
        ], 200);
    }

    private function adminReturnUrl(?string $returnUrl): string
    {
        $returnUrl = (string) $returnUrl;
        if ($returnUrl === '' || preg_match('/[\x00-\x20\x7F\\\\]/', $returnUrl) === 1) {
            return '/admin';
        }

        $parts = parse_url($returnUrl);
        if (! is_array($parts) || isset($parts['scheme']) || isset($parts['host'])
            || preg_match('/\A\/admin(?:\/[a-zA-Z0-9_-]+)*\/?\z/', $parts['path'] ?? '') !== 1) {
            return '/admin';
        }

        return $returnUrl;
    }
}
