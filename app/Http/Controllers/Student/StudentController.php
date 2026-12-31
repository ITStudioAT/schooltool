<?php

namespace App\Http\Controllers\Student;

use App\Enums\AdminEmailCodePurpose;
use App\Http\Controllers\Controller;
use App\Http\Middleware\RestrictModuleSession;
use App\Http\Resources\Homepage\SchoolWithLicenceRecource;
use App\Http\Resources\Teaching\UserResource;
use App\Models\Import116;
use App\Models\PeerTutoringSetting;
use App\Models\SchoolTool;
use App\Models\User;
use App\Services\AdminEmailCodes;
use App\Services\AdminService;
use App\Services\LicenceService;
use App\Services\ModulePasswordChange;
use App\Services\ParentStudentAccessService;
use App\Services\SchoolToolModuleStatusService;
use App\Services\StudentService;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Timebox;
use Illuminate\Validation\Rules\Password;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

class StudentController extends Controller
{
    public function config(LicenceService $licenceService, SchoolToolModuleStatusService $moduleStatuses): JsonResponse
    {
        $schools = $licenceService->selectableSchoolsForTool('Lehrertool')['schools'];

        $data = [
            'schools' => SchoolWithLicenceRecource::collection($schools),
            'homepage_design_enabled' => $moduleStatuses->versionFourFeatureEnabled('homepage', Auth::user()),
            'config' => [
                'schooltool' => [
                    'version' => config('schooltool.version', 'x.x.x'),
                    'teaching_max_schools_shown' => (int) config('schooltool.teaching_max_schools_shown', 20),
                ],
            ],
            'health' => [
                'queue_working' => $this->isQueueWorking(),
            ],
        ];

        return response()->json($data, 200);
    }

    public function loginStepEmail(
        Request $request,
        StudentService $service,
        ParentStudentAccessService $parentAccess,
    ) {
        $validated = $request->validate([
            'type' => 'required|string|in:login_with_password,login_without_password',
            'school_id' => 'required|integer|exists:schools,id',
            'email' => 'required|email',
        ]);

        $type = $validated['type'];
        $school_id = $validated['school_id'];
        $email = $validated['email'];

        $schoolyear_id = SchoolTool::where('school_id', $school_id)->value('active_schoolyear_id');
        if (! $schoolyear_id) {
            abort(404, 'Keine aktive Schuljahr für die Schule gefunden. Wenden Sie sich an den Administrator.');
        }

        if ($type === 'login_without_password') {
            $parentAccess->clear();
            app(Timebox::class)->call(function () use ($service, $parentAccess, $request, $email, $school_id, $schoolyear_id): void {
                try {
                    [$user, $import] = $service->loginCandidate($email, (int) $school_id, (int) $schoolyear_id);
                    if ($user && $this->teachingRolloutAllows($user)) {
                        app(AdminService::class)->sendEmailCode(
                            $user, AdminEmailCodePurpose::TeachingStudentLogin, $email, 'Ihr Login-Code für das Unterrichtstool',
                            $service->loginCodeContext($user, $import, (int) $schoolyear_id, $request->session()->getId()), portalMail: true,
                        );
                    } elseif (! $user && $this->teachingRolloutAllows(null) && $parentAccess->eligibleStudents($email, $school_id, $schoolyear_id)->isNotEmpty()) {
                        $parentAccess->startChallenge($email, $school_id, $schoolyear_id);
                    }
                } catch (HttpExceptionInterface $exception) {
                    if (! in_array($exception->getStatusCode(), [403, 429], true)) {
                        report($exception);
                    }
                }
            }, 400_000);
        }

        return response()->json([
            ...$validated,
            'schoolyear_id' => $schoolyear_id,
            'status' => $type === 'login_with_password' ? 'enter_password' : 'code_sent',
        ])->header('Cache-Control', 'no-store');
    }

