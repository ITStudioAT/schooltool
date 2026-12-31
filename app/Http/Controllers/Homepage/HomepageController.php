<?php

namespace App\Http\Controllers\Homepage;

use App\Enums\AdminEmailCodePurpose;
use App\Http\Requests\Homepage\HomepageLoadSchoolsForToolRequest;
use App\Http\Requests\Homepage\HomepageRoutingRequest;
use App\Http\Requests\Homepage\RestaurantChangePasswordRequest;
use App\Http\Requests\Homepage\RestaurantCheckEmailRequest;
use App\Http\Requests\Homepage\RestaurantConfirmEmailRequest;
use App\Http\Requests\Homepage\RestaurantConfirmUserRequest;
use App\Http\Requests\Homepage\RestaurantLoginWithCodeRequest;
use App\Http\Requests\Homepage\RestaurantLoginWithPasswordRequest;
use App\Http\Requests\Homepage\RestaurantRegisterUserRequest;
use App\Http\Requests\Homepage\RestaurantSendLoginCodeRequest;
use App\Http\Requests\Homepage\RestaurantSepaCompleteRequest;
use App\Http\Requests\Homepage\RestaurantSepaConfirmCodeRequest;
use App\Http\Requests\Homepage\RestaurantSepaResendCodeRequest;
use App\Http\Requests\Homepage\RestaurantSepaStoreRequest;
use App\Http\Resources\Admin\Restaurant\RestaurantMenuPlanResource;
use App\Http\Resources\Homepage\LicenceResource;
use App\Http\Resources\Homepage\SchoolResource;
use App\Http\Resources\Homepage\UserResource;
use App\Models\Import116;
use App\Models\PeerTutoringSetting;
use App\Models\School;
use App\Models\SchoolTool;
use App\Models\User;
use App\Services\AdminEmailCodes;
use App\Services\AdminService;
use App\Services\HomepageRoutingService;
use App\Services\ImpersonationSession;
use App\Services\LicenceService;
use App\Services\RestaurantHomepageAuthService;
use App\Services\RestaurantMenuPlanPdfService;
use App\Services\RestaurantSepaMandateService;
use App\Services\RestaurantService;
use App\Services\SchoolToolModuleStatusService;
use App\Services\UserAuthenticator;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Timebox;
use Lab404\Impersonate\Services\ImpersonateManager;
use RuntimeException;
use Symfony\Component\HttpFoundation\HeaderUtils;
use Symfony\Component\HttpFoundation\Response;

class HomepageController extends Controller
{
    private const EMAIL_LOGIN_CHALLENGE = 'homepage.email_login_challenge';

    public function index(Request $request) {}

    public function routing(HomepageRoutingRequest $request, HomepageRoutingService $service)
    {
        $validated = $request->validated();

        // SPA entry on hard refresh (e.g. /homepage/student) without route params.
        // Avoid redirect loops by directly returning the homepage shell.
        if (empty($validated['school'])) {
            return view('homepage');
        }

        $answer = $service->checkRoute(
            $validated['school'],
            $validated['licence'] ?? null,
            isset($validated['licence_id']) ? (int) $validated['licence_id'] : null,
        );

        if ($answer['status'] == 'error') {
            return redirect('/homepage/error?msg='.$answer['msg']);
        }

        $licence = $answer['tool_key'] ?? null;
        $school = rawurlencode($answer['school'] ?? '');

        switch ($licence) {
            case 'Anmeldetool':
                return redirect('/homepage/register?school='.$school);
            case 'Lehrertool':
                return redirect('/homepage/student?school='.$school);
            case 'StudentsTimetables':
                return redirect('/homepage/students-timetables?school='.$school);

            default:
                // Fallback to SPA shell to avoid redirect loops on unknown/empty targets.
                return view('homepage');
        }
    }

    public function loadSchoolsForTool(HomepageLoadSchoolsForToolRequest $request)
    {
        $validated = $request->validated();
        $licenceService = app(LicenceService::class);
        $toolData = $licenceService->selectableSchoolsForTool($validated['tool']);
        $licence = $toolData['licence'];

        if (! $licence) {
            return response()->json([
                'licence' => null,
                'schools' => [],
                'status' => 'missing',
            ], 200);
        }

        $data = [
            'licence' => new LicenceResource($licence),
            'schools' => SchoolResource::collection($toolData['schools']),
            'status' => $toolData['status'],
        ];

        return response()->json($data, 200);
    }

