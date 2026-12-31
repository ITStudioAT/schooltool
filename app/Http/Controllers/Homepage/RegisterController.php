<?php

namespace App\Http\Controllers\Homepage;

use App\Enums\AdminEmailCodePurpose;
use App\Http\Controllers\Controller;
use App\Http\Requests\Homepage\RegisterBookRequest;
use App\Http\Requests\Homepage\RegisterCheckEmailRequest;
use App\Http\Requests\Homepage\RegisterConfirmEmailRequest;
use App\Http\Requests\Homepage\RegisterDeleteBookingRequest;
use App\Http\Requests\Homepage\RegisterLoginTokenRequest;
use App\Http\Requests\Homepage\RegisterSaveUserDataRequest;
use App\Http\Resources\Homepage\LicenceResource;
use App\Http\Resources\Homepage\RegisterResource;
use App\Http\Resources\Homepage\SchoolResource;
use App\Models\Register;
use App\Models\User;
use App\Services\ImpersonationSession;
use App\Services\RegisterDateBookingService;
use App\Services\RegisterService;
use App\Services\SchoolToolModuleStatusService;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Lab404\Impersonate\Services\ImpersonateManager;

class RegisterController extends Controller
{
    public function config(Request $request, RegisterService $service)
    {
        $school_short = $request->query('school');

        if (! is_string($school_short) || trim($school_short) === '') {
            $user = Auth::guard('register')->user() ?? Auth::guard('web')->user();
            $school_short = $user?->selectedSchool?->short_name ?? '';
        }

        $app = 'Anmeldetool';

        $register_data = $service->checkLicenceAndSchool($school_short, $app);

        if ($register_data['status'] == 'error') {
            abort(403, $register_data['message']);
        }

        $isSchoolValid = $register_data['isSchoolValid'];
        $isLicenceValid = $register_data['isLicenceValid'];
        $school = $register_data['school'];
        $licence = $register_data['licence'];

        // Laden der Registers
        $registers = $school
            ? Register::where('school_id', $school->id)->where('is_active', true)->orderBy('name')->get()
            : collect();

        $data = [
            'logo' => $school ? $school->logo : null,
            'version' => config('schooltool.version', 'x.x.x'),
            'copyright' => config('schooltool.copyright', ''),
            'title' => 'Anmeldetool',
            'isSchoolValid' => $isSchoolValid,
            'school' => $isSchoolValid ? new SchoolResource($school) : null,
            'isLicenceValid' => $isLicenceValid,
            'licence' => $isLicenceValid ? new LicenceResource($licence) : null,
            'registers' => $registers ? RegisterResource::collection($registers) : [],
            'health' => [
                'queue_working' => $this->isQueueWorking(),
            ],
        ];

        return response()->json($data, 200);
    }

    public function checkEmail(RegisterCheckEmailRequest $request, RegisterService $registerService)
    {
        $validated = $request->validated();
        $data = $validated['data'];

        // Prüfen, ob es den User bereits gibt
        $user = User::where('school_id', $data['school_id'])->where('email', $data['email'])->first();

        if (app(SchoolToolModuleStatusService::class)->rolloutDecision('register', $user) !== false) {
            if ($user) {
                $registerService->sendTokenForLogin($user, $data);
            } else {
                $registerService->sendRegistrationCode($data);
            }
        }

        $data['step'] = 'EMAIL_TOKEN';

        return response()->json($data, 200)->header('Cache-Control', 'no-store');
    }

    public function confirmEmail(RegisterConfirmEmailRequest $request, RegisterService $registerService)
    {

        $validated = $request->validated();
        $data = $validated['data'];

        $user = User::where('school_id', $data['school_id'])->where('email', $data['email'])->first();
        if ($user) {
            if (! $registerService->checkToken($user, $data, AdminEmailCodePurpose::SchoolRegistration, consume: false)) {
                return $this->completeExistingAccountLogin($user, $data, $registerService);
            }
            $this->assertRegisterRelease($user);
            $data['user_id'] = $user->id;
        } else {
            abort_unless($registerService->newRegistrationCodeIsValid($data, consume: false), 401, 'Das Token ist falsch oder abgelaufen');
            $this->assertRegisterRelease(null);
        }

        $data['step'] = 'ENTER_USER_DATA';
        unset($data['token_2fa']);

        return response()->json($data, 200)->header('Cache-Control', 'no-store');
    }