    public function loginStepCode(
        Request $request,
        StudentService $service,
        ParentStudentAccessService $parentAccess,
    ) {
        $validated = $request->validate([
            'type' => 'required|string|in:login_with_password,login_without_password',
            'school_id' => 'required|integer|exists:schools,id',
            'schoolyear_id' => 'required|integer|exists:schoolyears,id',
            'email' => 'required|email',
            'login_code' => 'required|string|size:6',
        ]);
        $data = $validated;
        $school_id = $validated['school_id'];
        $email = $validated['email'];
        $this->ensureSchoolyearIsActive($school_id, $validated['schoolyear_id']);
        unset($data['login_code']);

        $schoolyearId = (int) $validated['schoolyear_id'];
        if ($this->teachingRolloutAllows(null) && app(Timebox::class)->call(fn (): bool => $parentAccess->verifyChallenge(
            $validated['login_code'], $email, (int) $school_id, $schoolyearId,
        ), 400_000)) {
            return response()->json([...$data, ...$this->parentStudentSelectionData($parentAccess)])->header('Cache-Control', 'no-store');
        }
        $user = $this->verifyStudentLogin(fn (): ?User => $service->verifyLogin($email, (int) $school_id, $schoolyearId,
            fn (User $candidate, ?Import116 $import): bool => app(AdminEmailCodes::class)->verify(
                $candidate, AdminEmailCodePurpose::TeachingStudentLogin, $email, $validated['login_code'],
                $service->loginCodeContext($candidate, $import, $schoolyearId, $request->session()->getId()),
            ) && $this->teachingRolloutAllows($candidate), mailboxProof: true));

        if (! $user) {
            // Code ist ungültig
            $data['status'] = 'code_not_valid';
        } else {
            // Code ist gültig
            $parentAccess->clear();
            $service->performLogin($user);
            $data['user'] = new UserResource($user);
            $data['viewer_type'] = 'student';
            $data['status'] = 'login_ok';
        }

        return response()->json($data)->header('Cache-Control', 'no-store');
    }

    public function loginStepPassword(
        Request $request,
        StudentService $service,
        ParentStudentAccessService $parentAccess,
    ) {
        $validated = $request->validate([
            'type' => 'required|string|in:login_with_password,login_without_password',
            'school_id' => 'required|integer|exists:schools,id',
            'schoolyear_id' => 'required|integer|exists:schoolyears,id',
            'email' => 'required|email',
            'password' => 'required|string|min:8|max:255',
        ]);
        $data = $validated;
        $school_id = $validated['school_id'];
        $email = $validated['email'];
        $this->ensureSchoolyearIsActive($school_id, $validated['schoolyear_id']);

        $user = $this->verifyStudentLogin(fn (): ?User => $service->verifyLogin($email, (int) $school_id, (int) $validated['schoolyear_id'],
            fn (User $candidate): bool => $service->isPasswordValid($candidate, $validated['password'])
                && $this->teachingRolloutAllows($candidate)));

        if (! $user) {
            // Code ist ungültig
            $data['status'] = 'password_not_valid';
        } else {
            // Code ist gültig
            $parentAccess->clear();
            $service->performLogin($user);
            $data['user'] = new UserResource($user);
            $data['viewer_type'] = 'student';
            $data['status'] = 'login_ok';
        }

        unset($data['password']);

        return response()->json($data)->header('Cache-Control', 'no-store');
    }

    public function loginStepParentStudent(
        Request $request,
        StudentService $studentService,
        ParentStudentAccessService $parentAccess,
    ) {
        $validated = $request->validate([
            'student_import_id' => ['required', 'integer'],
        ]);

        $student = $parentAccess->selectStudent((int) $validated['student_import_id'], $studentService);
        if (! $student) {
            abort(403, 'Dieses Kind kann für den Elternzugang nicht ausgewählt werden.');
        }

        return response()->json([
            'status' => 'login_ok',
            'viewer_type' => 'parent',
            'user' => new UserResource($student),
        ], 200);
    }

