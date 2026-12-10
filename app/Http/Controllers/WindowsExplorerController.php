<?php

namespace App\Http\Controllers;

use App\Models\User;
use App\Services\ImpersonationSession;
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
            'accessState' => $user === null ? 'none' : $this->access->state($user),
            'devices' => $user === null ? [] : $this->access->devices($user),
            'justApproved' => $request->session()->get('explorer_approved') === true,
            'showCode' => $request->boolean('verbinden') || $request->session()->get('errors')?->has('code'),
        ])->header('Cache-Control', 'private, no-store');
    }

    public function approve(Request $request, ImpersonationSession $security): RedirectResponse
    {
        $user = $this->browserUser($request);
        if (! $security->hasRecentMfa($request->session(), $user)) {
            return to_route('admin.windows-explorer.setup', ['verbinden' => 1])
                ->withErrors(['code' => 'Melden Sie sich für die Gerätefreigabe erneut mit Ihrer Authenticator-App an.']);
        }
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

    public function revokeDevice(Request $request, string $device): RedirectResponse
    {
        $this->access->revokeOwnedDevice($this->browserUser($request), $device);

        return to_route('admin.windows-explorer.setup');
    }

    public function package(Request $request): BinaryFileResponse
    {
        $this->browserUser($request);
        $pilot = $this->packages->localPilot($request);
        $package = $pilot ?? $this->packages->productionRelease();
        abort_if($package === null, 404);

        return response()->download($package['path'], $package['name'], [
            'Cache-Control' => 'private, no-store',
            'Content-Type' => $pilot === null ? 'application/msix' : 'application/zip',
            'X-Content-Type-Options' => 'nosniff',
        ])->setPrivate();
    }

    public function start(Request $request): JsonResponse
    {
        $input = $this->jsonInput($request, [
            'device_hash' => ['required', 'regex:/\A[a-f0-9]{64}\z/'],
            'device_key' => ['nullable', 'regex:/\A[A-Za-z0-9+\/]{342}==\z/'],
            'device_name' => ['nullable', 'string', 'max:64', 'regex:/\A[^\p{C}]*\z/u'],
        ]);
        abort_if(empty($input['device_key']), 426, 'Aktualisiere den Windows-Client für eine neue Gerätefreigabe.');

        return response()->json($this->access->start($input['device_hash'], $input['device_key'], $input['device_name'] ?? null), 201)
            ->header('Cache-Control', 'private, no-store');
    }

    public function claim(Request $request): JsonResponse
    {
        $input = $this->jsonInput($request, [
            'id' => ['required', 'uuid'],
            'device_secret' => ['required', 'regex:/\A[a-f0-9]{64}\z/'],
        ]);
        $grant = $this->access->claim($input['id'], $input['device_secret']);

        return response()->json($grant ?? ['pending' => true], $grant === null ? 202 : 200)
            ->header('Cache-Control', 'private, no-store');
    }

    public function challenge(Request $request): JsonResponse
    {
        $id = $this->jsonInput($request, ['id' => ['required', 'uuid']])['id'];

        return response()->json(['challenge' => $this->access->challenge($id)])->header('Cache-Control', 'private, no-store');
    }

    public function renew(Request $request): JsonResponse
    {
        $input = $this->jsonInput($request, [
            'id' => ['required', 'uuid'],
            'challenge' => ['required', 'string', 'max:2048'],
            'signature' => ['required', 'regex:/\A[A-Za-z0-9+\/]{342}==\z/'],
        ]);

        return response()->json($this->access->renew($input['id'], $input['challenge'], $input['signature']))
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
}
