<?php

namespace App\Services;

use App\Jobs\Teaching\Import116Job;
use App\Models\Import116;
use App\Models\School;
use App\Models\Schoolyear;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;
use ZipArchive;

class StudentEmailZipImportService
{
    public function __construct(private readonly UserService $accounts) {}

    public function prepare(string $path, User $actor, ?string $expectedPreview = null): array
    {
        $schoolId = (int) $actor->school_id;
        $yearId = (int) $actor->schoolyear_id;
        abort_unless(Schoolyear::query()->where('school_id', $schoolId)->whereKey($yearId)->exists(), 422,
            'Kein persönliches Schuljahr ausgewählt.');
        $manifest = $this->verifiedManifest($path, $schoolId, $yearId);

        return DB::transaction(function () use ($manifest, $actor, $schoolId, $yearId, $expectedPreview): array {
            School::query()->lockForUpdate()->findOrFail($schoolId);
            $students = Import116::query()->where('school_id', $schoolId)->where('schoolyear_id', $yearId)
                ->whereNotNull('exists_date')->whereIn('student_code', array_column($manifest, 'student_code'))
                ->lockForUpdate()->get()->groupBy('student_code');
            $assignedEmails = Import116::query()->where('school_id', $schoolId)->where('schoolyear_id', $yearId)
                ->whereIn('email', array_column($manifest, 'email'))->lockForUpdate()->pluck('email')->map(fn ($email) => mb_strtolower($email))->flip();
            $accountsUsingEmails = User::query()->where('school_id', $schoolId)
                ->whereIn('email', array_column($manifest, 'email'))->lockForUpdate()->pluck('email')->map(fn ($email) => mb_strtolower($email))->flip();
            $users = User::query()->where('school_id', $schoolId)
                ->whereIn('id', $students->flatten()->pluck('user_id')->filter()->unique())->with('roles')->lockForUpdate()->get()->keyBy('id');

            $updates = [];
            $previewRows = [];
            $fingerprintRows = [];
            $counts = ['total' => count($manifest), 'matched' => 0, 'updated' => 0,
                'skipped_existing' => 0, 'skipped_conflict' => 0, 'unmatched' => 0, 'ambiguous' => 0];

            foreach ($manifest as ['student_code' => $code, 'email' => $email]) {
                $matches = $students->get($code, collect());
                if ($matches->count() !== 1) {
                    $counts['unmatched']++;
                    $counts['ambiguous'] += (int) ($matches->count() > 1);

                    continue;
                }

                $student = $matches->first();
                $counts['matched']++;
                if (filled($student->email)) {
                    $counts['skipped_existing']++;

                    continue;
                }

                $user = $users->get($student->user_id);
                if ($assignedEmails->has($email) || $accountsUsingEmails->has($email)
                    || ($student->user_id && (! $user || $user->isExplicitlyInactive()
                        || (! Import116Job::isPlaceholderEmail($user->email))
                        || ($user->import116_id && (int) $user->import116_id !== $student->id)
                        || $user->roles->contains(fn ($role) => $role->name !== 'student')))) {
                    $counts['skipped_conflict']++;

                    continue;
                }

                $updates[] = [$student, $user, $email];
                $previewRow = [
                    'student_code' => $code,
                    'class' => $student->class,
                    'name' => trim($student->last_name.' '.$student->first_name),
                    'email' => $email,
                ];
                $previewRows[] = $previewRow;
                $fingerprintRows[] = [$student->id, $user?->id, $user?->email, $previewRow];
            }

            $preview = hash('sha256', json_encode([$schoolId, $yearId, $manifest, $counts, $fingerprintRows], JSON_THROW_ON_ERROR));
            if ($expectedPreview === null) {
                return $counts + ['preview' => $preview, 'students' => $previewRows, 'schoolyear_id' => $yearId];
            }

            abort_unless(hash_equals($preview, $expectedPreview), 409, 'Die Zuordnungen haben sich geändert. Erstellen Sie eine neue Vorschau.');
            foreach ($updates as [$student, $user, $email]) {
                if ($user !== null) {
                    $user->email = $email;
                    $this->accounts->revokeAfterEmailChange($user);
                }

                $student->email = $email;
                $student->save();
                $this->accounts->recordSecurityEvent($actor, 'student_email_import', $student->id, [], [
                    'schoolyear_id' => $yearId,
                    'user_id' => $user?->id,
                    'preview' => $preview,
                ]);
                $counts['updated']++;
            }

            return $counts;
        }, attempts: 3);
    }

    private function verifiedManifest(string $path, int $schoolId, int $yearId): array
    {
        $publicKey = config('schooltool.student_email_import_public_keys.'.$schoolId);
        abort_unless(function_exists('sodium_crypto_sign_verify_detached') && is_string($publicKey)
            && preg_match('/\A[0-9a-f]{64}\z/i', $publicKey), 422,
            'Für diese Schule ist kein Schlüssel für signierte E-Mail-Listen eingerichtet.');

        $zip = new ZipArchive;
        if ($zip->open($path) !== true) {
            $this->invalid('Die ZIP-Datei kann nicht gelesen werden.');
        }

        try {
            if ($zip->numFiles !== 2
                || ($zip->statName('student-emails.json')['size'] ?? PHP_INT_MAX) > 1024 * 1024
                || ($zip->statName('student-emails.sig')['size'] ?? PHP_INT_MAX) > 130) {
                $this->invalid('Das ZIP muss student-emails.json und student-emails.sig enthalten.');
            }
            $json = $zip->getFromName('student-emails.json');
            $signature = trim((string) $zip->getFromName('student-emails.sig'));
        } finally {
            $zip->close();
        }

        if (! is_string($json) || ! preg_match('/\A[0-9a-f]{128}\z/i', $signature)
            || ! sodium_crypto_sign_verify_detached(hex2bin($signature), $json, hex2bin($publicKey))) {
            $this->invalid('Die Signatur der E-Mail-Liste ist ungültig.');
        }

        $data = json_decode($json, true, 16);
        $validator = Validator::make(is_array($data) ? $data : [], [
            'purpose' => ['required', 'in:schooltool-student-email-import-v1'],
            'school_id' => ['required', 'integer', 'in:'.$schoolId],
            'schoolyear_id' => ['required', 'integer', 'in:'.$yearId],
            'issued_at' => ['required', 'integer', 'between:'.now()->subDays(7)->timestamp.','.now()->addMinutes(5)->timestamp],
            'students' => ['required', 'array', 'list', 'min:1', 'max:5000'],
            'students.*' => ['required', 'array:student_code,email'],
            'students.*.student_code' => ['required', 'string', 'max:128', 'regex:/\A[A-Za-z0-9_-]+\z/', 'distinct:ignore_case'],
            'students.*.email' => ['required', 'string', 'email:rfc', 'max:255', 'regex:/\A[^@]+@cdgym\.at\z/i', 'distinct:ignore_case'],
        ]);
        if ($validator->fails()) {
            $this->invalid('Die signierte Liste ist abgelaufen, gehört zu einer anderen Schule oder enthält ungültige Zuordnungen.');
        }

        return collect($validator->validated()['students'])->map(fn (array $row): array => [
            'student_code' => $row['student_code'],
            'email' => mb_strtolower($row['email']),
        ])->all();
    }

    private function invalid(string $message): never
    {
        throw ValidationException::withMessages(['file' => $message]);
    }
}
