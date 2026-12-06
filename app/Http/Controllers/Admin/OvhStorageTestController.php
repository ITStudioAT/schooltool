<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Services\OvhAutomaticStorageTest;
use App\Services\OvhBucketInventory;
use App\Services\OvhStorageTest;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\StreamedResponse;

class OvhStorageTestController extends Controller
{
    public function __construct(private OvhStorageTest $storageTest) {}

    public function index(Request $request): JsonResponse
    {
        $configured = $this->storageTest->configured();

        return response()->json([
            'configured' => $configured,
            'max_file_bytes' => $this->storageTest->maxFileBytes(),
            'max_batch_files' => OvhStorageTest::MAX_BATCH_FILES,
            'max_batch_bytes' => OvhStorageTest::MAX_BATCH_BYTES,
            'runs' => $configured && $request->boolean('include_runs', true)
                ? $this->storageTest->runs($request->user()->id) : [],
        ]);
    }

    public function start(): JsonResponse
    {
        if (! $this->storageTest->configured()) {
            return response()->json(['message' => 'Der OVH-Testzugang ist noch nicht konfiguriert.'], 503);
        }

        $run = Str::ulid();

        return response()->json(['id' => (string) $run, 'started_at' => $run->getDateTime()->format(DATE_ATOM)], 201);
    }

    public function startAutomatic(Request $request, OvhAutomaticStorageTest $test): JsonResponse
    {
        return response()->json($test->start($request->user()->id), 202);
    }

    public function automaticStatus(Request $request, OvhAutomaticStorageTest $test, string $run): JsonResponse
    {
        return response()->json($test->status($request->user()->id, $run));
    }

    public function automaticOverview(Request $request, OvhAutomaticStorageTest $test): JsonResponse
    {
        return response()->json($test->overview($request->user()->id))->header('Cache-Control', 'private, no-store');
    }

    public function inventory(OvhBucketInventory $inventory, OvhAutomaticStorageTest $test): JsonResponse
    {
        return response()->json($inventory->current($test->inventoryPhase()))->header('Cache-Control', 'private, no-store');
    }

    public function files(Request $request, string $run): JsonResponse
    {
        return response()->json(['files' => $this->storageTest->files($request->user()->id, $run)]);
    }

    public function store(Request $request, string $run): JsonResponse
    {
        $maxKib = intdiv($this->storageTest->maxFileBytes(), 1024);
        $data = $request->validate([
            'file' => ['required', 'file', 'max:'.$maxKib],
            'relative_path' => ['required', 'string', 'max:720'],
        ]);

        return response()->json([
            'file' => $this->storageTest->store($request->user()->id, $run, $data['relative_path'], $data['file']),
        ], 201);
    }

    public function download(Request $request, string $run, string $file): StreamedResponse
    {
        $result = $this->storageTest->contents($request->user()->id, $run, $file);

        return response()->streamDownload(static function () use ($result): void {
            echo $result['contents'];
        }, $result['name'], [
            'Content-Type' => 'application/octet-stream',
            'Cache-Control' => 'private, no-store',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    public function destroy(Request $request, string $run, string $file): Response
    {
        $this->storageTest->delete($request->user()->id, $run, $file);

        return response()->noContent();
    }
}
