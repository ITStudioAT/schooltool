<?php

namespace App\Services;

use App\Enums\AdminEmailCodePurpose;
use App\Http\Resources\Homepage\RegisterDateBookingResource;
use App\Http\Resources\Homepage\RegisterDateResource;
use App\Http\Resources\Homepage\RegisterResource;
use App\Http\Resources\Homepage\SchoolResource;
use App\Http\Resources\Homepage\UserResource;
use App\Models\Register;
use App\Models\RegisterDate;
use App\Models\RegisterDateBooking;
use App\Models\School;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;

class RegisterService
{
    public function book(User $user, array $data): array
    {
        return DB::transaction(function () use ($data, $user): array {
            $register = Register::query()
                ->whereKey((int) $data['register_id'])
                ->where('school_id', $user->school_id)
                ->lockForUpdate()
                ->firstOrFail();

            if ((int) $user->register_id !== (int) $register->id) {
                abort(403, 'Diese Registrierung ist Ihrem Benutzerkonto nicht zugeordnet.');
            }

            if (! $register->is_active) {
                abort(403, 'Die Registrierung ist geschlossen. Die Buchung konnte nicht durchgeführt werden.');
            }

            abort_if(! $register->allow_siblings && ! empty($data['siblings']), 422, 'Dieses Formular erlaubt keine zusätzlichen Kinder.');

            $registerDate = RegisterDate::query()
                ->whereKey((int) $data['register_date_id'])
                ->where('register_id', $register->id)
                ->where('school_id', $register->school_id)
                ->where('schoolyear_id', $register->schoolyear_id)
                ->lockForUpdate()
                ->firstOrFail();

            if ($registerDate->is_locked) {
                abort(403, 'Der Termin ist gesperrt. Die Buchung konnte nicht durchgeführt werden.');
            }

            $dateBookingsCount = RegisterDateBooking::query()
                ->where('register_date_id', $registerDate->id)
                ->count();

            if ($registerDate->max_registrations !== 0 && $dateBookingsCount >= $registerDate->max_registrations) {
                abort(403, 'Der Termin ist bereits ausgebucht. Die Buchung konnte nicht durchgeführt werden.');
            }

            $registerBookingsCount = RegisterDateBooking::query()
                ->where('register_id', $register->id)
                ->count();

            if ($register->max_registrations !== 0 && $registerBookingsCount >= $register->max_registrations) {
                abort(403, 'Die Registrierung ist bereits ausgebucht. Die Buchung konnte nicht durchgeführt werden.');
            }

            $existingBooking = RegisterDateBooking::query()
                ->where('register_date_id', $registerDate->id)
                ->where('user_id', $user->id)
                ->exists();

            if ($existingBooking) {
                abort(403, 'Sie haben bereits eine Buchung. Bitte stornieren Sie diese zuerst.');
            }

            $userBookings = RegisterDateBooking::query()->where('register_id', $register->id)->where('user_id', $user->id)->count();
            abort_if($userBookings >= max(1, (int) $register->max_bookings_per_user), 403, 'Für dieses Konto ist die maximale Anzahl an Buchungen erreicht.');

            $booking = app(RegisterDateBookingService::class)->createBooking(
                $registerDate->school_id,
                $registerDate->schoolyear_id,
                $register->id,
                $user->id,
                $data,
            );

            $responseData = $data;
            $responseData['booking_id'] = $booking->id;

            return $responseData;
        }, attempts: 3);
    }

    public function loadRegisterAndUser($user): array
    {
        $school = School::findOrFail($user->school_id);
        $register = Register::query()
            ->where('school_id', $user->school_id)
            ->findOrFail($user->register_id);

        $licenceCheck = $this->checkLicenceAndSchool($school->short_name, 'Anmeldetool');

        if ($licenceCheck['status'] === 'error') {
            return ['status' => 'error', 'message' => $licenceCheck['message']];
        }

        $config = [
            'logo' => $school->logo,
            'version' => config('schooltool.version', 'x.x.x'),
            'copyright' => config('schooltool.copyright', ''),
            'title' => 'Anmeldetool',
            'school' => new SchoolResource($school),
            'user' => new UserResource($user),
        ];

        $registerDates = RegisterDate::withCount('bookings')
            ->where('register_id', $register->id)
            ->orderBy('date')
            ->orderBy('from')
            ->get();

        if (! $register->show_supervisor) {
            $registerDates->each(function (RegisterDate $date): void {
                $date->supervisor = null;
            });
        }

        $dates = $registerDates
            ->pluck('date')
            ->unique()
            ->map(function ($date) {
                $carbon = Carbon::parse($date)->locale('de');

                return [
                    'date' => $carbon->toDateString(),
                    'weekday' => ucfirst($carbon->translatedFormat('l')),
                ];
            })
            ->values();

        $bookings = RegisterDateBooking::with('registerDate')
            ->where('register_id', $register->id)
            ->where('user_id', $user->id)
            ->orderBy('register_date_id')
            ->get();

        return [
            'status' => 'ok',
            'config' => $config,
            'register' => new RegisterResource($register),
            'register_dates' => RegisterDateResource::collection($registerDates),
            'dates' => $dates,
            'bookings' => RegisterDateBookingResource::collection($bookings),
        ];
    }