    public function loginSchools(SchoolToolModuleStatusService $moduleStatuses): JsonResponse
    {
        $schools = School::selectables()
            ->whereHas('licences')
            ->get(['id', 'long_name', 'short_name', 'logo']);

        return response()->json([
            'schools' => SchoolResource::collection($schools),
            'homepage_design_enabled' => $moduleStatuses->versionFourFeatureEnabled('homepage', Auth::user()),
        ]);
    }

    public function homepageLoginStepEmail(Request $request): JsonResponse
    {
        $request->session()->forget(self::EMAIL_LOGIN_CHALLENGE);

        $request->validate([
            'email' => 'required|email|max:255',
            'school_id' => 'required|integer|min:1',
        ]);

        return response()->json([
            'step' => 'LOGIN_ENTER_PASSWORD',
        ])->header('Cache-Control', 'private, no-store');
    }

    public function homepageLoginStepPassword(Request $request, AdminService $adminService): JsonResponse
    {
        $request->session()->forget(self::EMAIL_LOGIN_CHALLENGE);

        $validated = $request->validate([
            'email' => 'required|email|max:255',
            'school_id' => 'required|integer|min:1',
            'password' => 'required|string|min:8|max:255',
            'remember' => 'boolean',
        ]);

        $user = app(Timebox::class)->call(function (Timebox $timebox) use ($validated): ?User {
            $candidate = User::where('email', $validated['email'])->where('school_id', $validated['school_id'])->first();
            $storedHash = $candidate?->getAuthPassword();

            try {
                if ($storedHash && Hash::info($storedHash)['algoName'] !== 'unknown') {
                    if (! Hash::check($validated['password'], $storedHash)) {
                        return null;
                    }

                    $timebox->returnEarly();

                    return $candidate;
                }
            } catch (RuntimeException) {
                // An unsupported stored hash uses the configured local hashing cost.
            }

            Hash::make('schooltool-homepage-login-padding');

            return null;
        }, 400_000);
        abort_unless($user, 401, 'Anmeldung fehlgeschlagen. Prüfen Sie Schule, E-Mail und Kennwort.');

        $this->ensureHomepageLoginEligible($user);
        $this->ensureHomepageSupportsFactor($user);

        $remember = (bool) ($validated['remember'] ?? false);
        if ($user->usesLoginAuthenticator()) {
            $request->session()->regenerate(true);
            $request->session()->put(self::EMAIL_LOGIN_CHALLENGE, [
                'user_id' => $user->id, 'remember' => $remember, 'factor' => 'authenticator',
                'credentials' => app(ImpersonationSession::class)->credentialFingerprint($user),
                'expires_at' => now()->addMinutes(AdminEmailCodes::LIFETIME_MINUTES)->timestamp, 'attempts' => 0,
            ]);

            return response()->json(['step' => 'LOGIN_ENTER_TOKEN', 'authenticator' => true]);
        }
        if ($user->usesLoginEmailFactor()) {
            abort_unless(filled($user->email_2fa), 423, 'Für das Konto ist keine Zwei-Faktor-Adresse hinterlegt.');
            $previousSessionId = $request->session()->getId();
            $request->session()->regenerate(true);
            $adminService->sendEmailCode(
                $user, AdminEmailCodePurpose::HomepageLogin, $user->email_2fa, 'Code für Login', $request->session()->getId(),
                replacesContext: $previousSessionId,
            );
            $request->session()->put(self::EMAIL_LOGIN_CHALLENGE, [
                'user_id' => $user->id,
                'remember' => $remember,
            ]);

            return response()->json([
                'step' => 'LOGIN_ENTER_TOKEN',
            ]);
        }

        return $this->completeHomepageLogin($user, $remember, $adminService);
    }

