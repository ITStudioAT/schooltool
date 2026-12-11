<?php

namespace App\Services;

use App\Models\McAttempt;
use App\Models\McTest;
use App\Models\TeachingCourseWork;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Arr;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Throwable;

class TeachingWorkSubmissions
{
    public const MAX_FILE_KIB = 20480;

    public const OPEN_TASK_STATUSES = ['released', 'email_delivery', 'manual'];

    /** @return array{channel:string,email:?string}|null */
    public static function method(TeachingCourseWork $work): ?array
    {
        $method = $work->status['submission_method'] ?? null;
        if (($method['channel'] ?? null) === 'portal') {
            return ['channel' => 'portal', 'email' => null];
        }
        if (($method['channel'] ?? null) === 'email' && filter_var($method['email'] ?? '', FILTER_VALIDATE_EMAIL)) {
            return ['channel' => 'email', 'email' => $method['email']];
        }

        return null;
    }

    /** @return list<int> */
    public static function groupAccounts(TeachingCourseWork $work, ?string $date = null, ?array $groups = null): array
    {
        $groups ??= app(TeachingCourseWorkEntrySyncService::class)->groupsForWork($work);
        $ids = collect($groups)->filter(fn (array $group): bool => $date === null || $date === 'all'
            || ($group['date'] ?? $work->date_for_all_groups?->format('Y-m-d')) === $date)
            ->flatMap(fn (array $group): array => $group['student_ids'] ?? [])->map(fn ($id): int => (int) $id)->filter()->unique();

        return $ids->values()->all();
    }

    /** @return list<int> */
    public static function confirmedEmailRecipients(TeachingCourseWork $work, ?array $groups = null): array
    {
        $status = $work->status ?? [];
        if (empty($status['assignment_mail']['batches']) && empty($status['dispatch_notifications'])) {
            return [];
        }
        $groups ??= app(TeachingCourseWorkEntrySyncService::class)->groupsForWork($work);
        $assigned = self::groupAccounts($work, groups: $groups);
        $students = [];
        foreach ($status['assignment_mail']['batches'] ?? [] as $slot => $batch) {
            if (($batch['transport'] ?? null) !== 'postmark') {
                continue;
            }
            $members = $slot === 'all' ? $assigned : self::groupAccounts($work, (string) $slot, $groups);
            foreach ($batch['recipients'] ?? [] as $row) {
                if (in_array((int) ($row['student_id'] ?? 0), $members, true)
                    && in_array($row['state'] ?? null, ['accepted', 'already_sent'], true)
                    && strtotime($row['accepted_at'] ?? '') !== false) {
                    $students[] = (int) $row['student_id'];
                }
            }
        }
        $logs = collect($status['dispatch_logs'] ?? [])->filter(fn (array $log): bool => ($log['origin'] ?? null) === 'dispatch_import'
            && ($log['purpose'] ?? null) === 'tasks' && ($log['recipient_scope'] ?? null) !== 'teacher')->pluck('sha256')->filter()->all();
        foreach ($status['dispatch_notifications'] ?? [] as $receipt) {
            if (($receipt['origin'] ?? null) === 'dispatch_import' && ($receipt['purpose'] ?? null) === 'tasks'
                && in_array($receipt['log_sha256'] ?? null, $logs, true) && strtotime($receipt['sent_at'] ?? '') !== false
                && in_array((int) ($receipt['student_id'] ?? 0), $assigned, true)) {
                $students[] = (int) $receipt['student_id'];
            }
        }

        return array_values(array_unique($students));
    }

