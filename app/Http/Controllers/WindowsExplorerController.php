<?php

namespace App\Http\Controllers;

use App\Models\User;
use App\Services\WindowsExplorerAccess;
use App\Services\WindowsExplorerPackage;
use App\Services\WindowsExplorerStorage;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Validator;
use Lab404\Impersonate\Services\ImpersonateManager;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\StreamedResponse;

class WindowsExplorerController extends Controller
{
    public function __construct(
        private WindowsExplorerAccess $access,
        private WindowsExplorerStorage $storage,
        private WindowsExplorerPackage $packages,
    ) {}

    public function setup(Request $request): Response
    {
        $user = $request->user('web') === null ? null : $this->browserUser($request);

        return response()->view('admin.windows-explorer-setup', [
            'user' => $user,
            'pilotPackageAvailable' => $user !== null && $this->pilotPackageAvailable(),
            'releasePackageAvailable' => $user !== null && $this->packages->productionRelease() !== null,
            'accessState' => $user === null ? 'none' : $this->access->state($user),
            'justApproved' => $request->session()->get('explorer_approved') === true,
            'showCode' => $request->boolean('verbinden') || $request->session()->get('errors')?->has('code'),
        ])->header('Cache-Control', 'private, no-store');
    }

    public function approve(Request $request): RedirectResponse
    {
        $user = $this->browserUser($request);
        $code = $request->validate(['code' => ['required', 'regex:/\A[a-fA-F0-9]{12}\z/']])['code'];
        [, $root] = $this->storage->scope($user);

        if ($this->access->approve($user, $root, $code)) {
            return to_route('admin.windows-explorer.setup')->with('explorer_approved', true);
        }

        return to_route('admin.windows-explorer.setup', ['verbinden' => 1])
            ->withErrors(['code' => 'Der Code ist abgelaufen oder bereits verwendet. Fordere im Windows-Client einen neuen an.']);
    }

    public function revoke(Request $request): RedirectResponse
    {
        $this->access->revoke($this->browserUser($request));

        return to_route('admin.windows-explorer.setup');
    }

    public function package(Request $request): BinaryFileResponse
    {
        $this->browserUser($request);
        if ($this->pilotPackageAvailable()) {
            return response()->download($this->pilotPackagePath(), 'Schooltool-Explorer.zip', ['Cache-Control' => 'private, no-store']);
        }

        $release = $this->packages->productionRelease();
        abort_if($release === null, 404);

        return response()->download($release['path'], $release['name'], [
            'Cache-Control' => 'private, no-store',
            'Content-Type' => 'application/msix',
            'X-Content-Type-Options' => 'nosniff',
        ])->setPrivate();
    }

    public function start(Request $request): JsonResponse
    {
        $hash = $this->jsonInput($request, ['device_hash' => ['required', 'regex:/\A[a-f0-9]{64}\z/']])['device_hash'];

        return response()->json($this->access->start($hash), 201)->header('Cache-Control', 'private, no-store');
    }

    public function claim(Request $request): JsonResponse
    {
        $input = $this->jsonInput($request, [
            'id' => ['required', 'uuid'],
            'device_secret' => ['required', 'regex:/\A[a-f0-9]{64}\z/'],
        ]);
        $token = $this->access->claim($input['id'], $input['device_secret']);

        return response()->json($token === null ? ['pending' => true] : ['token' => $token], $token === null ? 202 : 200)
            ->header('Cache-Control', 'private, no-store');
    }

    public function listing(Request $request): JsonResponse
    {
        [$client, $root] = $this->clientScope($request);
        $input = $this->jsonInput($request, [
            'path' => ['nullable', 'string', 'max:1024'],
            'cursor' => ['nullable', 'string', 'max:8192'],
            'recursive' => ['sometimes', 'boolean'],
        ]);
        $path = $this->relativePath($input['path'] ?? '');
        $recursive = (bool) ($input['recursive'] ?? false);
        abort_if($recursive && $path !== '', 422, 'Die Bestandsabfrage beginnt im persönlichen Windows-Ordner.');

        return response()->json($this->storage->listing($client, $root, $path, $input['cursor'] ?? null, $recursive))
            ->header('Cache-Control', 'private, no-store');
    }

    public function status(Request $request): Response
    {
        [$client, $root] = $this->clientScope($request);

        return response()->noContent()->withHeaders([
            'Cache-Control' => 'private, no-store',
            'X-Schooltool-Storage-Id' => hash_hmac('sha256', 'windows-explorer:'.$root, config('app.key')),
            'X-Schooltool-Storage-Revision' => $this->storage->revision($client, $root),
        ]);
    }

    public function disconnect(Request $request): Response
    {
        $this->access->revokeDevice($request->bearerToken());

        return response()->noContent()->header('Cache-Control', 'private, no-store');
    }

    public function file(Request $request): StreamedResponse
    {
        [$client, $root] = $this->clientScope($request);
        $input = $this->jsonInput($request, [
            'path' => ['required', 'string', 'max:1024'],
            'version' => ['required', 'regex:/\A"[a-fA-F0-9-]{1,128}"\z/'],
            'offset' => ['required', 'integer', 'min:0', 'max:5497558138880'],
            'length' => ['required', 'integer', 'min:1', 'max:4194304'],
        ]);
        $input['path'] = $this->relativePath($input['path']);

        return $this->storage->file($client, $root, $input);
    }

    private function clientScope(Request $request): array
    {
        [$user, $rootHash] = $this->access->owner($request->bearerToken());
        [$client, $root] = $this->storage->scope($user, $rootHash);
        abort_unless(hash_equals($rootHash, $this->access->rootHash($root)), 403, 'Die Zuordnung hat sich geändert. Verbinde Schooltool erneut.');

        return [$client, $root];
    }

    private function relativePath(string $path): string
    {
        if ($path !== '') {
            abort_if(
                strlen($path) > 1024 || preg_match('~(?:\A|/)(?:\.{1,2}|)(?:/|\z)|[\\\\\x00-\x1f]~', $path),
                422,
                'Ungültiger relativer Pfad.',
            );
        }

        return $path;
    }

    private function jsonInput(Request $request, array $rules): array
    {
        abort_unless($request->isJson(), 415);
        abort_unless($request->expectsJson(), 406);
        // S3 object names are byte-sensitive, including spaces in path segments.
        $input = json_decode($request->getContent(), true);
        abort_unless(is_array($input), 422);

        return Validator::make($input, $rules)->validate();
    }

    private function browserUser(Request $request): User
    {
        $user = $request->user('web');
        abort_unless($user instanceof User, 401);
        abort_unless($this->access->isEligible($user) && ! app(ImpersonateManager::class)->isImpersonating(), 403);

        return $user;
    }

    private function pilotPackagePath(): string
    {
        return storage_path('app/private/windows-explorer/Schooltool-Explorer.zip');
    }

    private function pilotPackageAvailable(): bool
    {
        return app()->isLocal() && is_file($this->pilotPackagePath());
    }
}
