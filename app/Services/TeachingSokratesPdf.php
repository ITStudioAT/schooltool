<?php

namespace App\Services;

use App\Models\TeachingCourseStudentEntry;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Throwable;

class TeachingSokratesPdf
{
    public function __construct(private TeachingFileRollback $rollback) {}

    public function hasPdfStructure(UploadedFile $pdf): bool
    {
        $stream = fopen($pdf->getPathname(), 'rb');
        if ($stream === false) {
            return false;
        }

        try {
            $header = fread($stream, 10);
            if ($header === false || preg_match('/^%PDF-[12]\.\d[\r\n]/', $header) !== 1) {
                return false;
            }

            if (fseek($stream, max(0, $pdf->getSize() - 4096)) !== 0) {
                return false;
            }

            $tail = stream_get_contents($stream);

            return $tail !== false && preg_match('/%%EOF\s*\z/', $tail) === 1;
        } finally {
            fclose($stream);
        }
    }

    public function save(TeachingCourseStudentEntry $entry, array $attributes, UploadedFile $pdf): TeachingCourseStudentEntry
    {
        return $this->rollback->transaction(function () use ($entry, $attributes, $pdf): TeachingCourseStudentEntry {
            if ($entry->exists) {
                $entry = TeachingCourseStudentEntry::query()->lockForUpdate()->findOrFail($entry->id);
            }
            $previous = $entry->exists ? $this->storageReference($entry) : null;
            $entry->fill($attributes);
            if (! $entry->exists) {
                $entry->save();
            }

            $directory = self::directory((int) $entry->teachingCourse->school_id, (int) $entry->user_id, (int) $entry->id);
            $filename = Str::uuid().'.pdf';
            $newPath = "$directory/$filename";
            $disk = TeachingWorkSubmissions::writeDisk();
            $this->rollback->track($disk, $newPath);
            try {
                $stored = Storage::disk($disk)->putFileAs($directory, $pdf, $filename, 'private');
            } catch (Throwable) {
                $stored = false;
            }
            abort_unless($stored === $newPath, 503, 'Die Original-PDF konnte nicht gespeichert werden.');

            $entry->sokrates_pdf_path = $newPath;
            $entry->sokrates_pdf_disk = $disk;
            $entry->save();
            DB::afterCommit(fn () => $this->deleteReference($previous));

            return $entry;
        });
    }

    public function download(TeachingCourseStudentEntry $entry): StreamedResponse
    {
        $reference = $this->storageReference($entry);
        abort_unless($reference, 404);
        ['stream' => $stream, 'size' => $size] = TeachingWorkSubmissions::verifiedContents($reference, [], subject: 'Original-PDF');

        return TeachingWorkSubmissions::downloadResponse($stream, $size, 'Sokrates-Fruehwarnung.pdf', 'application/pdf');
    }

    public function remove(TeachingCourseStudentEntry $entry): void
    {
        $this->deleteReference($this->storageReference($entry));
    }

    /** @return ?array{disk: string, path: string} */
    public function storageReference(TeachingCourseStudentEntry $entry): ?array
    {
        if (empty($entry->sokrates_pdf_path)) {
            return null;
        }

        return self::storageReferenceFor((int) $entry->teachingCourse?->school_id, (int) $entry->user_id,
            (int) $entry->teaching_course_id, (int) $entry->id, $entry->sokrates_pdf_path, $entry->sokrates_pdf_disk);
    }

    /** @return ?array{disk: string, path: string} */
    public static function storageReferenceFor(int $school, int $student, int $course, int $entry, mixed $path, mixed $disk): ?array
    {

        if (! is_string($path) || ! str_ends_with($path, '.pdf') || ! Str::isUuid(basename($path, '.pdf'))) {
            return null;
        }
        if ($disk === null && dirname($path) === "teaching/sokrates/{$course}/{$entry}") {
            return ['disk' => 'local', 'path' => $path];
        }
        if ($school > 0 && $student > 0 && in_array($disk, ['local', TeachingWorkSubmissions::OVH_DISK], true)
            && dirname($path) === self::directory($school, $student, $entry)) {
            return ['disk' => $disk, 'path' => $path];
        }

        return null;
    }

    public static function directory(int $school, int $student, int $entry): string
    {
        return "teaching/students/{$school}/user-{$student}/documents/sokrates/{$entry}";
    }

    private function deleteReference(?array $reference): void
    {
        if ($reference) {
            TeachingWorkSubmissions::cleanupUncommittedFile($reference['disk'], $reference['path']);
        }
    }
}
