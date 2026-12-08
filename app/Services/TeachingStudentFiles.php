<?php

namespace App\Services;

use App\Models\TeachingCourse;
use App\Models\TeachingCourseStudent;
use App\Models\User;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Ramsey\Uuid\Uuid;
use Throwable;

class TeachingStudentFiles
{
    public function __construct(private TeachingCourseStudentActivity $activity) {}

    public static function submissionDirectory(int $schoolId, int $studentId, int $workId): string
    {
        return "teaching/students/{$schoolId}/user-{$studentId}/submissions/{$workId}";
    }

    public static function originalName(UploadedFile $upload, string $fallback): string
    {
        $name = basename(str_replace('\\', '/', $upload->getClientOriginalName()));
        $name = mb_substr(trim(preg_replace('/[\x00-\x1f\x7f]/u', '', $name) ?? ''), 0, 220);

        return in_array($name, ['', '.', '..'], true) ? $fallback : $name;
    }

    /** @return array{account: ?User, owners: non-empty-list<string>} */
    public function folder(TeachingCourse $course, TeachingCourseStudent $membership): array
    {
        abort_unless((int) $membership->teaching_course_id === (int) $course->id, 404);
        $account = $this->activity->resolve($membership, $course);
        $owners = $account === null ? [] : ['user-'.$account->id];
        $import = $membership->import116;
        abort_if($membership->import116_id && (! $import || (int) $import->school_id !== (int) $course->school_id
            || (int) $import->schoolyear_id !== (int) $course->schoolyear_id), 404);
        $import ??= $account?->import116;
        if ($import && (int) $import->school_id === (int) $course->school_id && filled($import->student_code)) {
            $owners[] = 'import-'.hash('sha256', $import->student_code);
        }
        abort_if($owners === [], 404);

        return ['account' => $account, 'owners' => $owners];
    }

    public function documents(int $schoolId, array $owners): Builder
    {
        return DB::table('teaching_student_documents')->where('school_id', $schoolId)->whereIn('owner_key', $owners);
    }

    public function store(int $schoolId, string $owner, UploadedFile $upload): object
    {
        $name = self::originalName($upload, 'Dokument');
        $size = $upload->getSize();
        $digest = hash_file('sha256', $upload->getPathname());
        abort_unless($digest !== false, 422, 'Die Datei konnte nicht gelesen werden.');
        $id = Uuid::uuid5(Uuid::NAMESPACE_URL, json_encode(['teaching-student-document', $schoolId, $owner, $name, $digest], JSON_THROW_ON_ERROR))->toString();
        $disk = TeachingWorkSubmissions::writeDisk();
        $path = $this->documentPath($schoolId, $owner, $id);

        return DB::transaction(function () use ($schoolId, $owner, $upload, $name, $size, $digest, $id, $disk, $path): object {
            $documents = $this->documents($schoolId, [$owner]);
            $documents->upsert([[
                'id' => $id,
                'school_id' => $schoolId,
                'owner_key' => $owner,
                'name' => $name,
                'size' => $size,
                'sha256' => $digest,
                'storage_disk' => $disk,
                'created_at' => now(),
            ]], ['id'], ['id']);
            $record = $documents->where('id', $id)->first();
            $disk = $record->storage_disk;
            try {
                if (Storage::disk($disk)->putFileAs(dirname($path), $upload, $id, ['visibility' => 'private']) === $path) {
                    return $record;
                }
            } catch (Throwable) {
                // Storage exceptions may contain a signed request.
            }
            Log::warning('Private student document write failed.', ['disk' => $disk]);
            abort(503, 'Die Datei konnte nicht gespeichert werden. Bitte erneut versuchen.');
        });
    }

    public function documentPath(int $schoolId, string $owner, string $id): string
    {
        return "teaching/students/{$schoolId}/{$owner}/documents/{$id}";
    }
}