    public static function lockReason(TeachingCourseWork $work, bool $lock = false, ?array $groups = null, ?array $startedByTest = null): ?string
    {
        if ($work->studentReleaseEnded()) {
            return 'ended';
        }
        if ((self::method($work)['channel'] ?? null) === 'portal'
            && (self::expired($work) || ! empty($work->status['portal_submission_reopenings']))) {
            return 'deadline';
        }
        if (! empty($work->status['submission_started_at']) || ! empty($work->status['portal_started_student_ids']) || ! empty($work->status['portal_submissions'])
            || self::hasStartedTest($work, $lock, $groups, $startedByTest)) {
            return 'started';
        }
        if (self::confirmedEmailRecipients($work, $groups) !== []) {
            return 'email_sent';
        }
        $pending = collect($work->status['assignment_mail']['batches'] ?? [])->where('transport', 'postmark')
            ->flatMap(fn (array $batch): array => $batch['recipients'] ?? [])
            ->contains(fn (array $row): bool => in_array($row['state'] ?? null, ['sending', 'uncertain'], true));

        return $pending ? 'email_pending' : null;
    }

    private static function hasStartedTest(TeachingCourseWork $work, bool $lock, ?array $groups, ?array $startedByTest): bool
    {
        $scopes = [];
        foreach ($work->status['multiple_choice_tests'] ?? [] as $slot => $binding) {
            $id = (int) ($binding['test_id'] ?? 0);
            if ((int) ($binding['work_id'] ?? 0) === (int) $work->id && $id > 0) {
                $groups ??= app(TeachingCourseWorkEntrySyncService::class)->groupsForWork($work);
                $scopes[$id] = [...($scopes[$id] ?? []), ...self::groupAccounts($work, (string) $slot, $groups)];
            }
        }
        if ($scopes === []) {
            return false;
        }
        if ($startedByTest === null) {
            $course = $work->teachingCourse;
            if (! $course || ! Schema::hasTable('mc_attempts')) {
                return false;
            }
            // The same test row is locked before a participant can start. Read current attempt rows after it.
            $tests = McTest::query()->whereIn('id', array_keys($scopes))->where('owner_id', $course->user_id)
                ->where('schoolyear_id', $course->schoolyear_id)->where('school_id', $course->school_id)->orderBy('id');
            $testIds = ($lock ? $tests->lockForUpdate() : $tests)->pluck('id');
            $attempts = McAttempt::query()->whereIn('test_id', $testIds)->whereNotNull('started_at');
            $startedByTest = ($lock ? $attempts->lockForUpdate() : $attempts)->get(['test_id', 'student_id'])
                ->groupBy('test_id')->map(fn ($rows): array => $rows->pluck('student_id')->all())->all();
        }
        foreach ($scopes as $id => $students) {
            if (array_intersect($students, $startedByTest[$id] ?? []) !== []) {
                return true;
            }
        }

        return false;
    }

    /** @return list<TeachingCourseWork> */
    public static function lockMcStartWorks(McAttempt $attempt): array
    {
        if ($attempt->started_at !== null || $attempt->completed_at !== null) {
            return [];
        }
        $workIds = $attempt->test->deadlineWorks()->modelKeys();

        if ($workIds === []) {
            return [];
        }
        $works = TeachingCourseWork::query()->whereKey($workIds)->orderBy('id')->lockForUpdate()->get();
        foreach ($works as $work) {
            $work->assertStudentReleaseOpen();
        }

        return $works->all();
    }

    /** @param list<TeachingCourseWork> $works */
    public static function recordMcStart(McAttempt $attempt, McTest $test, array $works): void
    {
        if (! $attempt->wasChanged('started_at') || $attempt->started_at === null) {
            return;
        }
        foreach ($works as $work) {
            if (! empty($work->status['submission_started_at']) || ! $test->deadlineWorks()->contains(fn ($linked) => $linked->is($work))) {
                continue;
            }
            foreach ($work->status['multiple_choice_tests'] ?? [] as $slot => $binding) {
                if ((int) ($binding['work_id'] ?? 0) === (int) $work->id && (int) ($binding['test_id'] ?? 0) === (int) $test->id
                    && in_array((int) $attempt->student_id, self::groupAccounts($work, (string) $slot), true)) {
                    $work->update(['status' => [...$work->status, 'submission_started_at' => $attempt->started_at->toIso8601String()]]);
                    break;
                }
            }
        }
    }

