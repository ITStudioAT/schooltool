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
            $previous = $this->storageReference($entry);
            $entry->fill($attributes);
            if (! $entry->exists) {
                $entry->save();
            }

            $directory = $this->directory($entry, (int) $entry->teachingCourse->school_id);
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

        return response()->streamDownload(static function () use ($stream): void {
            try {
                fpassthru($stream);
            } finally {
                fclose($stream);
            }
        }, 'Sokrates-Fruehwarnung.pdf', [
            'Content-Type' => 'application/pdf',
            'Content-Length' => (string) $size,
            'Cache-Control' => 'private, no-store',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    public function remove(TeachingCourseStudentEntry $entry): void
    {
        $this->deleteReference($this->storageReference($entry));
    }

    /** @return ?array{disk: string, path: string} */
    public function storageReference(TeachingCourseStudentEntry $entry): ?array
    {
        $path = $entry->sokrates_pdf_path;

        if (! is_string($path) || ! str_ends_with($path, '.pdf') || ! Str::isUuid(basename($path, '.pdf'))) {
            return null;
        }
        if ($entry->sokrates_pdf_disk === null && dirname($path) === "teaching/sokrates/{$entry->teaching_course_id}/{$entry->id}") {
            return ['disk' => 'local', 'path' => $path];
        }
        if (in_array($entry->sokrates_pdf_disk, ['local', TeachingWorkSubmissions::OVH_DISK], true)
            && dirname($path) === $this->directory($entry, (int) $entry->teachingCourse?->school_id)) {
            return ['disk' => $entry->sokrates_pdf_disk, 'path' => $path];
        }

        return null;
    }

    public function directory(TeachingCourseStudentEntry $entry, int $schoolId): string
    {
        return "teaching/students/{$schoolId}/user-{$entry->user_id}/documents/sokrates/{$entry->id}";
    }

    private function deleteReference(?array $reference): void
    {
        if ($reference) {
            TeachingWorkSubmissions::cleanupUncommittedFile($reference['disk'], $reference['path']);
        }
    }
}