    public function homepageLoginStep2fa(Request $request, AdminService $adminService): JsonResponse
    {
        $validated = $request->validate([
            'email' => 'required|email|max:255',
            'school_id' => 'required|integer|min:1',
            'token_2fa' => 'required|string|size:6',
        ]);

        $challenge = $request->session()->get(self::EMAIL_LOGIN_CHALLENGE);
        abort_unless($challenge, 423, 'Bitte melden Sie sich zuerst mit Ihrem Kennwort an.');

        $user = User::whereKey($challenge['user_id'])
            ->where('email', $validated['email'])
            ->where('school_id', $validated['school_id'])
            ->first();

        abort_unless($user, 423, 'Die Anmeldung passt nicht zu diesem Benutzerkonto.');
        $this->ensureHomepageLoginEligible($user);
        $this->ensureHomepageSupportsFactor($user);

        $code = $validated['token_2fa'];
        if (($challenge['factor'] ?? null) === 'authenticator') {
            abort_unless($user->usesLoginAuthenticator() && $challenge['expires_at'] > now()->timestamp && $challenge['attempts'] < 5
                && hash_equals($challenge['credentials'], app(ImpersonationSession::class)->credentialFingerprint($user)), 423);
            $request->session()->increment(self::EMAIL_LOGIN_CHALLENGE.'.attempts');
            abort_unless(app(UserAuthenticator::class)->verify($user, $code), 423, 'Der Authenticator-Code ist ungültig.');
            $request->session()->forget(self::EMAIL_LOGIN_CHALLENGE);

            return $this->completeHomepageLogin($user, $challenge['remember'], $adminService, authenticatorVerified: true);
        }
        abort_unless(! $user->usesLoginAuthenticator() && $user->usesLoginEmailFactor() && filled($user->email_2fa) && app(AdminEmailCodes::class)->verify(
            $user, AdminEmailCodePurpose::HomepageLogin, $user->email_2fa, $code, $request->session()->getId(),
        ), 423, 'Der Token ist ungültig oder abgelaufen.');

        $request->session()->forget(self::EMAIL_LOGIN_CHALLENGE);

        return $this->completeHomepageLogin($user, $challenge['remember'], $adminService, emailFactorVerified: true);
    }

    private function ensureHomepageLoginEligible(User $user): void
    {
        abort_unless($user->is_active, 423, 'Benutzer ist gesperrt.');
        abort_unless($user->confirmed_at || Import116::where('email', $user->email)
            ->where('school_id', $user->school_id)
            ->whereIn('schoolyear_id', SchoolTool::query()->where('school_id', $user->school_id)->select('active_schoolyear_id'))
            ->whereNotNull('exists_date')
            ->exists(), 423, 'Benutzer ist noch nicht bestätigt.');
    }

    private function ensureHomepageSupportsFactor(User $user): void
    {
        abort_if($user->requiresAuthenticator(), 423,
            'Bitte verwenden Sie für dieses Konto die Admin-Anmeldung.');
    }

    private function completeHomepageLogin(User $user, bool $remember, AdminService $adminService, bool $authenticatorVerified = false, bool $emailFactorVerified = false): JsonResponse
    {
        if (! $user->confirmed_at) {
            $user->forceFill(['confirmed_at' => now()])->save();
        }

        $adminService->completeLogin($user, $remember, authenticatorVerified: $authenticatorVerified, adminPasswordVerified: true, emailFactorVerified: $emailFactorVerified);

        return response()->json(['step' => 'LOGIN_SUCCESS']);
    }

