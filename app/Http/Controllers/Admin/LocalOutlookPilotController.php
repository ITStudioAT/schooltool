<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Services\AccessScopeService;
use App\Services\LocalOutlookPilot;
use App\Services\WebUntisClassAdministration;
use App\Support\LocalAbsenceStartDate;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Lab404\Impersonate\Services\ImpersonateManager;

class LocalOutlookPilotController extends Controller
{
    public function __construct(
        private AccessScopeService $accessScope,
        private ImpersonateManager $impersonation,
        private LocalOutlookPilot $outlook,
    ) {}

    public function index(Request $request): JsonResponse
    {
        $owner = $this->owner($request);

        return $this->settings($owner, $this->outlook->accounts($owner));
    }

    public function update(Request $request): JsonResponse
    {
        $owner = $this->owner($request);
        if (is_array($request->input('accounts'))) {
            $request->merge(['accounts' => array_map(
                static fn (mixed $account): mixed => is_string($account) ? mb_strtolower(trim($account)) : $account,
                $request->input('accounts'),
            )]);
        }

        $validated = $request->validate([
            'accounts' => ['present', 'array', 'list', 'max:3'],
            'accounts.*' => ['nullable', 'string', 'max:254', 'email:rfc', 'regex:/@(?:cdgym\.at|bildung\.gv\.at)\z/', 'distinct:ignore_case'],
        ], [
            'accounts.*.email' => 'Bitte eine gültige E-Mail-Adresse eingeben.',
            'accounts.*.regex' => 'Für den Pilot sind @cdgym.at und @bildung.gv.at verfügbar.',
            'accounts.*.distinct' => 'Jedes Outlook-Postfach kann nur einmal eingetragen werden.',
        ]);

        return $this->settings($owner, $this->outlook->save($owner, $validated['accounts']));
    }

    public function connect(Request $request, int $slot): JsonResponse
    {
        return $this->respond($this->outlook->run($this->owner($request), $slot, 'connect'));
    }

    public function subjects(Request $request, int $slot): JsonResponse
    {
        return $this->respond($this->outlook->run($this->owner($request), $slot, 'subjects'));
    }

    public function subjectsForAll(Request $request): JsonResponse
    {
        return $this->respond(['results' => $this->outlook->subjectsForAll($this->owner($request))]);
    }

    public function parentMailForAll(Request $request, WebUntisClassAdministration $administration): JsonResponse
    {
        $owner = $this->owner($request);
        $validated = $request->validate(['download_started' => ['sometimes', 'boolean']]);
        if ($validated['download_started'] ?? false) {
            app(LocalAbsenceStartDate::class)->recordDownload($owner);
        }

        return $this->respond(['results' => $this->outlook->parentMailForAll($owner, $administration)]);
    }

    private function owner(Request $request): User
    {
        abort_unless(
            app()->isLocal()
            && in_array($request->server('REMOTE_ADDR'), ['127.0.0.1', '::1'], true)
            && in_array($request->server('SERVER_ADDR') ?? $request->server('SERVER_NAME'), ['127.0.0.1', '::1', '[::1]', 'localhost'], true)
            && preg_match('/\A(?:localhost|127\.0\.0\.1|\[::1\])(?::[0-9]{1,5})?\z/i', (string) $request->server('HTTP_HOST')) === 1,
            404,
        );

        foreach ($request->headers->keys() as $header) {
            abort_if(str_starts_with($header, 'x-forwarded-') || in_array($header, ['forwarded', 'via', 'x-real-ip', 'cf-connecting-ip'], true), 404);
        }

        $user = $request->user('web');
        abort_unless(
            $user instanceof User
            && ! $this->impersonation->isImpersonating()
            && $user->hasAnyRole($this->accessScope->roleNamesForScope('admin_or_super_admin_access')),
            403,
        );

        return $user;
    }

    private function respond(array $data): JsonResponse
    {
        return response()->json($data, headers: ['Cache-Control' => 'private, no-store']);
    }

    private function settings(User $owner, array $accounts): JsonResponse
    {
        return $this->respond([
            'accounts' => $accounts,
            'archive' => $this->outlook->archivedMail($owner, $accounts),
            'last_download_at' => app(LocalAbsenceStartDate::class)->lastDownload($owner),
        ]);
    }
}
