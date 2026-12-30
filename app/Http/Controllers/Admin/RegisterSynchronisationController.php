<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Services\RegisterSynchronisationService;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Database\QueryException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Lab404\Impersonate\Services\ImpersonateManager;

class RegisterSynchronisationController extends Controller
{
    public function preview(Request $request, RegisterSynchronisationService $service): JsonResponse
    {
        $actor = $this->actor($request, $service);

        return $this->respond(fn (): array => ['data' => $service->preview($actor)]);
    }

    public function apply(Request $request, RegisterSynchronisationService $service): JsonResponse
    {
        $actor = $this->actor($request, $service);
        $validated = $request->validate([
            'token' => ['required', 'string', 'size:64', 'alpha_num:ascii'],
            'confirmed' => ['required', 'accepted'],
        ]);

        return $this->respond(function () use ($service, $actor, $validated): array {
            $service->apply($actor, $validated['token']);

            return ['message' => 'Der Online-Stand wurde für alle Schuljahre lokal übernommen.'];
        });
    }

    private function actor(Request $request, RegisterSynchronisationService $service): User
    {
        $actor = $request->user();
        abort_unless($actor instanceof User && $actor->hasRole('super_admin')
            && $service::allowsRequest($request) && ! app(ImpersonateManager::class)->isImpersonating(),
            403, 'Die Synchronisation ist nur lokal für Super-Admins verfügbar.');

        return $actor;
    }

    private function respond(callable $operation): JsonResponse
    {
        $headers = ['Cache-Control' => 'private, no-store'];
        try {
            return response()->json($operation(), 200, $headers);
        } catch (ValidationException $exception) {
            return response()->json(['message' => $exception->getMessage()], 422, $headers);
        } catch (LockTimeoutException) {
            return response()->json(['message' => 'Für diese Schule läuft bereits eine Übernahme. Bitte erneut prüfen.'], 422, $headers);
        } catch (QueryException) {
            return response()->json(['message' => 'Die lokale Datenbank hat die Synchronisation abgebrochen. Es wurden keine Daten übernommen.'], 422, $headers);
        }
    }
}