    public function saveUserData(RegisterSaveUserDataRequest $request, RegisterService $registerService)
    {

        $validated = $request->validated();
        $data = $validated['data'];

        if (isset($data['user_id'])) {
            $user = User::whereKey($data['user_id'])->where('school_id', $data['school_id'])->where('email', $data['email'])->first();
            abort_unless($user && $registerService->checkToken($user, $data, AdminEmailCodePurpose::SchoolRegistration), 401, 'Das Token ist falsch oder abgelaufen');
            $this->assertRegisterRelease($user);
            $this->requireSelectedLoginFactor($user);
            $user->forceFill([
                'last_name' => $data['last_name'],
                'first_name' => $data['first_name'] ?? null,
                'phone' => $data['phone'] ?? null,
                'confirmed_at' => now(),
            ])->save();
            $user->verifyCurrentMailbox($data['email']);
            $user->assignRole('register_user');
        } else {
            $this->assertRegisterRelease(null);
            $user = $registerService->completeRegistration($data);
        }

        Auth::guard('register')->login($user);

        $data['step'] = 'OK';
        $data['user_id'] = $user->id;
        unset($data['token_2fa']);

        return response()->json($data, 200)->header('Cache-Control', 'no-store');
    }

    public function loginToken(RegisterLoginTokenRequest $request, RegisterService $registerService)
    {

        $validated = $request->validated();
        $data = $validated['data'];

        // Prüfen, ob es den User wirklich gibt, wenn nein, kann etwas nicht stimmen
        if (! $user = User::where('id', $data['user_id'])->where('school_id', $data['school_id'])->where('email', $data['email'])->first()) {
            abort(401, 'Das Token ist falsch oder abgelaufen');
        }

        return $this->completeExistingAccountLogin($user, $data, $registerService);
    }

    private function completeExistingAccountLogin(User $user, array $data, RegisterService $registerService): JsonResponse
    {
        if (! $registerService->checkToken($user, $data, AdminEmailCodePurpose::SchoolRegistrationLogin)) {
            abort(401, 'Das Token ist falsch oder abgelaufen');
        }

        $this->requireSelectedLoginFactor($user);
        $this->assertRegisterRelease($user);
        $registerService->setToUser($user, (int) $data['register_id']);
        $user->assignRole('register_user');
        Auth::guard('register')->login($user);

        $data['step'] = 'OK';
        unset($data['token_2fa']);

        return response()->json($data, 200)->header('Cache-Control', 'no-store');
    }

    private function requireSelectedLoginFactor(User $user): void
    {
        if (! $user->login_second_factor_enabled) {
            return;
        }

        $session = request()->session();
        $security = app(ImpersonationSession::class);
        abort_unless(Auth::guard('web')->id() === $user->id && ! Auth::guard('web')->viaRemember()
            && ! app(ImpersonateManager::class)->isImpersonating() && $user->matchesAuthSession($session, 'web')
            && ($security->authorizePrivilegedSession($session, $user) || $security->authorizeAdminPasswordSession($session, $user)),
            423, 'Melden Sie sich zuerst auf der Startseite oder in der Administration mit Ihrem zweiten Faktor an.');
    }

    private function assertRegisterRelease(?User $user): void
    {
        abort_if(app(SchoolToolModuleStatusService::class)->rolloutDecision('register', $user) === false, 403,
            'Diese Anmeldung ist derzeit nicht verfügbar.');
    }

    public function loadRegisterAndUser(RegisterService $service)
    {
        if (! $auth_user = $this->userHasRole(['register_user'])) {
            abort(403, 'Sie haben keine Berechtigung');
        }

        $data = $service->loadRegisterAndUser($auth_user);

        return response()->json($data, 200);
    }

    public function book(RegisterBookRequest $request, RegisterService $service)
    {
        if (! $auth_user = $this->userHasRole(['register_user'])) {
            abort(403, 'Sie haben keine Berechtigung');
        }

        $data = $request->validated()['data'];
        $data['is_notify'] = true;

        $data = $service->book($auth_user, $data);

        return response()->json($data, 200);
    }

    public function deleteBooking(RegisterDeleteBookingRequest $request, RegisterDateBookingService $service)
    {
        if (! $auth_user = $this->userHasRole(['register_user'])) {
            abort(403, 'Sie haben keine Berechtigung');
        }

        $validated = $request->validated();

        $service->deleteBookings($auth_user, [$validated['booking_id']], true, enforceOwnership: true);
    }

    // setActiveRegister

    private function isQueueWorking(): bool
    {
        $workerAt = Cache::get('health:worker');
        if (! $workerAt) {
            return true;
        }

        return Carbon::parse($workerAt)->greaterThan(now()->subMinutes(2));
    }
}