    public static function assertCollectionOpen(TeachingCourseWork $work): void
    {
        abort_unless($work->studentReleaseEnded(), 409, 'Abgaben können erst nach „Freigabe beenden“ eingesammelt werden.');
    }

    public static function acceptedMail(TeachingCourseWork $work, User $student, ?int $testId = null): bool
    {
        if ($work->studentReleaseEnded() || self::method($work) === null) {
            return false;
        }
        $release = $work->status['student_distribution'] ?? [];
        $withdrawn = max(strtotime($release['deleted_at'] ?? '') ?: 0, strtotime($release['withdrawn_at'] ?? '') ?: 0);
        if ($testId === null && array_key_exists('accepted_submission_times', $work->getAttributes())) {
            $times = json_decode($work->getAttribute('accepted_submission_times') ?? '[]', true, flags: JSON_THROW_ON_ERROR);

            return collect($times)->contains(fn (string $time): bool => (strtotime($time) ?: 0) > $withdrawn);
        }
        foreach ($work->status['assignment_mail']['batches'] ?? [] as $batch) {
            if (($batch['transport'] ?? null) !== 'postmark' || ! empty($batch['withdrawn_at'])
                || ($testId !== null && ! in_array($testId, $batch['test_ids'] ?? [], true))) {
                continue;
            }
            foreach ($batch['recipients'] ?? [] as $recipient) {
                if ((int) ($recipient['student_id'] ?? 0) === (int) $student->id && ($recipient['state'] ?? null) === 'accepted'
                    && (strtotime($recipient['accepted_at'] ?? '') ?: 0) > $withdrawn) {
                    return true;
                }
            }
        }

        return false;
    }

    public static function expired(TeachingCourseWork $work): bool
    {
        return self::deadline($work)?->isPast() ?? false;
    }

    public static function deadline(TeachingCourseWork $work): ?CarbonImmutable
    {
        $deadline = $work->finalDeadlineInstant();

        return $work->finish_until_time ? $deadline : $deadline?->endOfDay();
    }

    /** @return list<array<string,mixed>> */
    public static function receipts(TeachingCourseWork $work, User $student): array
    {
        return self::groupReceipts($work, [(int) $student->id]);
    }

    /**
     * @param  list<int>  $members
     * @return list<array<string,mixed>>
     */
    public static function groupReceipts(TeachingCourseWork $work, array $members, ?string $groupKey = null): array
    {
        return collect($work->status['portal_submissions'] ?? [])
            ->filter(fn (array $file): bool => $groupKey !== null && array_key_exists('group_key', $file)
                ? $file['group_key'] === $groupKey
                : in_array((int) ($file['student_id'] ?? 0), $members, true))
            ->map(fn (array $file): array => Arr::only($file, ['id', 'name', 'submitted_at', 'withdrawn_at']))
            ->values()->all();
    }

    /** @param list<array<string,mixed>> $receipts */
    public static function groupHasSubmitted(array $receipts): bool
    {
        return collect($receipts)->contains(fn (array $receipt): bool => empty($receipt['withdrawn_at']));
    }

    public const OVH_DISK = 'ovh_submissions';

    public static function writeDisk(): string
    {
        return config('filesystems.teaching_work_submissions') === self::OVH_DISK ? self::OVH_DISK : 'local';
    }

    /** @return ?array{disk: string, path: string} */
    public static function storageReference(TeachingCourseWork $work, array $file): ?array
    {
        return self::storageReferenceFor((int) $work->teachingCourse->school_id, (int) $work->id, $file);
    }

