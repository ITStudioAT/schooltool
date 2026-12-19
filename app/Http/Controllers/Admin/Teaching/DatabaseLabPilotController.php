<?php

namespace App\Http\Controllers\Admin\Teaching;

use App\Http\Controllers\Controller;
use App\Services\Teaching\DatabaseLabPilot;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Lab404\Impersonate\Services\ImpersonateManager;

class DatabaseLabPilotController extends Controller
{
    public function __invoke(Request $request, DatabaseLabPilot $pilot, ImpersonateManager $impersonation): RedirectResponse
    {
        $url = $pilot->destinationFor($request->user(), $impersonation->isImpersonating());
        abort_if($url === null, 404);

        return redirect()->away($url)
            ->header('Cache-Control', 'private, no-store, max-age=0')
            ->header('Referrer-Policy', 'no-referrer');
    }
}
