<?php

namespace App\Http\Controllers\Admin\Teaching;

use App\Http\Controllers\Controller;
use App\Models\TeachingCourse;
use App\Models\TeachingCourseStudent;
use App\Services\TeachingStudentFiles;
use App\Services\TeachingWorkSubmissions;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\StreamedResponse;

class CourseStudentFileController extends Controller
{
    public function __construct(private TeachingStudentFiles $files) {}

    public function index(TeachingCourse $course, TeachingCourseStudent $courseStudent): JsonResponse
    {
        Gate::authorize('view', $course);
        ['account' => $account, 'owners' => $owners] = $this->files->folder($course, $courseStudent);
        $documents = $this->files->documents($course->school_id, $owners)->latest()->orderBy('id')->get()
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
                        'url' => route('teaching.work-submissions.download', ['course_work' => $work, 'fileId' => $file['id']], false),
                    ];
                }
            }
            $notices = $course->teachingCourseStudentEntries()->where('user_id', $account->id)
                ->whereNotNull('sokrates_pdf_path')->latest('date')->orderByDesc('id')->get(['id', 'date'])
                ->map(fn ($entry): array => [
                    'name' => 'Sokrates-Fruehwarnung.pdf',
                    'date' => $entry->getRawOriginal('date'),
                    'url' => route('teaching.course-student-entries.sokrates-pdf', $entry->id, false),
                ]);
        }

        return response()->json(['documents' => $documents, 'submissions' => $submissions, 'notices' => $notices])
            ->header('Cache-Control', 'private, no-store');
    }

    public function store(Request $request, TeachingCourse $course, TeachingCourseStudent $courseStudent): JsonResponse
    {
        Gate::authorize('update', $course);
        ['owners' => $owners] = $this->files->folder($course, $courseStudent);
        $upload = $request->validate(['file' => ['required', 'file', 'max:'.TeachingWorkSubmissions::MAX_FILE_KIB]])['file'];
        abort_unless($upload->getSize() > 0, 422, 'Die ausgewählte Datei ist leer.');
        $document = $this->files->store($course->school_id, $owners[0], $upload);

        return response()->json($this->documentPayload($course, $courseStudent, $document), 201)
            ->header('Cache-Control', 'private, no-store');
    }

    public function download(TeachingCourse $course, TeachingCourseStudent $courseStudent, string $documentId): StreamedResponse
    {
        Gate::authorize('view', $course);
        ['owners' => $owners] = $this->files->folder($course, $courseStudent);
        $document = $this->files->documents($course->school_id, $owners)->where('id', $documentId)->first();
        abort_unless($document && in_array($document->storage_disk, ['local', TeachingWorkSubmissions::OVH_DISK], true), 404);
        $path = $this->files->documentPath($course->school_id, $document->owner_key, $document->id);
        ['stream' => $stream, 'size' => $size] = TeachingWorkSubmissions::verifiedContents(
            ['disk' => $document->storage_disk, 'path' => $path],
            ['sha256' => $document->sha256, 'size' => (int) $document->size],
            corruptMessage: 'Die gespeicherte Datei ist unvollständig oder beschädigt.',
            subject: 'Datei',
        );

        return response()->streamDownload(static function () use ($stream): void {
            try {
                fpassthru($stream);
            } finally {
                fclose($stream);
            }
        }, $document->name, [
            'Content-Type' => 'application/octet-stream',
            'Content-Length' => (string) $size,
            'Cache-Control' => 'private, no-store',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    private function documentPayload(TeachingCourse $course, TeachingCourseStudent $courseStudent, object $document): array
    {
        return [
            'id' => $document->id,
            'name' => $document->name,
            'size' => $document->size,
            'created_at' => $document->created_at,
            'url' => route('teaching.course-student-files.download', [
                'course' => $course,
                'courseStudent' => $courseStudent,
                'documentId' => $document->id,
            ], false),
        ];
    }
}
