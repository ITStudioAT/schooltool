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
    public const DocumentFolders = ['documents', 'mahnungen', 'leistungsabfall', 'nichtbeurteilung'];

    public const WarningFolders = ['mahnungen', 'leistungsabfall', 'nichtbeurteilung'];

    public const WarningId = '[0-9]{4}-[0-9]{2}-[0-9]{2}-[a-f0-9]{64}';

    public const WarningFilename = self::WarningId.'\.pdf';

    public const EduFlowReceiptSuffix = '-eduflow-versandbestaetigung';

    public const WarningDocumentId = self::WarningId.'(?:'.self::EduFlowReceiptSuffix.')?';

    public const WarningDocumentFilename = self::WarningDocumentId.'\.pdf';

    public function __construct(private TeachingCourseStudentActivity $activity) {}

    public static function submissionDirectory(int $schoolId, int $studentId, int $workId): string
    {
        return "teaching/students/{$schoolId}/user-{$studentId}/submissions/{$workId}";
    }

    public static function directWarningDirectory(int $schoolId, int $studentId, int $courseId, string $folder): string
    {
        return "teaching/students/{$schoolId}/user-{$studentId}/documents/{$folder}/kurs-{$courseId}";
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

    public function documents(int $schoolId, array $owners, int $courseId): Builder
    {
        return DB::table('teaching_student_documents')
            ->where('school_id', $schoolId)
            ->whereIn('owner_key', $owners)
            ->where(fn (Builder $query) => $query->whereNull('teaching_course_id')->orWhere('teaching_course_id', $courseId));
    }

    public function store(int $schoolId, string $owner, int $courseId, UploadedFile $upload, string $folder): object
    {
        app(UploadMalwareScanner::class)->assertClean($upload->getPathname());
        $name = self::originalName($upload, 'Dokument');
        $size = $upload->getSize();
        $digest = hash_file('sha256', $upload->getPathname());
        abort_unless($digest !== false, 422, 'Die Datei konnte nicht gelesen werden.');
        $identity = ['teaching-student-document', $schoolId, $owner, $name, $digest];
        $category = $folder === 'documents' ? [] : ['folder' => $folder, 'teaching_course_id' => $courseId];
        $identity = [...$identity, ...array_values($category)];
        $id = Uuid::uuid5(Uuid::NAMESPACE_URL, json_encode($identity, JSON_THROW_ON_ERROR))->toString();
        $disk = TeachingWorkSubmissions::writeDisk();
        $path = $this->documentPath($schoolId, $owner, $id, $folder);

        return DB::transaction(function () use ($schoolId, $owner, $courseId, $upload, $name, $size, $digest, $id, $disk, $path, $category): object {
            $documents = $this->documents($schoolId, [$owner], $courseId);
            $documents->upsert([[
                'id' => $id,
                'school_id' => $schoolId,
                'owner_key' => $owner,
                'name' => $name,
                'size' => $size,
                'sha256' => $digest,
                'storage_disk' => $disk,
                'created_at' => now(),
                ...$category,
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

    public function documentPath(int $schoolId, string $owner, string $id, ?string $folder = null): string
    {
        $directory = "teaching/students/{$schoolId}/{$owner}/documents";
        if ($folder === null || $folder === 'documents') {
            return "{$directory}/{$id}";
        }

        abort_unless(in_array($folder, self::DocumentFolders, true), 404);

        return "{$directory}/{$folder}/{$id}";
    }
}
