<?php

namespace App\Http\Controllers\Admin\Teaching;

use App\Http\Controllers\Controller;
use App\Jobs\Teaching\Import116Job;
use App\Models\SchoolTool;
use App\Models\Schoolyear;
use App\Models\User;
use App\Services\FileUploadService;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

class FileUploadController extends Controller
{
    public function upload(Request $request, FileUploadService $fileUploadService, string $slug)
    {
        if (! $auth_user = $this->userHasRole(['admin', 'teaching_admin', 'studentstimetables_admin'])) {
            abort(403, 'Sie haben keine Berechtigung');
        }

        $this->ensureAllowedSlug($slug);
        $this->ensureSpreadsheetType($request, $slug);
        $scope = $slug === '116' ? $this->import116Scope($auth_user) : [];
        $id = $fileUploadService->upload($request, 'teaching-import', scope: $scope);

        return response($id, 200)->header('Content-Type', 'text/plain');
    }

    public function uploadNext(Request $request, FileUploadService $fileUploadService, string $slug)
    {
        if (! $auth_user = $this->userHasRole(['admin', 'teaching_admin', 'studentstimetables_admin'])) {
            abort(403, 'Sie haben keine Berechtigung');
        }

        $this->ensureAllowedSlug($slug);
        $this->ensureSpreadsheetType($request, $slug);

        if ($slug === '116') {
            $scope = $this->import116Scope($auth_user);
            $archive = "app/private/{$scope['school_id']}/import116-sources/{$scope['schoolyear_id']}";
            $requiresTimetableData = $request->is('api/admin/students-timetables/import116-upload/*');

            return $fileUploadService->uploadNext($request, $archive, profile: 'teaching-import', scope: $scope,
                afterImmutableUpload: function (string $name, string $originalName, string $checksum) use ($auth_user, $scope, $archive, $requiresTimetableData): void {
                    Import116Job::dispatch((int) $auth_user->id, "$archive/$name", $scope['schoolyear_id'], $originalName,
                        $requiresTimetableData, $scope['school_id'], $checksum);
                });
        }

        $result = $fileUploadService->uploadNext(
            $request,
            "app/private/{$auth_user->school_id}/excel",
            $slug,
            profile: 'teaching-import',
        );

        if ($result instanceof Response) {
            return $result;
        }

        $schoolTool = SchoolTool::firstOrCreate(['school_id' => $auth_user->school_id]);
        $schoolTool->import_166_at = now();
        $schoolTool->save();

        return response($result, 200)->header('Content-Type', 'text/plain');
    }

    public function resumeImport116(Request $request, FileUploadService $fileUploadService): Response
    {
        $actor = $this->userHasRole(['admin', 'teaching_admin', 'studentstimetables_admin']);
        abort_unless($actor, 403, 'Sie haben keine Berechtigung');
        $offset = $fileUploadService->immutableUploadOffset($request, 'teaching-import', $this->import116Scope($actor));

        return response('', 200)->header('Upload-Offset', (string) $offset)->header('Cache-Control', 'no-store');
    }

    private function ensureSpreadsheetType(Request $request, string $slug): void
    {
        $originalName = $request->header('Upload-Name');
        if (! $originalName) {
            return;
        }

        $extension = strtolower(pathinfo($originalName, PATHINFO_EXTENSION));
        $allowedExtensions = $slug === '116' ? ['xlsx'] : ['xlsx', 'xls'];

        if (! in_array($extension, $allowedExtensions, true)) {
            if ($slug === '116') {
                abort(422, 'Import 116 unterstützt nur XLSX-Dateien. Alte XLS-Dateien müssen zuerst als XLSX gespeichert werden.');
            }

            abort(422, 'Nur XLSX- oder XLS-Dateien sind erlaubt.');
        }
    }

    private function ensureAllowedSlug(string $slug): void
    {
        $allowed = ['116', '166'];
        if (! in_array($slug, $allowed, true)) {
            abort(422, 'Unzulässiger Dateiname.');
        }
    }

    /** @return array{school_id: int, schoolyear_id: int} */
    private function import116Scope(User $user): array
    {
        $schoolId = (int) $user->school_id;
        $schoolyearId = (int) $user->schoolyear_id;
        abort_if($schoolyearId === 0, 422, 'Kein persönliches Schuljahr ausgewählt.');
        abort_unless(Schoolyear::query()->where('school_id', $schoolId)->whereKey($schoolyearId)->exists(),
            422, 'Kein gültiges persönliches Schuljahr ausgewählt.');

        return ['school_id' => $schoolId, 'schoolyear_id' => $schoolyearId];
    }
}
