<?php

namespace App\Http\Controllers;

use App\Models\TeachingExplanationGuestLink;
use App\Services\Teaching\TeachingExplanationCatalog;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Schema;

class TeachingExplanationGuestController extends Controller
{
    private const HEADERS = [
        'Cache-Control' => 'private, no-store',
        'Referrer-Policy' => 'no-referrer',
        'X-Robots-Tag' => 'noindex, nofollow, noarchive',
    ];

    public function entry(): Response
    {
        return response()->view('teaching-explanation-guest', [], 200, self::HEADERS);
    }

    public function show(Request $request): JsonResponse
    {
        $token = $request->bearerToken();
        if (! is_string($token) || ! preg_match('/\A[A-Za-z0-9]{48}\z/', $token) || ! Schema::hasTable('teaching_explanation_guest_links')) {
            return response()->json([], 404, self::HEADERS);
        }

        $link = TeachingExplanationGuestLink::query()->where('token_digest', hash('sha256', $token))
            ->where('expires_at', '>', now())
            ->whereHas('user', fn (Builder $owner): Builder => $owner->where('is_active', true)
                ->whereColumn('users.school_id', 'teaching_explanation_guest_links.school_id')
                ->whereHas('roles', fn (Builder $roles): Builder => $roles->where('guard_name', 'web')
                    ->whereIn('name', ['super_admin', 'admin', 'teaching_admin', 'teacher'])))
            ->first();

        if (! $link) {
            return response()->json([], 404, self::HEADERS);
        }

        $items = array_values(array_filter(array_map(TeachingExplanationCatalog::find(...), $link->explanation_keys)));

        return $items === []
            ? response()->json([], 404, self::HEADERS)
            : response()->json([
                'explanations' => $items,
                'expires_in' => max(0, $link->expires_at->timestamp - now()->timestamp),
            ], 200, self::HEADERS);
    }
}
