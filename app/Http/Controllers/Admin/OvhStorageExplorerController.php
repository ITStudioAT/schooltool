<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Services\OvhPersonalFolders;
use App\Services\OvhStorageExplorer;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;
use Symfony\Component\HttpFoundation\StreamedResponse;

class OvhStorageExplorerController extends Controller
{
    public function index(Request $request, OvhStorageExplorer $explorer): JsonResponse
    {
        $inventory = $request->boolean('personal')
            ? $explorer->personalOverview($request->user())
            : $explorer->overview($request->user(), $request->boolean('refresh'));

        return response()->json($inventory)
            ->header('Cache-Control', 'private, no-store');
    }

    public function downloadFile(Request $request, OvhStorageExplorer $explorer): StreamedResponse
    {
        parse_str($request->getQueryString() ?? '', $query);
        $input = Validator::make($query, ['path' => ['required', 'string', 'max:1024']])->validate();

        return $explorer->download($request->user(), $input['path'], $request->boolean('personal'));
    }

    public function createFolder(Request $request, OvhPersonalFolders $folders): JsonResponse
    {
        $input = $this->folderInput($request, ['parent' => ['nullable', 'string', 'max:1024'], 'name' => ['required', 'string', 'max:255']]);

        return $this->operationResponse($folders->create($request->user(), $input['parent'] ?? '', $input['name']), $folders, 201);
    }

    public function renameFolder(Request $request, OvhPersonalFolders $folders): JsonResponse
    {
        $input = $this->folderInput($request, ['source' => ['required', 'string', 'max:1024'], 'name' => ['required', 'string', 'max:255']]);

        return $this->operationResponse($folders->rename($request->user(), $input['source'], $input['name']), $folders);
    }

    public function previewFolderDeletion(Request $request, OvhPersonalFolders $folders): JsonResponse
    {
        $input = $this->folderInput($request, ['source' => ['required', 'string', 'max:1024']]);

        return response()->json($folders->previewDeletion($request->user(), $input['source']))
            ->header('Cache-Control', 'private, no-store');
    }

    public function deleteFolder(Request $request, OvhPersonalFolders $folders): JsonResponse
    {
        $input = $this->folderInput($request, ['source' => ['required', 'string', 'max:1024'], 'token' => ['required', 'uuid']]);

        return $this->operationResponse($folders->delete($request->user(), $input['source'], $input['token']), $folders);
    }

    public function uploadFile(Request $request, OvhPersonalFolders $folders): JsonResponse
    {
        $maxKib = (int) config('schooltool.chunk_uploads.default_max_size_kb', 102400);
        $input = $request->validate(['target' => ['required', 'string', 'json', 'max:2048'], 'file' => ['required', 'file', 'max:'.$maxKib]]);
        $target = json_decode($input['target'], true);
        $path = Validator::make(is_array($target) ? $target : [], ['parent' => ['present', 'string', 'max:1024']])->validate();

        return $this->operationResponse($folders->upload($request->user(), $path['parent'], $input['file']), $folders, 201);
    }

    public function renameFile(Request $request, OvhPersonalFolders $folders): JsonResponse
    {
        $input = $this->folderInput($request, [
            'source' => ['required', 'string', 'max:1024'],
            'name' => ['required', 'string', 'max:255'],
            'change_extension' => ['sometimes', 'boolean'],
        ]);

        return $this->operationResponse($folders->rename(
            $request->user(), $input['source'], $input['name'], file: true, changeExtension: ($input['change_extension'] ?? false) === true,
        ), $folders);
    }

    public function previewFileDeletion(Request $request, OvhPersonalFolders $folders): JsonResponse
    {
        $input = $this->folderInput($request, ['source' => ['required', 'string', 'max:1024']]);

        return response()->json($folders->previewDeletion($request->user(), $input['source'], file: true))
            ->header('Cache-Control', 'private, no-store');
    }

    public function deleteFile(Request $request, OvhPersonalFolders $folders): JsonResponse
    {
        $input = $this->folderInput($request, ['source' => ['required', 'string', 'max:1024'], 'token' => ['required', 'uuid']]);

        return $this->operationResponse($folders->delete($request->user(), $input['source'], $input['token'], file: true), $folders);
    }

    public function transferEntry(Request $request, OvhPersonalFolders $folders): JsonResponse
    {
        $input = $this->folderInput($request, [
            'source' => ['required', 'string', 'max:1024'],
            'parent' => ['present', 'string', 'max:1024'],
            'file' => ['required', 'boolean'],
            'action' => ['required', 'in:copy,move'],
        ]);

        return $this->operationResponse($folders->transfer(
            $request->user(), $input['source'], $input['parent'], (bool) $input['file'], $input['action'],
        ), $folders);
    }

    private function operationResponse(string $path, OvhPersonalFolders $folders, int $status = 200): JsonResponse
    {
        return response()->json(['path' => $path, 'operation_status' => $folders->operationStatus()], $status)
            ->header('Cache-Control', 'private, no-store');
    }

    private function folderInput(Request $request, array $rules): array
    {
        abort_unless($request->isJson(), 415);
        // Keep relative paths byte-exact. Trimming could select a different existing S3 folder.
        $input = json_decode($request->getContent(), true);

        return Validator::make(is_array($input) ? $input : [], $rules)->validate();
    }
}
