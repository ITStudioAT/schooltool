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
        $newPath = null;
        $previousPath = null;

        try {
            $saved = DB::transaction(function () use ($entry, $attributes, $pdf, &$newPath, &$previousPath): TeachingCourseStudentEntry {
                if ($entry->exists) {
                    $entry = TeachingCourseStudentEntry::query()->lockForUpdate()->findOrFail($entry->id);
                }

                $entry->fill($attributes);
                if (! $entry->exists) {
                    $entry->save();
                }

                $previousPath = $this->entryPath($entry);
                $directory = $this->directory($entry);
                $filename = Str::uuid().'.pdf';
                $newPath = "$directory/$filename";
                abort_unless(Storage::disk('local')->putFileAs($directory, $pdf, $filename, 'private'), 503, 'Die Original-PDF konnte nicht gespeichert werden.');

                $entry->sokrates_pdf_path = $newPath;
                $entry->save();

                return $entry;
            });
        } catch (Throwable $exception) {
            $this->deletePath($newPath);

            throw $exception;
        }

        $this->deletePath($previousPath);

        return $saved;
    }

    public function download(TeachingCourseStudentEntry $entry): StreamedResponse
    {
        $path = $this->entryPath($entry);
        $disk = Storage::disk('local');
        abort_unless($path && $disk->exists($path), 404);

        return $disk->download($path, 'Sokrates-Fruehwarnung.pdf', [
            'Content-Type' => 'application/pdf',
            'Cache-Control' => 'private, no-store',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    public function remove(TeachingCourseStudentEntry $entry): void
    {
        $this->deletePath($this->entryPath($entry));
    }

    private function entryPath(TeachingCourseStudentEntry $entry): ?string
    {
        $path = $entry->sokrates_pdf_path;

        return is_string($path)
            && dirname($path) === $this->directory($entry)
            && Str::isUuid(basename($path, '.pdf'))
            && str_ends_with($path, '.pdf')
            ? $path
            : null;
    }

    private function directory(TeachingCourseStudentEntry $entry): string
    {
        return "teaching/sokrates/{$entry->teaching_course_id}/{$entry->id}";
    }

    private function deletePath(?string $path): void
    {
        if ($path && ! Storage::disk('local')->delete($path)) {
            report(new \RuntimeException('A private Sokrates PDF could not be removed.'));
        }
    }
}