    public function config(
        Request $request,
        LicenceService $licenceService,
        RestaurantService $restaurantService,
        RestaurantSepaMandateService $restaurantSepaMandateService
    ) {
        $school_short = $request->query('school');
        $tool = $request->query('app');
        $requestedLicence = is_string($tool) ? $licenceService->findToolLicence($tool) : null;
        $moduleStatusService = app(SchoolToolModuleStatusService::class);

        // Prüfen, ob Schule existiert
        $isSchoolValid = ($school = School::where('short_name', $school_short)->first()) != null;

        // Prüfen, ob App-Lizenz existiert bzw. gültig ist
        $isLicenceValid = $licenceService->schoolStatusForLicence($school, $requestedLicence) === 'active';

        // Laden aller auswählbaren Schulen
        $schools = School::selectables()->get();

        // Wenn es eine Schule gibt, die gültige Lizenzen holen
        if ($isSchoolValid) {
            $schoolLicences = $licenceService->selectableActiveLicencesForSchool($school);
        } else {
            if (count($schools) == 1) {
                $school = $schools->first();
                $isSchoolValid = true;
                $schoolLicences = $licenceService->selectableActiveLicencesForSchool($school);
                $isLicenceValid = $licenceService->schoolStatusForLicence($school, $requestedLicence) === 'active';
            } else {
                $schoolLicences = collect();
            }
        }

        if ($isLicenceValid) {
            $licence = $requestedLicence;
        } else {
            if (count($schoolLicences) == 1) {
                $licence = $schoolLicences->first();
                $isLicenceValid = true;
            } else {
                $licence = null;
            }
        }

        $user = $request->user();
        $registerUser = Auth::guard('register')->user() ?? $user;
        $registerModuleStatus = $moduleStatusService->userStatusForModule('register', $school, $registerUser, pilotLogin: true);
        $teachingModuleStatus = $moduleStatusService->userStatusForModule('teaching', $school, $user, pilotLogin: true);
        $materialsModuleStatus = $moduleStatusService->userStatusForModule('materials', $school, $user);
        $restaurantModuleStatus = $moduleStatusService->userStatusForModule('restaurant', $school, $user, pilotLogin: true);
        $studentsTimetablesModuleStatus = $moduleStatusService->userStatusForModule('students_timetables', $school, $user, pilotLogin: true);
        $restaurantReleased = $moduleStatusService->rolloutDecision('restaurant', $user, $school) !== false;
        $restaurantAuthUser = $restaurantReleased ? $this->restaurantAuthUser($school) : null;

        $data = [
            'schooltool_logo' => config('schooltool.logo'),
            'logo' => $school ? $school->logo : null,
            'version' => config('schooltool.version', 'x.x.x'),
            'copyright' => config('schooltool.copyright', ''),
            'title' => 'SchoolTool',
            'isSchoolValid' => $isSchoolValid,
            'school' => $isSchoolValid ? new SchoolResource($school) : null,
            'peer_tutoring_enabled' => PeerTutoringSetting::availableFor($school, $user),
            'isLicenceValid' => $isLicenceValid,
            'licence' => $isLicenceValid ? new LicenceResource($licence) : null,
            'selectableSchools' => SchoolResource::collection($schools),
            'schoolLicences' => $school ? LicenceResource::collection($schoolLicences) : [],
            'register_active' => $moduleStatusService->allowsUserAccess($registerModuleStatus),
            'teaching_active' => $moduleStatusService->allowsUserAccess($teachingModuleStatus),
            'materials_active' => $moduleStatusService->allowsUserAccess($materialsModuleStatus),
            'restaurant_active' => $moduleStatusService->allowsUserAccess($restaurantModuleStatus),
            'students_timetables_active' => $moduleStatusService->allowsUserAccess($studentsTimetablesModuleStatus),
            'tool_module_visibility' => [
                'register' => $moduleStatusService->userVisibleForModule('register', $school, $registerUser, pilotLogin: true),
                'teaching' => $moduleStatusService->userVisibleForModule('teaching', $school, $user, pilotLogin: true),
                'materials' => $moduleStatusService->userVisibleForModule('materials', $school, $user),
                'restaurant' => $moduleStatusService->userVisibleForModule('restaurant', $school, $user, pilotLogin: true),
                'students_timetables' => $moduleStatusService->userVisibleForModule('students_timetables', $school, $user, pilotLogin: true),
            ],
            'tool_module_statuses' => [
                'register' => $registerModuleStatus,
                'teaching' => $teachingModuleStatus,
                'materials' => $materialsModuleStatus,
                'restaurant' => $restaurantModuleStatus,
                'students_timetables' => $studentsTimetablesModuleStatus,
            ],
            'tool_licence_statuses' => [
                'Anmeldetool' => $this->toolLicenceStatus('Anmeldetool', $licenceService),
                'Lehrertool' => $this->toolLicenceStatus('Lehrertool', $licenceService),
                'StudentsTimetables' => $this->toolLicenceStatus('StudentsTimetables', $licenceService),
            ],
            'auth_check' => $restaurantAuthUser !== null,
            'auth_user' => $restaurantAuthUser ? new UserResource($restaurantAuthUser) : null,
            'health' => [
                'queue_working' => $this->isQueueWorking(),
            ],
            'restaurant' => $restaurantReleased ? [
                'user_information_intro_html' => trim((string) ($school->schoolTool->restaurant_user_information_intro_html ?? '')),
                'new_users_must_confirm_email' => (bool) ($school->schoolTool->restaurant_new_users_must_confirm_email ?? false),
                ...$restaurantService->homepageSummaryForSchool($school),
                ...$restaurantSepaMandateService->publicSettingsForSchool($school),
                'sepa_flow' => $restaurantAuthUser
                    ? $restaurantSepaMandateService->bootstrapFlow($restaurantAuthUser, 'login')
                    : null,
            ] : [],
        ];

        return response()->json($data, 200);
    }

