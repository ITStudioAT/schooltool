<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Log;

class LogController extends Controller
{
    private const MAX_LOG_BYTES = 2 * 1024 * 1024;

    private const LOG_FILENAME_PATTERN = '/\A[A-Za-z0-9][A-Za-z0-9._-]*\.log\z/';

    public function listLogs(): JsonResponse
    {
        if (! $this->userHasRole(['super_admin'])) {
            abort(403, 'Sie haben keine Berechtigung');
        }

        $logFiles = glob(storage_path('logs/*.log')) ?: [];

        $logs = collect($logFiles)
            ->map(fn (string $path): ?string => $this->resolveContainedLogPath($path))
            ->filter()
            ->map(function (string $path): ?array {
                $size = @filesize($path);
                $modified = @filemtime($path);
                if ($size === false || $modified === false) {
                    return null;
                }

                return [
                    'name' => basename($path),
                    'size' => $this->formatBytes($size),
                    'modified' => date('d.m.Y H:i', $modified),
                ];
            })
            ->filter()
            ->sortByDesc('name')
            ->values();

        return response()->json($logs)->header('Cache-Control', 'private, no-store');
    }

    public function getLog(Request $request): JsonResponse|Response
    {
        if (! $this->userHasRole(['super_admin'])) {
            abort(403, 'Sie haben keine Berechtigung');
        }

        $validated = $request->validate([
            'filename' => ['sometimes', 'nullable', 'string', 'max:255', 'regex:'.self::LOG_FILENAME_PATTERN],
            'lines' => ['sometimes', 'integer', 'between:1,1000'],
            'mode' => ['sometimes', 'string', 'in:first,last'],
        ]);
        $logPath = $this->resolveRequestedLogPath($validated['filename'] ?? null);

        if (! $logPath) {
            return response()->json([
                'error' => 'Log-Datei nicht gefunden',
            ], 404);
        }

        $maxLines = $validated['lines'] ?? 500;
        $mode = $validated['mode'] ?? 'first';

        $file = @fopen($logPath, 'rb');
        if ($file === false) {
            return response()->json([
                'error' => 'Log-Datei konnte nicht gelesen werden',
            ], 500);
        }

        try {
            $size = fstat($file)['size'] ?? 0;
            if ($mode === 'last' && $size > self::MAX_LOG_BYTES && fseek($file, $size - self::MAX_LOG_BYTES) !== 0) {
                return response()->json(['error' => 'Log-Datei konnte nicht gelesen werden'], 500);
            }
            $logContent = stream_get_contents($file, self::MAX_LOG_BYTES + 1);
        } finally {
            fclose($file);
        }

        if ($logContent === false) {
            return response()->json(['error' => 'Log-Datei konnte nicht gelesen werden'], 500);
        }
        $truncated = $size > self::MAX_LOG_BYTES || strlen($logContent) > self::MAX_LOG_BYTES;
        $logContent = substr($logContent, 0, self::MAX_LOG_BYTES);

        $totalLines = substr_count($logContent, "\n");
        if ($logContent !== '' && ! str_ends_with($logContent, "\n")) {
            $totalLines++;
        }
        if ($totalLines > $maxLines) {
            $logContent = $this->sliceLines($logContent, $maxLines, $mode === 'last');
        }

        $response = response($logContent, 200)
            ->header('Content-Type', 'text/plain')
            ->header('Cache-Control', 'private, no-store')
            ->header('X-Lines-Count', min($totalLines, $maxLines))
            ->header('X-Mode', $mode);

        return $truncated
            ? $response->header('X-Log-Truncated', 'true')
            : $response->header('X-Total-Lines', $totalLines);
    }

    private function sliceLines(string $text, int $count, bool $fromEnd): string
    {
        if ($fromEnd) {
            $text = strrev($text);
        }
        $offset = $fromEnd && str_starts_with($text, "\n") ? 1 : 0;
        for ($line = 0; $line < $count; $line++) {
            $offset = strpos($text, "\n", $offset) + 1;
        }

        return $fromEnd ? strrev(substr($text, 0, $offset - 1)) : substr($text, 0, $offset);
    }

    public function deleteLog(Request $request): JsonResponse|Response
    {
        if (! $this->userHasRole(['super_admin'])) {
            abort(403, 'Sie haben keine Berechtigung');
        }

        $validated = $request->validate([
            'filename' => ['required', 'string', 'max:255', 'regex:'.self::LOG_FILENAME_PATTERN],
        ]);
        clearstatcache(true);
        $logPath = $this->resolveRequestedLogPath($validated['filename']);

        if ($logPath === null) {
            return response()->json(['message' => 'Log-Datei nicht gefunden'], 404);
        }

        if (! @unlink($logPath)) {
            return response()->json(['message' => 'Log-Datei konnte nicht gelöscht werden.'], 500);
        }

        return response()->noContent();
    }

    public function restartQueues(): Response
    {
        if (! $this->userHasRole(['super_admin'])) {
            abort(403, 'Sie haben keine Berechtigung');
        }

        try {
            Artisan::call('queue:restart');
        } catch (\Throwable $exception) {
            Log::warning('queue:restart failed during queue restart.', [
                'message' => $exception->getMessage(),
            ]);
        }

        try {
            Artisan::call('horizon:terminate');
        } catch (\Throwable $exception) {
            Log::warning('horizon:terminate failed during queue restart.', [
                'message' => $exception->getMessage(),
            ]);
        }

        return response()->noContent();
    }

    private function resolveRequestedLogPath(?string $filename): ?string
    {
        if ($filename === null) {
            return $this->resolveLogPath();
        }

        return $this->resolveContainedLogPath(storage_path("logs/{$filename}"));
    }

    private function resolveLogPath(): ?string
    {
        $singleLogPath = $this->resolveContainedLogPath(storage_path('logs/laravel.log'));

        if ($singleLogPath !== null) {
            return $singleLogPath;
        }

        $dailyLogs = collect(glob(storage_path('logs/laravel-*.log')) ?: [])
            ->map(fn (string $path): ?string => $this->resolveContainedLogPath($path))
            ->filter()
            ->values()
            ->all();

        if (empty($dailyLogs)) {
            return null;
        }

        usort($dailyLogs, static function (string $a, string $b): int {
            $mtimeCompare = filemtime($b) <=> filemtime($a);

            if ($mtimeCompare !== 0) {
                return $mtimeCompare;
            }

            return strcmp($b, $a);
        });

        return $dailyLogs[0] ?? null;
    }

    private function resolveContainedLogPath(string $path): ?string
    {
        $filename = basename($path);
        if (strlen($filename) > 255 || preg_match(self::LOG_FILENAME_PATTERN, $filename) !== 1 || is_link($path)) {
            return null;
        }

        $logDirectory = realpath(storage_path('logs'));
        $resolvedPath = realpath($path);

        if ($logDirectory === false || $resolvedPath === false) {
            return null;
        }

        if (! is_file($resolvedPath) || dirname($resolvedPath) !== $logDirectory || basename($resolvedPath) !== $filename) {
            return null;
        }

        return $resolvedPath;
    }

    private function formatBytes(int $bytes): string
    {
        if ($bytes < 1024) {
            return $bytes.' B';
        }
        if ($bytes < 1048576) {
            return round($bytes / 1024, 1).' KB';
        }

        return round($bytes / 1048576, 1).' MB';
    }
}
