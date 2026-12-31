<?php

namespace App\Http\Controllers\Admin\ABA;

use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\ABA\AbaStartExtractionRequest;
use App\Http\Resources\Admin\ABA\AbaExtractionResource;
use App\Models\Aba;
use App\Models\AbaAnalysisRun;
use App\Services\AbaDocumentExtractionService;
use App\Services\AbaExtractionRunComparisonService;
use App\Services\AbaParselExtractionService;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\StreamedResponse;

class AbaExtractionController extends Controller
{
    public function show(Aba $aba, AbaDocumentExtractionService $extractionService): JsonResponse
    {
        if (! $authUser = $this->userHasRole('scope:aba_module_access')) {
            abort(403, 'Sie haben keine Berechtigung');
        }

        if (! $this->canAccessAba($aba, (int) $authUser->id, (int) $authUser->school_id)) {
            abort(403, 'Sie haben keine Berechtigung');
        }

        $run = $extractionService->latest($aba);

        return response()->json([
            'data' => $run ? new AbaExtractionResource($run) : null,
        ]);
    }

    public function store(AbaStartExtractionRequest $request, Aba $aba, AbaDocumentExtractionService $extractionService): JsonResponse
    {
        if (! $authUser = $this->userHasRole('scope:aba_module_access')) {
            abort(403, 'Sie haben keine Berechtigung');
        }

        if (! $this->canAccessAba($aba, (int) $authUser->id, (int) $authUser->school_id)) {
            abort(403, 'Sie haben keine Berechtigung');
        }

        $overwriteExistingFields = (bool) data_get($request->validated(), 'data.overwrite_existing_fields', false);
        $run = $extractionService->start($authUser, $aba, $overwriteExistingFields);
        $statusCode = in_array($run->status, ['started', 'running'], true) ? 202 : 200;

        return response()->json([
            'data' => new AbaExtractionResource($run),
        ], $statusCode);
    }

    public function showParsel(Aba $aba, AbaParselExtractionService $extractionService): JsonResponse
    {
        if (! $authUser = $this->userHasRole('scope:aba_module_access')) {
            abort(403, 'Sie haben keine Berechtigung');
        }

        if (! $this->canAccessAba($aba, (int) $authUser->id, (int) $authUser->school_id)) {
            abort(403, 'Sie haben keine Berechtigung');
        }

        $run = $extractionService->latest($aba);

        return response()->json([
            'data' => $run ? new AbaExtractionResource($run) : null,
        ]);
    }

    public function storeParsel(Aba $aba, AbaParselExtractionService $extractionService): JsonResponse
    {
        if (! $authUser = $this->userHasRole('scope:aba_module_access')) {
            abort(403, 'Sie haben keine Berechtigung');
        }

        if (! $this->canAccessAba($aba, (int) $authUser->id, (int) $authUser->school_id)) {
            abort(403, 'Sie haben keine Berechtigung');
        }

        $run = $extractionService->start($authUser, $aba);
        $statusCode = in_array($run->status, ['started', 'running'], true) ? 202 : 200;

        return response()->json([
            'data' => new AbaExtractionResource($run),
        ], $statusCode);
    }

    public function compare(
        Aba $aba,
        AbaDocumentExtractionService $documentExtractionService,
        AbaParselExtractionService $parselExtractionService,
        AbaExtractionRunComparisonService $comparisonService,
    ): JsonResponse {
        if (! $authUser = $this->userHasRole('scope:aba_module_access')) {
            abort(403, 'Sie haben keine Berechtigung');
        }

        if (! $this->canAccessAba($aba, (int) $authUser->id, (int) $authUser->school_id)) {
            abort(403, 'Sie haben keine Berechtigung');
        }

        $conventionalRun = $documentExtractionService->latest($aba);
        $parselRun = $parselExtractionService->latest($aba);

        return response()->json([
            'data' => [
                'conventional' => $conventionalRun ? new AbaExtractionResource($conventionalRun) : null,
                'parsel' => $parselRun ? new AbaExtractionResource($parselRun) : null,
                'comparison' => $comparisonService->compare($conventionalRun, $parselRun),
            ],
        ]);
    }

    public function titlePageAsset(Aba $aba, AbaAnalysisRun $run, int $assetIndex): StreamedResponse
    {
        if (! $authUser = $this->userHasRole('scope:aba_module_access')) {
            abort(403, 'Sie haben keine Berechtigung');
        }

        if (! $this->canAccessAba($aba, (int) $authUser->id, (int) $authUser->school_id)) {
            abort(403, 'Sie haben keine Berechtigung');
        }

        if ((int) $run->aba_id !== (int) $aba->id || ! $this->isExtractionRun($run)) {
            abort(404);
        }

        $asset = $this->resolveTitlePageAsset($run, $assetIndex);
        if ($asset === null) {
            abort(404);
        }

        $disk = trim((string) ($asset['asset_disk'] ?? '')) ?: 'local';
        $path = trim((string) ($asset['asset_path'] ?? ''));
        if ($path === '') {
            abort(404);
        }

        $storage = Storage::disk($disk);
        abort_unless($storage->exists($path), 404);
        $stream = $storage->readStream($path);
        abort_unless(is_resource($stream), 404);

        $prefix = stream_get_contents($stream, 8192);
        $mimeType = $prefix === false || $prefix === '' ? null : (new \finfo(FILEINFO_MIME_TYPE))->buffer($prefix);
        $extension = match ($mimeType) {
            'image/png' => 'png',
            'image/jpeg' => 'jpg',
            'image/gif' => 'gif',
            'image/webp' => 'webp',
            'image/bmp', 'image/x-ms-bmp' => 'bmp',
            default => null,
        };
        if ($extension === null) {
            fclose($stream);
            abort(404);
        }

        return response()->stream(static function () use ($stream, $prefix): void {
            try {
                echo $prefix;
                fpassthru($stream);
            } finally {
                fclose($stream);
            }
        }, 200, [
            'Content-Type' => $mimeType,
            'Content-Disposition' => 'inline; filename="titelbild-'.$assetIndex.'.'.$extension.'"',
            'Cache-Control' => 'private, no-store',
            'X-Content-Type-Options' => 'nosniff',
            'Content-Security-Policy' => "sandbox; default-src 'none'; frame-ancestors 'self'",
        ]);
    }

    private function canAccessAba(Aba $aba, int $userId, int $schoolId): bool
    {
        return (int) $aba->school_id === $schoolId && (int) $aba->user_id === $userId;
    }

    private function isExtractionRun(AbaAnalysisRun $run): bool
    {
        return str_starts_with(
            (string) $run->status_message,
            AbaAnalysisRun::EXTRACTION_STATUS_MESSAGE_PREFIX
        );
    }

    /**
     * @return array<string,mixed>|null
     */
    private function resolveTitlePageAsset(AbaAnalysisRun $run, int $assetIndex): ?array
    {
        if ($assetIndex < 0) {
            return null;
        }

        $summary = is_array($run->summary ?? null) ? $run->summary : [];
        $sections = is_array($summary['sections'] ?? null) ? array_values($summary['sections']) : [];
        $titlePageSection = collect($sections)->firstWhere('key', 'title_page');
        $images = is_array(data_get($titlePageSection, 'title_page.images', []))
            ? array_values(data_get($titlePageSection, 'title_page.images', []))
            : [];

        $asset = $images[$assetIndex] ?? null;
        if (! is_array($asset)) {
            return null;
        }

        return $asset;
    }
}
