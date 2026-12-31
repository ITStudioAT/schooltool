<?php

namespace App\Http\Middleware;

use App\Models\School;
use App\Models\User;
use App\Services\AccessScopeService;
use App\Services\LicenceService;
use App\Services\ParentStudentAccessService;
use App\Services\SchoolToolModuleStatusService;
use App\Services\StudentsTimetablesStudentService;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Lab404\Impersonate\Services\ImpersonateManager;
use Symfony\Component\HttpFoundation\Response;

class ToolLicensed
{
    public function __construct(private readonly ImpersonateManager $impersonateManager) {}

    public function handle(Request $request, Closure $next, string $licenceName, string $schoolSource = 'auto', ...$candidateRoleNames): Response
    {
        $licenceService = app(LicenceService::class);
        $moduleStatusService = app(SchoolToolModuleStatusService::class);

        $user = $request->is('api/homepage/register/*')
            ? (Auth::guard('register')->user() ?? Auth::user())
            : Auth::user();
        [$school, $user] = $this->resolveLicenceSubject($request, $schoolSource, $user);
        $moduleKey = $moduleStatusService->moduleKeyForTool($licenceName);
        if ($moduleKey) {
            $restrictedPreview = $this->isRestrictedStudentsTimetablesPreview($request, $licenceName);
            $usesAdminModuleVisibility = $request->is('admin/*') || $request->is('api/admin/*') || $restrictedPreview;

            if ($usesAdminModuleVisibility) {
                $rolloutUser = $restrictedPreview && $moduleStatusService->hasAdminRollout($moduleKey)
                    ? User::find($this->impersonateManager->getImpersonatorId())
                    : $user;
                if (! $moduleStatusService->adminVisibleForModule($moduleKey, $school, $rolloutUser)) {
                    return $this->deny($request, SchoolToolModuleStatusService::INACTIVE);
                }
            } else {
                $moduleStatus = $moduleStatusService->userStatusForModule($moduleKey, $school, $user, $this->isPilotLogin($request));
                if (! $moduleStatusService->allowsUserAccess($moduleStatus)) {
                    return $this->deny($request, $moduleStatus);
                }
            }
        }

        $candidateRoleNames = $this->normalizeCandidateRoleNames($candidateRoleNames);
        $status = $licenceService->toolAccessStatusForUser($user, $school, $licenceName, $candidateRoleNames);
        if ($status !== 'active') {
            return $this->deny($request, $status);
        }

        return $next($request);
    }

    private function isPilotLogin(Request $request): bool
    {
        if ($request->isMethod('GET')) {
            return $request->is('homepage/register', 'homepage/register2', 'api/homepage/register/config');
        }

        return $request->isMethod('POST') && $request->is(
            'api/homepage/register/check_email',
            'api/homepage/register/confirm_email',
            'api/homepage/register/save_user_data',
            'api/homepage/register/login_token',
            'api/homepage/student/login_step_email',
            'api/homepage/student/login_step_code',
            'api/homepage/student/login_step_password',
            'api/homepage/students-timetables/login_step_email',
            'api/homepage/students-timetables/login_step_code',
            'api/homepage/students-timetables/login_step_password',
            'api/homepage/restaurant/check_email',
            'api/homepage/restaurant/login_with_password',
            'api/homepage/restaurant/verify_password_code',
        );
    }

    /** @return array{?School, ?User} */
    private function resolveLicenceSubject(Request $request, string $schoolSource, ?User $user): array
    {
        if ($schoolSource === 'auth') {
            return [$user?->selectedSchool, $user];
        }

        if ($schoolSource === 'session') {
            return [$user ? $user->selectedSchool : $this->resolveSchoolFromRequest($request), $user];
        }

        if (in_array($schoolSource, ['parent', 'student', 'student-session'], true)) {
            $parentAccess = app(ParentStudentAccessService::class);
            $student = $schoolSource === 'parent' ? null : $parentAccess->authenticatedStudent();
            if ($student) {
                return [$student->selectedSchool, $student];
            }

            $verifiedSchool = $parentAccess->verifiedSchool();
            if ($verifiedSchool || $schoolSource !== 'student-session') {
                return [$verifiedSchool, null];
            }

            return [$user ? $user->selectedSchool : ($this->resolveSchoolFromRequest($request) ?? $parentAccess->school()), $user];
        }

        $schoolFromRequest = $this->resolveSchoolFromRequest($request);

        if ($request->is('homepage/*') || $request->is('api/homepage/*')) {
            $parentAccessSchool = $request->is('api/homepage/student/*')
                ? app(ParentStudentAccessService::class)->school()
                : null;

            return [$schoolFromRequest ?? $parentAccessSchool ?? $user?->selectedSchool, $user];
        }

        return [$user?->selectedSchool ?? $schoolFromRequest, $user];
    }

    private function resolveSchoolFromRequest(Request $request): ?School
    {
        $schoolId = $request->input('school_id') ?? $request->input('data.school_id');
        if ($schoolId) {
            $school = School::find((int) $schoolId);
            if ($school) {
                return $school;
            }
        }

        $shortName = $request->query('school')
            ?? $request->input('school')
            ?? $request->input('school_name')
            ?? $request->input('data.school_name');

        if (is_string($shortName) && trim($shortName) !== '') {
            $school = School::where('short_name', trim($shortName))->first();
            if ($school) {
                return $school;
            }
        }

        return null;
    }

    private function deny(Request $request, string $status): Response
    {
        $message = match ($status) {
            'expired' => 'Lizenz abgelaufen.',
            'comming_soon' => 'Dieses Modul ist bald verfügbar.',
            'inactive' => 'Dieses Modul ist derzeit nicht verfügbar.',
            default => 'Lizenz nicht vorhanden.',
        };

        if ($request->expectsJson() || $request->is('api/*')) {
            return response()->json([
                'message' => $message,
            ], 403);
        }

        if ($request->is('homepage/*')) {
            return redirect('/homepage/error?msg='.urlencode($message));
        }

        if ($request->is('admin/*')) {
            return redirect('/admin');
        }

        return redirect('/');
    }

    private function isRestrictedStudentsTimetablesPreview(Request $request, string $licenceName): bool
    {
        if ($licenceName !== 'StudentsTimetables') {
            return false;
        }

        if (! $request->is('api/homepage/students-timetables/*')) {
            return false;
        }

        if (! $request->hasSession()) {
            return false;
        }

        if (! (bool) $request->session()->get(RestrictStudentsTimetablesImpersonation::SESSION_KEY, false)) {
            return false;
        }

        if (! $this->impersonateManager->isImpersonating()) {
            return false;
        }

        return Auth::user()?->hasRole(StudentsTimetablesStudentService::ROLE_NAME) === true;
    }

    private function normalizeCandidateRoleNames(array $candidateRoleNames): array
    {
        return app(AccessScopeService::class)->resolveRoleNames($candidateRoleNames);
    }
}
