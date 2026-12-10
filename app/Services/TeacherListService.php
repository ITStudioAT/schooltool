<?php

namespace App\Services;

use App\Enums\AdminEmailCodePurpose;
use App\Models\School;
use App\Models\SchoolTool;
use App\Models\Teacher;
use App\Models\User;
use App\Notifications\StandardEmail;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Timebox;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Throwable;

class TeacherListService
{
    public function create(int $schoolId, array $data): Teacher
    {
        $short = trim((string) ($data['short'] ?? ''));
        if ($short !== '') {
            $shortExists = Teacher::where('school_id', $schoolId)
                ->where('short', $short)
                ->exists();

            if ($shortExists) {
                abort(409, 'Das Kurzzeichen wird bereits verwendet');
            }

            $data['short'] = $short;
        } else {
            $data['short'] = null;
        }

        $emailExists = Teacher::where('school_id', $schoolId)
            ->where('email', $data['email'])
            ->exists();

        if ($emailExists) {
            abort(409, 'Die E-Mail-Adresse wird bereits verwendet');
        }

        $data['school_id'] = $schoolId;

        return Teacher::create($data);
    }

    public function update(int $schoolId, array $data): Teacher
    {
        $teacher = Teacher::findOrFail($data['id']);
        $short = trim((string) ($data['short'] ?? ''));

        if ($teacher->school_id !== $schoolId) {
            abort(401, 'Diese Änderung kann nicht durchgeführt werden.');
        }

        if ($short !== (string) ($teacher->short ?? '')) {
            if ($short !== '') {
                $shortExists = Teacher::where('school_id', $schoolId)
                    ->whereNot('id', $data['id'])
                    ->where('short', $short)
                    ->exists();

                if ($shortExists) {
                    abort(409, 'Das Kurzzeichen des Lehrers existiert bereits.');
                }
            }
        }

        if ($data['email'] !== $teacher->email) {
            $emailExists = Teacher::where('school_id', $schoolId)
                ->whereNot('id', $data['id'])
                ->where('email', $data['email'])
                ->exists();

            if ($emailExists) {
                abort(409, 'Die E-Mail des Lehrers existiert bereits.');
            }
        }

        $teacher->update([
            'short' => $short !== '' ? $short : null,
            'last_name' => $data['last_name'],
            'first_name' => $data['first_name'],
            'email' => $data['email'],
        ]);

        return $teacher;
    }

    public function deleteTeachers(int $schoolId, array $ids): void
    {
        foreach ($ids as $id) {
            $this->deleteTeacher($schoolId, $id);
        }
    }

    private function deleteTeacher(int $schoolId, int $id): void
    {
        $teacher = Teacher::findOrFail($id);

        if ($teacher->school_id !== $schoolId) {
            return;
        }

        $teacher->delete();
    }

    public function requestEnrollmentCode(int $schoolId, string $email): void
    {
        app(Timebox::class)->call(function () use ($schoolId, $email): void {
            try {
                $this->sendCode($schoolId, $email);
            } catch (HttpExceptionInterface $exception) {
                if (! in_array($exception->getStatusCode(), [404, 429], true)) {
                    Log::warning('A teacher enrollment code could not be queued.', ['status' => $exception->getStatusCode()]);
                }
            } catch (Throwable $exception) {
                Log::warning('A teacher enrollment code could not be queued.', ['exception_type' => $exception::class]);
            }
        }, 400_000);
    }

    public function verifyEnrollmentCode(int $schoolId, string $email, string $code): ?User
    {
        return app(Timebox::class)->call(function (Timebox $timebox) use ($schoolId, $email, $code): ?User {
            try {
                $user = DB::transaction(function () use ($schoolId, $email, $code): ?User {
                    $teacher = Teacher::where('school_id', $schoolId)->where('email', $email)->lockForUpdate()->first();
                    if (! $teacher || User::where('school_id', $schoolId)->where('email', $email)->exists() || ! $this->consumeToken($teacher, $code)) {
                        return null;
                    }

                    return $this->createUserFromTeacher(['school_id' => $schoolId, 'email' => $email])->assignRole('teacher');
                });
            } catch (UniqueConstraintViolationException) {
                return null;
            } catch (HttpExceptionInterface $exception) {
                if ($exception->getStatusCode() === 429) {
                    return null;
                }

                throw $exception;
            }

            if ($user) {
                $timebox->returnEarly();
            }

            return $user;
        }, 400_000);
    }

    public function sendCode(int $schoolId, string $email): void
    {
        abort_if(User::where('school_id', $schoolId)->where('email', $email)->exists(), 404);
        $teacher = Teacher::where('school_id', $schoolId)->where('email', $email)->first();
        abort_unless($teacher, 404);

        $school = School::find($schoolId);
        abort_unless($school, 404);

        $code = app(AdminEmailCodes::class)->issue($teacher, AdminEmailCodePurpose::TeacherEnrollment, $teacher->email, session()->getId());

        $mail = [
            'from_address' => config('schooltool.noreply_email'),
            'from_name' => $school->long_name,
            'logo' => asset('/storage/images/logos/'.$school->logo),
            'subject' => 'Code zum Bestätigen Ihrer Anmeldung',
            'markdown' => 'mails.admin.sendCode',
            'token_2fa' => $code,
            'token-expire-time' => AdminEmailCodes::LIFETIME_MINUTES,
        ];

        Notification::route('mail', EmailAliasResolver::resolveConfigured($email))->notify(new StandardEmail($mail));
    }

    public function checkToken(Teacher $teacher, string $code, bool $consume = false): bool
    {
        return app(AdminEmailCodes::class)->verify($teacher, AdminEmailCodePurpose::TeacherEnrollment, $teacher->email, $code, session()->getId(), $consume);
    }

    public function consumeToken(Teacher $teacher, string $token): bool
    {
        return $this->checkToken($teacher, $token, consume: true);
    }

    public function createUserFromTeacher(array $data): User
    {
        $teacher = Teacher::where('school_id', $data['school_id'])
            ->where('email', $data['email'])
            ->firstOrFail();

        abort_if(User::where('school_id', $teacher->school_id)->where('email', $teacher->email)->exists(), 409,
            'Für diese E-Mail-Adresse besteht bereits ein Konto an dieser Schule.');

        $activeSchoolyearId = SchoolTool::query()
            ->where('school_id', $teacher->school_id)
            ->value('active_schoolyear_id');

        $user = User::create([
            'school_id' => $teacher->school_id,
            'schoolyear_id' => $activeSchoolyearId,
            'short' => $teacher->short,
            'last_name' => $teacher->last_name,
            'first_name' => $teacher->first_name,
            'email' => $teacher->email,
            'password' => null,
        ]);

        $user->email_verified_at = now();
        $user->confirmed_at = now();
        $user->is_active = 1;
        $user->login_at = now();
        $user->login_ip = request()->ip();
        $user->save();

        return $user;
    }
}
