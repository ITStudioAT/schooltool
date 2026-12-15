<?php

namespace App\Http\Controllers\Admin\Teaching;

use App\Http\Controllers\Controller;
use App\Models\TeachingCourse;
use App\Models\TeachingCourseStudent;
use App\Services\TeachingSokratesPdf;
use App\Services\TeachingStudentFiles;
use App\Services\TeachingWorkSubmissions;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Throwable;

class CourseStudentFileController extends Controller
{
    public function __construct(private TeachingStudentFiles $files) {}

    public function index(TeachingCourse $course, TeachingCourseStudent $courseStudent): JsonResponse
    {
        Gate::authorize('view', $course);
        ['account' => $account, 'owners' => $owners] = $this->files->folder($course, $courseStudent);
        $documents = $this->files->documents($course->school_id, $owners, $course->id)->latest()->orderBy('id')->get()
            ->map(fn (object $document): array => $this->documentPayload($course, $courseStudent, $document));
        $submissions = [];
        $notices = [];

        if ($account !== null) {
            $works = $course->teachingCourseWorks()->whereNotNull('status->portal_submissions')
                ->orderByDesc('id')->cursor();
            foreach ($works as $work) {
                foreach ($work->status['portal_submissions'] ?? [] as $file) {
                    if ((int) ($file['student_id'] ?? 0) !== (int) $account->id || ! empty($file['withdrawn_at'])
                        || ! Str::isUuid($file['id'] ?? '') || TeachingWorkSubmissions::storageReferenceFor($course->school_id, $work->id, $file) === null) {
                        continue;
                    }
                    $submissions[] = [
                        'name' => $file['name'],
                        'title' => $work->title,
                        'url' => $this->downloadUrl('teaching.work-submissions.download', ['course_work' => $work, 'fileId' => $file['id']]),
                    ];
                }
            }
            $notices = $course->teachingCourseStudentEntries()->where('user_id', $account->id)
                ->whereNotNull('sokrates_pdf_path')->latest('date')->orderByDesc('id')->get(['id', 'date', 'type'])
                ->map(fn ($entry): array => [
                    'name' => 'Sokrates-Fruehwarnung.pdf',
                    'date' => $entry->getRawOriginal('date'),
                    'folder' => TeachingSokratesPdf::folderForType($entry->type),
                    'url' => $this->downloadUrl('teaching.course-student-entries.sokrates-pdf', ['course_student_entry' => $entry->id]),
                ]);
        }

        return response()->json(['documents' => $documents, 'submissions' => $submissions, 'notices' => $notices])
            ->header('Cache-Control', 'private, no-store');
    }

    public function store(Request $request, TeachingCourse $course, TeachingCourseStudent $courseStudent): JsonResponse
    {
        Gate::authorize('update', $course);
        ['owners' => $owners] = $this->files->folder($course, $courseStudent);
        $validated = $request->validate([
            'file' => ['required', 'file', 'max:'.TeachingWorkSubmissions::MAX_FILE_KIB],
            'folder' => ['sometimes', 'required', 'string', Rule::in(TeachingStudentFiles::DocumentFolders)],
        ]);
        $upload = $validated['file'];
        abort_unless($upload->getSize() > 0, 422, 'Die ausgewählte Datei ist leer.');
        $document = $this->files->store($course->school_id, $owners[0], $course->id, $upload, $validated['folder'] ?? 'documents');

        return response()->json($this->documentPayload($course, $courseStudent, $document), 201)
            ->header('Cache-Control', 'private, no-store');
    }

    public function download(TeachingCourse $course, TeachingCourseStudent $courseStudent, string $documentId): StreamedResponse
    {
        Gate::authorize('view', $course);
        ['owners' => $owners] = $this->files->folder($course, $courseStudent);
        $document = $this->files->documents($course->school_id, $owners, $course->id)->where('id', $documentId)->first();
        abort_unless($document && in_array($document->storage_disk, ['local', TeachingWorkSubmissions::OVH_DISK], true), 404);
        $path = $this->files->documentPath($course->school_id, $document->owner_key, $document->id, $document->folder ?? null);
        ['stream' => $stream, 'size' => $size] = TeachingWorkSubmissions::verifiedContents(
            ['disk' => $document->storage_disk, 'path' => $path],
            ['sha256' => $document->sha256, 'size' => (int) $document->size],
            corruptMessage: 'Die gespeicherte Datei ist unvollständig oder beschädigt.',
            subject: 'Datei',
        );

        return TeachingWorkSubmissions::downloadResponse($stream, $size, $document->name);
    }