    /** @return ?array{disk: string, path: string} */
    public static function storageReferenceFor(int $schoolId, int $workId, array $file): ?array
    {
        $path = $file['file_path'] ?? null;
        $disk = $file['storage_disk'] ?? 'local';
        if (! in_array($disk, ['local', self::OVH_DISK], true) || ! is_string($path)
            || str_contains($path, '..') || str_contains($path, '\\') || preg_match('/[\x00-\x1f\x7f:]/', $path)
            || str_contains($path, '//') || str_contains($path, '/./') || str_ends_with($path, '/') || str_ends_with($path, '/.')) {
            return null;
        }
        $studentId = filter_var($file['student_id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        if ($studentId !== false) {
            $directory = TeachingStudentFiles::submissionDirectory($schoolId, $studentId, $workId);
            if (str_starts_with($path, $directory.'/') && Str::isUuid(substr($path, strlen($directory) + 1))) {
                return ['disk' => $disk, 'path' => $path];
            }
        }
        $folders = ["teaching/work_submissions/{$schoolId}/{$workId}/", "teaching/work_submissions/{$schoolId}/restored/"];
        if ($disk === 'local') {
            $folders = [...$folders, "teaching/synchronisation/{$schoolId}/", 'teaching/personal_restores/'];
        }

        return Str::startsWith($path, $folders) ? ['disk' => $disk, 'path' => $path] : null;
    }

    public static function archiveKey(?string $disk, string $path): string
    {
        return $disk === null ? $path : $disk."\0".$path;
    }

    public static function matchesIntegrity(array $file, int $size, string $hash): bool
    {
        $expectedHash = $file['sha256'] ?? null;
        $expectedSize = $file['size'] ?? null;

        return ($expectedSize === null || $expectedSize === $size)
            && ($expectedHash === null || (is_string($expectedHash) && hash_equals($expectedHash, $hash)));
    }

    /** @param resource $stream */
    public static function downloadResponse($stream, int $size, string $name, string $mime = 'application/octet-stream'): StreamedResponse
    {
        return response()->streamDownload(static function () use ($stream): void {
            try {
                while (! feof($stream)) {
                    $chunk = fread($stream, 1024 * 1024);
                    if ($chunk === false || ($chunk === '' && ! feof($stream))) {
                        Log::warning('Private teaching file streaming failed.');
                        break;
                    }
                    echo $chunk;
                }
            } finally {
                fclose($stream);
            }
        }, $name, [
            'Content-Type' => $mime,
            'Content-Length' => (string) $size,
            'Cache-Control' => 'private, no-store',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    /**
     * Verify the same bytes that will be sent, before committing to a successful response.
     *
     * @param  array{disk: string, path: string}  $reference
     * @return array{stream: resource, size: int, sha256: string}
     */
    public static function verifiedContents(
        array $reference,
        array $file,
        int $missingStatus = 404,
        string $corruptMessage = 'Die gespeicherte Abgabe ist unvollständig oder beschädigt.',
        string $subject = 'Abgabe',
    ): array {
        abort_unless(self::submissionExists($reference['disk'], $reference['path']), $missingStatus, "Die gespeicherte {$subject} fehlt.");
        $source = null;
        $verified = null;
        $ready = false;
        try {
            $source = Storage::disk($reference['disk'])->readStream($reference['path']);
            $verified = fopen('php://temp/maxmemory:2097152', 'w+b');
            abort_unless(is_resource($source) && is_resource($verified), 503, "Die {$subject} kann derzeit nicht gelesen werden.");
            $size = 0;
            $hash = hash_init('sha256');

            while (! feof($source)) {
                $chunk = fread($source, 1024 * 1024);
                abort_if($chunk === false || ($chunk === '' && ! feof($source)), 503, "Die {$subject} kann derzeit nicht vollständig gelesen werden.");
                $size += strlen($chunk);
                abort_if($size > TeachingBackupArchiveReader::MAX_FILE_BYTES
                    || (is_int($file['size'] ?? null) && $size > $file['size']), 409, $corruptMessage);
                abort_unless(fwrite($verified, $chunk) === strlen($chunk), 503, "Die {$subject} kann derzeit nicht gelesen werden.");
                hash_update($hash, $chunk);
            }

            $digest = hash_final($hash);
            abort_unless(self::matchesIntegrity($file, $size, $digest), 409, $corruptMessage);
            abort_unless(rewind($verified), 503, "Die {$subject} kann derzeit nicht gelesen werden.");
            $ready = true;

            return ['stream' => $verified, 'size' => $size, 'sha256' => $digest];
        } catch (HttpExceptionInterface $exception) {
            throw $exception;
        } catch (Throwable) {
            Log::warning('Private teaching file read failed.', ['disk' => $reference['disk']]);
            abort(503, "Die {$subject} kann derzeit nicht gelesen werden.");
        } finally {
            if (is_resource($source)) {
                fclose($source);
            }
            if (! $ready && is_resource($verified)) {
                fclose($verified);
            }
        }
    }

    /** Prepare and store a private object outside the work row lock. */
    public function prepareUpload(TeachingCourseWork $work, User $student, UploadedFile $upload): array
    {
        $size = $upload->getSize();
        if (! $size) {
            throw ValidationException::withMessages(['file' => 'Die ausgewählte Datei ist leer.']);
        }
        app(UploadMalwareScanner::class)->assertClean($upload->getPathname());
        $name = TeachingStudentFiles::originalName($upload, 'Abgabe');
        $digest = hash_file('sha256', $upload->getRealPath());
        if (! is_string($digest)) {
            throw ValidationException::withMessages(['file' => 'Die ausgewählte Datei konnte nicht gelesen werden.']);
        }
        $personal = collect($work->status['portal_submissions'] ?? [])->where('student_id', $student->id);
        $prepared = ['name' => $name, 'size' => $size, 'sha256' => $digest, 'missing' => [], 'staged' => null];
        $available = false;
        foreach ($work->is_group_work ? [] : $personal as $previous) {
            if (($previous['sha256'] ?? null) !== $digest || ($previous['name'] ?? null) !== $name) {
                continue;
            }
            $reference = self::storageReference($work, $previous);
            if ($reference !== null) {
                try {
                    ['stream' => $stream] = self::verifiedContents($reference, $previous);
                    fclose($stream);
                    $available = true;

                    continue;
                } catch (HttpExceptionInterface $exception) {
                    if (! in_array($exception->getStatusCode(), [404, 409], true)) {
                        throw $exception;
                    }
                }
            }
            $prepared['missing'][$previous['id']] = $reference;
        }
        if ($available) {
            return $prepared;
        }
        if ($prepared['missing'] === []) {
            $this->assertUploadQuota($personal, $size);
        }
        $id = (string) Str::uuid();
        $directory = TeachingStudentFiles::submissionDirectory($work->teachingCourse->school_id, $student->id, $work->id);
        $disk = self::writeDisk();
        $path = $directory.'/'.$id;
        try {
            $stored = Storage::disk($disk)->putFileAs($directory, $upload, $id, ['visibility' => 'private']);
        } catch (Throwable) {
            $stored = false;
        }
        if ($stored !== $path) {
            self::cleanupUncommittedFile($disk, $path);
            Log::warning('Portal submission storage write failed.', ['disk' => $disk]);
            abort(503, 'Die Abgabe konnte nicht gespeichert werden. Bitte versuche es erneut.');
        }
        $prepared['staged'] = ['id' => $id, 'disk' => $disk, 'path' => $path];

        return $prepared;
    }

    /** Save the receipt after repeating the authorization checks under the work row lock. */
    public function recordUpload(TeachingCourseWork $work, User $student, array $prepared, ?string $groupKey = null): bool
    {
        $files = $work->status['portal_submissions'] ?? [];
        $personal = collect($files)->where('student_id', $student->id);
        $repairIndex = null;
        foreach ($work->is_group_work ? [] : $personal as $index => $previous) {
            if (($previous['sha256'] ?? null) !== $prepared['sha256'] || ($previous['name'] ?? null) !== $prepared['name']) {
                continue;
            }
            $reference = self::storageReference($work, $previous);
            if ($reference !== null && $reference !== ($prepared['missing'][$previous['id']] ?? null)) {
                if (! empty($previous['withdrawn_at'])) {
                    $files[$index]['withdrawn_at'] = null;
                    $files[$index]['submitted_at'] = now()->toIso8601String();
                    $work->update(['status' => [...$work->status, 'portal_submissions' => $files]]);
                }

                return false;
            }
            $repairIndex ??= $index;
        }

        $staged = $prepared['staged'];
        abort_unless($staged !== null, 409, 'Die Abgabe wurde gleichzeitig geändert. Bitte versuche es erneut.');
        if ($repairIndex !== null) {
            $files[$repairIndex]['storage_disk'] = $staged['disk'];
            $files[$repairIndex]['file_path'] = $staged['path'];
            $files[$repairIndex]['size'] = $prepared['size'];
            if (! empty($files[$repairIndex]['withdrawn_at'])) {
                $files[$repairIndex]['withdrawn_at'] = null;
                $files[$repairIndex]['submitted_at'] = now()->toIso8601String();
            }
            $work->update(['status' => [...$work->status, 'portal_submissions' => $files]]);

            return true;
        }

        $this->assertUploadQuota($personal, $prepared['size']);
        $files[] = ['id' => $staged['id'], 'student_id' => (int) $student->id, 'student_name' => trim($student->first_name.' '.$student->last_name),
            'name' => $prepared['name'], 'size' => $prepared['size'], 'sha256' => $prepared['sha256'], 'storage_disk' => $staged['disk'],
            'file_path' => $staged['path'], 'submitted_at' => now()->toIso8601String(), 'withdrawn_at' => null,
            'group_key' => $groupKey];
        $work->update(['status' => [...$work->status, 'portal_submissions' => $files]]);

        return true;
    }

    private function assertUploadQuota(Collection $personal, int $size): void
    {
        if ($personal->sum('size') + $size > 100 * 1024 * 1024) {
            throw ValidationException::withMessages(['file' => 'Deine Dateien für diese Aufgabe überschreiten zusammen 100 MB.']);
        }
        if ($personal->count() >= 100) {
            throw ValidationException::withMessages(['file' => 'Für diese Aufgabe sind bereits 100 verschiedene Dateien von dir gespeichert.']);
        }
    }

    public static function submissionExists(string $disk, string $path): bool
    {
        try {
            return Storage::disk($disk)->fileExists($path);
        } catch (Throwable) {
            Log::warning('Portal submission storage lookup failed.', ['disk' => $disk]);
            abort(503, 'Der Dateispeicher ist vorübergehend nicht verfügbar.');
        }
    }

    /** Only delete paths newly allocated by the current failed operation. */
    public static function cleanupUncommittedFile(string $disk, string $path): void
    {
        try {
            if (Storage::disk($disk)->delete($path)) {
                return;
            }
        } catch (Throwable) {
            // Avoid exposing credentials or signed request details in application logs.
        }
        Log::warning('Uncommitted teaching file cleanup failed.', ['disk' => $disk]);
    }

    /** Save after checking the student's submission window under the caller's work row lock. */
    public function withdraw(TeachingCourseWork $work, User $student, string $id): void
    {
        $files = $work->status['portal_submissions'] ?? [];
        $index = collect($files)->search(fn (array $file): bool => $file['id'] === $id && (int) $file['student_id'] === (int) $student->id);
        abort_if($index === false, 404);
        if (empty($files[$index]['withdrawn_at'])) {
            $files[$index]['withdrawn_at'] = now()->toIso8601String();
            $work->update(['status' => [...$work->status, 'portal_submissions' => $files]]);
        }
    }
}
