<?php

namespace App\Services;

use App\Enums\AdminEmailCodePurpose;
use App\Models\School;
use App\Models\SchoolTool;
use App\Models\Teacher;
use App\Models\User;
use App\Notifications\StandardEmail;
use Illuminate\Support\Facades\Notification;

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

    public function getAllTeachersNotInUsers(string $email): array
    {
        $teachers = Teacher::where('email', $email)->get();

        $teachers = $teachers->filter(function ($teacher) {
            return ! User::where('email', $teacher->email)
                ->where('school_id', $teacher->school_id)
                ->exists();
        });

        if ($teachers->isEmpty()) {
            return [
                'step' => 'NEW_TEACHER_NO_TEACHER',
                'email' => $email,
                'school' => null,
                'school_id' => null,
                'schools' => null,
            ];
        }

        $schoolIds = $teachers->pluck('school_id')->unique();
        $schools = School::whereIn('id', $schoolIds)->get(['id', 'long_name']);

        if ($schools->count() === 1) {
            $school = $schools->first();

            return [
                'step' => 'NEW_TEACHER_INPUT_CODE',
                'email' => $email,
                'school' => $school,
                'school_id' => $school->id,
                'schools' => null,
            ];
        }

        return [
            'step' => 'NEW_TEACHER_SELECT_SCHOOL',
            'email' => $email,
            'school' => null,
            'school_id' => null,
            'schools' => $schools,
        ];
    }

    public function sendCode(int $schoolId, string $email): void
    {
        abort_if(User::where('school_id', $schoolId)->where('email', $email)->exists(), 404);
        $teacher = Teacher::where('school_id', $schoolId)
            ->where('email', $email)
            ->firstOrFail();

        $school = School::findOrFail($schoolId);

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