    public function directWarnings(TeachingCourse $course, TeachingCourseStudent $courseStudent, string $folder): JsonResponse
    {
        $directory = $this->warningDirectory($course, $courseStudent, $folder);
        $paths = [];
        $hasFiles = false;
        try {
            foreach (Storage::disk(TeachingWorkSubmissions::OVH_DISK)->getDriver()->listContents($directory, false) as $file) {
                $hasFiles = $hasFiles || $file->isFile();
                if ($file->isFile() && $file->fileSize() > 0) {
                    $paths[] = $file->path();
                }
            }
        } catch (Throwable) {
            abort(503, 'Die Frühwarnungsdateien konnten nicht aus OVH geladen werden.');
        }

        $files = [];
        rsort($paths, SORT_STRING);
        foreach ($paths as $path) {
            $filename = basename($path);
            if (dirname($path) !== $directory || ! preg_match('/\A'.TeachingStudentFiles::WarningDocumentFilename.'\z/', $filename)) {
                continue;
            }

            $date = substr($filename, 0, 10);
            // Keep the authenticated URL extensionless so proxies do not treat it as a static PDF.
            $files[] = [
                'name' => $this->warningDownloadName($filename),
                'date' => $date,
                'url' => route('teaching.course-student-files.direct-warning', [
                    'course' => $course, 'courseStudent' => $courseStudent, 'folder' => $folder,
                    'filename' => pathinfo($filename, PATHINFO_FILENAME),
                ], false),
            ];
        }

        return response()->json($files)->header('Cache-Control', 'private, no-store')->header('X-Warning-Folder-Occupied', $hasFiles ? '1' : '0');
    }

    public function downloadDirectWarning(TeachingCourse $course, TeachingCourseStudent $courseStudent, string $folder, string $filename): StreamedResponse
    {
        $directory = $this->warningDirectory($course, $courseStudent, $folder);
        $filename = Str::finish($filename, '.pdf');
        abort_unless(preg_match('/\A'.TeachingStudentFiles::WarningDocumentFilename.'\z/', $filename) === 1, 404);
        ['stream' => $stream, 'size' => $size] = TeachingWorkSubmissions::verifiedContents(
            ['disk' => TeachingWorkSubmissions::OVH_DISK, 'path' => "{$directory}/{$filename}"],
            ['sha256' => substr($filename, 11, 64)],
            corruptMessage: 'Die gespeicherte PDF stimmt nicht mit ihrer Prüfsumme überein.',
            subject: 'PDF',
        );

        return TeachingWorkSubmissions::downloadResponse($stream, $size, $this->warningDownloadName($filename), 'application/pdf');
    }

    private function warningDownloadName(string $filename): string
    {
        $date = substr($filename, 0, 10);
        $label = preg_match('/\A'.TeachingStudentFiles::WarningFilename.'\z/', $filename) === 1
            ? 'Sokrates-Original'
            : 'edu.FLOW-Versandbestätigung';

        return "{$label}-{$date}.pdf";
    }

    private function warningDirectory(TeachingCourse $course, TeachingCourseStudent $courseStudent, string $folder): string
    {
        Gate::authorize('view', $course);
        ['account' => $account] = $this->files->folder($course, $courseStudent);
        abort_unless($account && in_array($folder, TeachingStudentFiles::WarningFolders, true), 404);

        return TeachingStudentFiles::directWarningDirectory($course->school_id, $account->id, $course->id, $folder);
    }

    private function documentPayload(TeachingCourse $course, TeachingCourseStudent $courseStudent, object $document): array
    {
        return [
            'id' => $document->id,
            'name' => $document->name,
            'folder' => $document->folder ?? 'documents',
            'size' => $document->size,
            'created_at' => $document->created_at,
            'url' => $this->downloadUrl('teaching.course-student-files.download', [
                'course' => $course,
                'courseStudent' => $courseStudent,
                'documentId' => $document->id,
            ]),
        ];
    }

    /** @param array<string, mixed> $parameters */
    private function downloadUrl(string $route, array $parameters): string
    {
        // A browser navigation may omit Referer and Origin, which Sanctum needs to start an API session.
        return route(request()->user('web') === null ? $route : 'browser.'.$route, $parameters, false);
    }
}
