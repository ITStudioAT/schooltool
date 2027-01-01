<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Services\AccessScopeService;
use App\Services\WebUntisExportService;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Lab404\Impersonate\Services\ImpersonateManager;

class WebUntisExportController extends Controller
{
    public function __invoke(
        Request $request,
        AccessScopeService $accessScope,
        ImpersonateManager $impersonation,
        WebUntisExportService $export,
    ): Response {
        abort_unless($this->isLocalRequest($request), 404);

        $user = $request->user('web');
        abort_unless(
            $user
            && ! $impersonation->isImpersonating()
            && $user->hasAnyRole($accessScope->roleNamesForScope('admin_or_super_admin_access'))
            && $export->allows((int) $user->getKey(), (int) $user->school_id, (string) $user->email),
            403,
        );

        $report = $export->run();

        return response($report['csv'], 200, [
            'Content-Type' => 'text/csv; charset=UTF-8',
            'Content-Disposition' => 'attachment; filename="webuntis-fehlzeiten.csv"',
            'Cache-Control' => 'private, no-store',
            'X-WebUntis-Archive' => $report['archived'] ? 'saved' : 'unconfirmed',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    private function isLocalRequest(Request $request): bool
    {
        foreach ($request->headers->keys() as $header) {
            if (str_starts_with($header, 'x-forwarded-') || in_array($header, ['forwarded', 'via', 'x-real-ip', 'cf-connecting-ip'], true)) {
                return false;
            }
        }

        return app()->environment('local')
            && in_array($request->server('REMOTE_ADDR'), ['127.0.0.1', '::1'], true)
            && in_array($request->server('SERVER_ADDR') ?? $request->server('SERVER_NAME'), ['127.0.0.1', '::1', '[::1]', 'localhost'], true)
            && preg_match('/\Alocalhost(?::[0-9]{1,5})?\z/i', (string) $request->server('HTTP_HOST')) === 1;
    }
}