    private function toolLicenceStatus(string $toolName, LicenceService $licenceService): string
    {
        return $licenceService->selectableSchoolLicenceOverview($toolName)['overall_status'];
    }

    private function isQueueWorking(): bool
    {
        $workerAt = Cache::get('health:worker');
        if (! $workerAt) {
            return true;
        }

        return Carbon::parse($workerAt)->greaterThan(now()->subMinutes(2));
    }

    public function restaurantMenuPlans(Request $request, RestaurantService $restaurantService)
    {
        $schoolShort = $request->query('school');
        $school = $schoolShort ? School::where('short_name', $schoolShort)->first() : null;
        abort_if(app(SchoolToolModuleStatusService::class)->rolloutDecision('restaurant', $request->user(), $school) === false, 403);

        $plans = $restaurantService->visibleMenuPlansForSchool($school);

        return response()->json([
            'plans' => RestaurantMenuPlanResource::collection($plans),
        ]);
    }

    public function restaurantMenuPlanPrint(int $id, RestaurantService $restaurantService, RestaurantMenuPlanPdfService $pdfService): Response
    {
        $plan = $restaurantService->findVisibleMenuPlan($id);

        if (! $plan) {
            abort(404, 'Menüplan nicht gefunden.');
        }

        abort_if(app(SchoolToolModuleStatusService::class)->rolloutDecision('restaurant', Auth::user(), $plan->school) === false, 404);

        $pdf = $pdfService->publicPdf($plan);

        return response($pdf['content'], 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => HeaderUtils::makeDisposition('attachment', $pdf['name']),
            'Cache-Control' => 'private, no-store, max-age=0',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    public function restaurantCheckEmail(
        RestaurantCheckEmailRequest $request,
        RestaurantHomepageAuthService $authService
    ) {
        return response()->json(
            $authService->verifyEmailForAccountLookup($request->validated()['data'])
        )->header('Cache-Control', 'private, no-store');
    }

    public function restaurantRegisterUser(
        RestaurantRegisterUserRequest $request,
        RestaurantHomepageAuthService $authService
    ) {
        $authService->assertVerifiedLookup($request->validated()['data']);

        return response()->json(
            $authService->register($request->validated()['data'])
        );
    }

    public function restaurantSendLoginCode(
        RestaurantSendLoginCodeRequest $request,
        RestaurantHomepageAuthService $authService
    ) {
        $authService->assertVerifiedLookup($request->validated()['data']);

        return response()->json(
            $authService->sendLoginCode($request->validated()['data'])
        );
    }

    public function restaurantLoginWithCode(
        RestaurantLoginWithCodeRequest $request,
        RestaurantHomepageAuthService $authService
    ) {
        $authService->assertVerifiedLookup($request->validated()['data']);

        return response()->json(
            $authService->loginWithCode($request->validated()['data'])
        );
    }

    public function restaurantLoginWithPassword(
        RestaurantLoginWithPasswordRequest $request,
        RestaurantHomepageAuthService $authService
    ): JsonResponse {
        return response()->json(
            $authService->loginWithPassword($request->validated()['data'])
        )->header('Cache-Control', 'private, no-store');
    }

    public function restaurantVerifyPasswordCode(Request $request, RestaurantHomepageAuthService $authService): JsonResponse
    {
        $validated = $request->validate([
            'data' => ['required', 'array'],
            'data.school_id' => ['required', 'integer', 'exists:schools,id'],
            'data.email' => ['required', 'email', 'max:255'],
            'data.token_2fa' => ['required', 'string', 'digits:6'],
        ]);

        return response()->json(
            $authService->verifyPasswordCode($validated['data'])
        )->header('Cache-Control', 'private, no-store');
    }

    public function restaurantConfirmEmail(
        RestaurantConfirmEmailRequest $request,
        RestaurantHomepageAuthService $authService
    ) {
        $authService->assertVerifiedLookup($request->validated()['data']);

        return response()->json(
            $authService->confirmEmail($request->validated()['data'])
        );
    }

    public function restaurantChangePassword(
        RestaurantChangePasswordRequest $request,
        RestaurantHomepageAuthService $authService
    ) {
        return response()->json(
            $authService->changePassword($request, $request->validated('data'))
        )->header('Cache-Control', 'private, no-store');
    }

    public function restaurantStoreSepaMandate(
        RestaurantSepaStoreRequest $request,
        RestaurantSepaMandateService $restaurantSepaMandateService
    ) {
        $data = $request->validated()['data'];
        $user = $restaurantSepaMandateService->actorForFlow($request->user(), (string) $data['flow_uuid']);

        return response()->json(
            $restaurantSepaMandateService->submitMandate($user, $data, (string) $request->ip())
        );
    }

    public function restaurantConfirmSepaMandateCode(
        RestaurantSepaConfirmCodeRequest $request,
        RestaurantSepaMandateService $restaurantSepaMandateService
    ) {
        $data = $request->validated()['data'];
        $user = $restaurantSepaMandateService->actorForFlow($request->user(), (string) $data['flow_uuid']);

        return response()->json(
            $restaurantSepaMandateService->confirmCode($user, $data, (string) $request->ip())
        );
    }

    public function restaurantResendSepaMandateCode(
        RestaurantSepaResendCodeRequest $request,
        RestaurantSepaMandateService $restaurantSepaMandateService
    ) {
        $data = $request->validated()['data'];
        $user = $restaurantSepaMandateService->actorForFlow($request->user(), (string) $data['flow_uuid']);

        return response()->json(
            $restaurantSepaMandateService->resendCode($user, $data, (string) $request->ip())
        );
    }

    public function restaurantCompleteSepaMandate(
        RestaurantSepaCompleteRequest $request,
        RestaurantSepaMandateService $restaurantSepaMandateService
    ) {
        $data = $request->validated()['data'];
        $user = $restaurantSepaMandateService->actorForFlow($request->user(), (string) $data['flow_uuid']);

        return response()->json(
            $restaurantSepaMandateService->completeFlow($user, $data, (string) $request->ip())
        );
    }

    public function restaurantConfirmUser(
        RestaurantConfirmUserRequest $request,
        RestaurantHomepageAuthService $authService,
        LicenceService $licenceService
    ) {
        $validated = $request->validated();
        $user = $this->restaurantApprovalApplicant($request, $validated);

        $this->ensureRestaurantLicenceForSchool($user->selectedSchool, $licenceService);
        $wasConfirmed = $authService->confirmPendingRestaurantUser((int) $validated['user_id'], (string) $validated['token']);

        return response()->view('homepage.restaurant-approval-response', [
            'title' => $wasConfirmed
                ? 'Benutzer wurde erfolgreich bestätigt.'
                : 'Benutzer konnte nicht bestaetigt werden.',
            'subtitle' => $this->restaurantApprovalSubtitle($user),
            'text' => $wasConfirmed
                ? 'Die Freischaltung fuer das Restaurant wurde bearbeitet.'
                : 'Die Anfrage wurde eventuell bereits bearbeitet oder die E-Mail-Adresse ist noch nicht bestaetigt.',
            'status' => $wasConfirmed ? 'BESTAETIGT' : 'NICHT BESTAETIGT',
            'back_url' => url('/homepage/restaurant?school='.$user->selectedSchool?->short_name),
        ])->header('Cache-Control', 'private, no-store')->header('Referrer-Policy', 'no-referrer');
    }

    public function restaurantConfirmUserPrompt(RestaurantConfirmUserRequest $request)
    {
        return $this->restaurantApprovalPrompt(
            $request,
            'Restaurantbenutzer bestätigen',
            'Bestätigen',
            'homepage.restaurant.confirm-user.store',
        );
    }

    public function restaurantRejectUser(
        RestaurantConfirmUserRequest $request,
        RestaurantHomepageAuthService $authService,
        LicenceService $licenceService
    ) {
        $validated = $request->validated();
        $user = $this->restaurantApprovalApplicant($request, $validated);

        $this->ensureRestaurantLicenceForSchool($user->selectedSchool, $licenceService);

        $wasRejected = $authService->rejectPendingRestaurantUser((int) $validated['user_id'], (string) $validated['token']);

        return response()->view('homepage.restaurant-approval-response', [
            'title' => $wasRejected
                ? 'Benutzer wurde abgelehnt.'
                : 'Benutzer konnte nicht abgelehnt werden.',
            'subtitle' => $this->restaurantApprovalSubtitle($user),
            'text' => $wasRejected
                ? 'Die Restaurantanmeldung wurde abgelehnt.'
                : 'Die Anfrage wurde eventuell bereits bearbeitet oder kann nicht mehr abgelehnt werden.',
            'status' => $wasRejected ? 'ABGELEHNT' : 'NICHT ABGELEHNT',
            'back_url' => url('/homepage/restaurant?school='.$user->selectedSchool?->short_name),
        ])->header('Cache-Control', 'private, no-store')->header('Referrer-Policy', 'no-referrer');
    }

    public function restaurantRejectUserPrompt(RestaurantConfirmUserRequest $request)
    {
        return $this->restaurantApprovalPrompt(
            $request,
            'Restaurantbenutzer ablehnen',
            'Ablehnen',
            'homepage.restaurant.reject-user.store',
        );
    }

    public function logout()
    {
        if (Auth::check()) {
            Auth::guard('web')->logout();
        }
        Auth::guard('register')->logoutCurrentDevice();

        session()->invalidate();
        session()->regenerateToken();

        return response()->json(['status' => 'OK']);
    }

    private function ensureRestaurantLicenceForSchool(?School $school, LicenceService $licenceService): void
    {
        $status = $licenceService->licenceStatus($school, 'Restaurant');

        if ($status === 'active') {
            return;
        }

        abort(403, $status === 'expired' ? 'Lizenz abgelaufen.' : 'Lizenz nicht vorhanden.');
    }

    private function restaurantApprovalPrompt(
        RestaurantConfirmUserRequest $request,
        string $title,
        string $buttonLabel,
        string $routeName,
    ) {
        $validated = $request->validated();
        $user = $this->restaurantApprovalApplicant($request, $validated);
        $this->ensureRestaurantLicenceForSchool($user->selectedSchool, app(LicenceService::class));

        return response()->view('homepage.restaurant-approval-response', [
            'title' => $title,
            'subtitle' => $this->restaurantApprovalSubtitle($user),
            'text' => 'Bitte bestätigen Sie diese Aktion ausdrücklich.',
            'status' => 'BESTÄTIGUNG ERFORDERLICH',
            'form_url' => URL::temporarySignedRoute($routeName, min(now()->addMinutes(15)->timestamp, (int) $request->query('expires')), $validated),
            'button_label' => $buttonLabel,
            'back_url' => null,
        ])->header('Cache-Control', 'private, no-store')->header('Referrer-Policy', 'no-referrer');
    }

    /** @param array{user_id: int|string, token: string} $data */
    private function restaurantApprovalApplicant(RestaurantConfirmUserRequest $request, array $data): User
    {
        $actor = $request->user();
        abort_unless($actor instanceof User && $actor->school_id && ! $actor->isExplicitlyInactive()
            && $actor->hasAnyRole(['admin', 'lunch_admin'])
            && ! app(ImpersonateManager::class)->isImpersonating()
            && app(ImpersonationSession::class)->authorizePrivilegedSession($request->session(), $actor), 403);

        $applicant = User::query()->where('school_id', $actor->school_id)->findOrFail((int) $data['user_id']);
        abort_unless($applicant->hasRole('lunch_candidate') && $applicant->email_verified_at
            && ! $applicant->restaurant_confirmed_at && ! $applicant->isExplicitlyInactive()
            && $applicant->token_2fa_2_expires_at && Carbon::parse($applicant->token_2fa_2_expires_at)->isFuture()
            && hash_equals((string) $applicant->token_2fa_2, $data['token']), 410, 'Die Freigabe ist abgelaufen oder bereits erledigt.');

        return $applicant;
    }

    private function restaurantApprovalSubtitle(User $user): string
    {
        $fullName = trim(implode(' ', array_filter([
            trim((string) $user->last_name),
            trim((string) $user->first_name),
        ])));

        if ($fullName === '') {
            return trim((string) $user->email);
        }

        return $fullName.' ('.trim((string) $user->email).')';
    }

    private function restaurantAuthUser(?School $school): ?User
    {
        $authUser = Auth::user();

        if (! $authUser instanceof User) {
            return null;
        }

        if (! $authUser->hasRole('lunch_user')) {
            return null;
        }

        if ($school && (int) $authUser->school_id !== (int) $school->id) {
            return null;
        }

        return $authUser;
    }
}
