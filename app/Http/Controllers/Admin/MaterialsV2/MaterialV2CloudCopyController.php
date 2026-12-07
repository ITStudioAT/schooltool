<?php

namespace App\Http\Controllers\Admin\MaterialsV2;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Services\MaterialsV2\MaterialV2CloudCopy;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use RuntimeException;
use Throwable;

class MaterialV2CloudCopyController extends Controller
{
    public function preview(Request $request, MaterialV2CloudCopy $copy): JsonResponse
    {
        $actor = $this->actor($request, $copy);

        return $this->respond(fn (): array => $copy->preview($actor));
    }

    public function apply(Request $request, MaterialV2CloudCopy $copy): JsonResponse
    {
        $actor = $this->actor($request, $copy);
        $validated = $request->validate([
            'token' => ['required', 'string', 'regex:/\A[a-zA-Z0-9]{64}\z/'],
            'item_ids' => ['required', 'array', 'min:1', 'max:100'],
            'item_ids.*' => ['required', 'integer', 'min:1', 'distinct'],
        ]);

        return $this->respond(fn (): array => $copy->apply($actor, $validated['token'], array_map('intval', $validated['item_ids'])));
    }

    private function actor(Request $request, MaterialV2CloudCopy $copy): User
    {
        $actor = $request->user();
        abort_unless($actor instanceof User && $copy->availableFor($actor), 403);

        return $actor;
    }

    private function respond(callable $operation): JsonResponse
    {
        $headers = ['Cache-Control' => 'no-store, private'];
        try {
            return response()->json(['data' => $operation()], 200, $headers);
        } catch (Throwable $exception) {
            $message = $exception::class === RuntimeException::class ? $exception->getMessage() : 'Die lokale Übernahme konnte nicht abgeschlossen werden.';

            return response()->json(['message' => $message], 422, $headers);
        }
    }
}