    public function parentStudents(ParentStudentAccessService $parentAccess): JsonResponse
    {
        if (! $parentAccess->isParentViewer()) {
            abort(403, 'Sie haben keine Berechtigung, ein Kind auszuwählen.');
        }

        return response()->json($this->parentStudentSelectionData($parentAccess), 200);
    }

    public function user(ParentStudentAccessService $parentAccess)
    {
        $user = $parentAccess->currentStudent();
        if ($user) {
            $parent = $parentAccess->isParentViewer();
            $canUseBoard = ! $parent && $user->is_active
                && PeerTutoringSetting::availableFor($user->selectedSchool, $user);

            return response()->json([
                'user' => new UserResource($user),
                'viewer_type' => $parent ? 'parent' : 'student',
                'peer_tutoring_school' => $canUseBoard ? $user->selectedSchool?->short_name : null,
            ], 200);
        }

        return response()->json([
            'user' => null,
            'viewer_type' => null,
        ], 200);
    }

    public function changePassword(Request $request, ParentStudentAccessService $parentAccess)
    {
        if (! $auth_user = $parentAccess->authenticatedStudent()) {
            abort(403, 'Sie haben keine Berechtigung');
        }
        abort_unless(RestrictModuleSession::canChangePassword($auth_user, ['student', 'user']), 403,
            'Ändern Sie das Kennwort nach der regulären Anmeldung im Profil.');

        $validated = $request->validate([
            'code' => ['nullable', 'string', 'regex:/\A[0-9]{6}\z/'],
            'new_password' => ['required', 'string', 'max:255', Password::default()],
            'confirm_password' => 'required|string|max:255|same:new_password',
        ]);

        $status = app(ModulePasswordChange::class)->changeWithEmailCode($request, $auth_user, $validated['new_password'], $validated['code'] ?? null);

        return response()->json(['status' => $status])->header('Cache-Control', 'no-store');
    }

    private function teachingRolloutAllows(?User $user): bool
    {
        return app(SchoolToolModuleStatusService::class)->rolloutDecision('teaching', $user) !== false;
    }

    /** @param \Closure(): ?User $check */
    private function verifyStudentLogin(\Closure $check): ?User
    {
        return app(Timebox::class)->call(static function () use ($check): ?User {
            try {
                return $check();
            } catch (HttpExceptionInterface $exception) {
                if (! in_array($exception->getStatusCode(), [403, 429], true)) {
                    throw $exception;
                }

                return null;
            }
        }, 400_000);
    }

    private function isQueueWorking(): bool
    {
        $workerAt = Cache::get('health:worker');
        if (! $workerAt) {
            return true;
        }

        return Carbon::parse($workerAt)->greaterThan(now()->subMinutes(2));
    }

    private function ensureSchoolyearIsActive(int $schoolId, int $schoolyearId): void
    {
        $activeSchoolyearId = SchoolTool::query()
            ->where('school_id', $schoolId)
            ->value('active_schoolyear_id');

        if ((int) $activeSchoolyearId !== $schoolyearId) {
            abort(403, 'Das Schuljahr ist für diese Schule nicht aktiv.');
        }
    }

    /** @return array<string, mixed> */
    private function parentStudentSelectionData(ParentStudentAccessService $parentAccess): array
    {
        $school = $parentAccess->school();
        $students = $parentAccess->verifiedStudents();

        if (! $school || $students->isEmpty()) {
            abort(403, 'Für diese E-Mail-Adresse wurde kein berechtigtes Kind gefunden.');
        }

        return [
            'status' => 'select_student',
            'school_id' => (int) $school->id,
            'selected_student_import_id' => $parentAccess->selectedStudentImportId(),
            'students' => $students->map(fn ($student): array => [
                'id' => (int) $student->id,
                'first_name' => $student->first_name,
                'last_name' => $student->last_name,
                'name' => trim("{$student->first_name} {$student->last_name}"),
                'schoolclass' => $student->class,
                'age' => $student->birth_date?->age,
            ])->values(),
        ];
    }
}