    public function checkLicenceAndSchool(string $schoolShort, string $app): array
    {
        $licenceService = new LicenceService;

        $school = School::where('short_name', $schoolShort)->first();
        $isSchoolValid = $school !== null;
        $licence = $licenceService->findToolLicence($app);
        $isLicenceValid = $licenceService->schoolStatusForLicence($school, $licence) === 'active';

        return [
            'status' => 'ok',
            'isSchoolValid' => $isSchoolValid,
            'school' => $school,
            'isLicenceValid' => $isLicenceValid,
            'licence' => $isLicenceValid ? $licence : null,
        ];
    }

    public function requireOpenRegister(int $schoolId, int $registerId): Register
    {
        return Register::query()
            ->where('school_id', $schoolId)
            ->where('is_active', true)
            ->findOrFail($registerId);
    }

    public function findViewableBy(User $user, int $registerId): Register
    {
        $registerQuery = Register::query();

        if (! $user->hasRole('super_admin')) {
            $registerQuery->where('school_id', $user->school_id);
        }

        $register = $registerQuery->findOrFail($registerId);

        Gate::forUser($user)->authorize('view', $register);

        return $register;
    }

    public function setToUser(User $user, int $registerId): Register
    {
        $register = Register::query()
            ->whereKey($registerId)
            ->where('school_id', $user->school_id)
            ->firstOrFail();

        $user->register_id = $register->id;
        $user->save();

        return $register;
    }

    public function toggle(int $registerId): Register
    {
        $register = Register::findOrFail($registerId);
        $register->is_active = ! $register->is_active;
        $register->save();

        return $register;
    }

    public function sendRegistrationCode(array $data): void
    {
        $this->requireOpenRegister($data['school_id'], $data['register_id']);
        $candidate = $this->pendingRegistration($data);
        app(AdminService::class)->sendEmailCode($candidate, AdminEmailCodePurpose::SchoolRegistration, $candidate->email,
            'Code zur Bestätigung der E-Mail-Adresse', $this->codeContext($data));
    }

    public function newRegistrationCodeIsValid(array $data, bool $consume = true): bool
    {
        $this->requireOpenRegister($data['school_id'], $data['register_id']);
        $candidate = $this->pendingRegistration($data);

        return app(AdminEmailCodes::class)->verify($candidate, AdminEmailCodePurpose::SchoolRegistration, $candidate->email,
            $data['token_2fa'], $this->codeContext($data), $consume);
    }

    public function completeRegistration(array $data): User
    {
        abort_unless($this->newRegistrationCodeIsValid($data), 401, 'Das Token ist falsch oder abgelaufen');

        return DB::transaction(function () use ($data): User {
            $register = Register::query()->whereKey($data['register_id'])->where('school_id', $data['school_id'])->lockForUpdate()->firstOrFail();
            abort_unless($register->is_active, 403, 'Die Registrierung ist geschlossen.');
            $user = User::query()->createOrFirst([
                'school_id' => $register->school_id,
                'email' => $this->pendingRegistration($data)->email,
            ], [
                'register_id' => $register->id,
                'last_name' => $data['last_name'],
                'first_name' => $data['first_name'] ?? null,
                'phone' => $data['phone'] ?? null,
            ]);
            abort_unless($user->wasRecentlyCreated, 409, 'Bitte starten Sie die Anmeldung erneut.');
            $user->forceFill(['confirmed_at' => now()])->save();
            $user->verifyCurrentMailbox($user->email);
            $user->assignRole('register_user');

            return $user;
        });
    }

    private function pendingRegistration(array $data): User
    {
        return new User([
            'school_id' => $data['school_id'],
            'email' => mb_strtolower(trim($data['email'])),
        ]);
    }

    public function sendTokenForLogin($user, array $data): array
    {
        $this->requireOpenRegister($user->school_id, $data['register_id']);

        if (! $user->isExplicitlyInactive()) {
            $adminService = new AdminService;
            $adminService->sendEmailCode($user, AdminEmailCodePurpose::SchoolRegistrationLogin, $user->email,
                'Code zur Anmeldung', $this->codeContext($data));
        }

        $data['user_id'] = $user->id;
        $data['step'] = 'LOGIN_TOKEN';

        return $data;
    }

    public function checkToken(User $user, array $data, AdminEmailCodePurpose $purpose, bool $consume = true): bool
    {
        $this->requireOpenRegister($user->school_id, $data['register_id']);
        $user = $user->fresh();

        return $user && ! $user->isExplicitlyInactive()
            && app(AdminEmailCodes::class)->verify($user, $purpose, $user->email, $data['token_2fa'], $this->codeContext($data), $consume);
    }

    private function codeContext(array $data): string
    {
        return session()->getId().':'.(int) $data['register_id'];
    }
}
