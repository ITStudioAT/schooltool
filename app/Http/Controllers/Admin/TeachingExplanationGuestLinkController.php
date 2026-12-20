<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\TeachingExplanationGuestLink;
use App\Services\Teaching\TeachingExplanationCatalog;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

class TeachingExplanationGuestLinkController extends Controller
{
    public function index(): JsonResponse
    {
        $links = $this->links()->where('expires_at', '>', now())->latest('id')->get();

        return response()->json(['links' => $links->map($this->summary(...))])->header('Cache-Control', 'private, no-store');
    }

    public function store(Request $request): JsonResponse
    {
        $links = $this->links();
        $data = $request->validate([
            ...TeachingExplanationCatalog::selectionRules(),
            'valid_hours' => ['required', 'integer', 'between:1,720'],
        ]);
        $teacher = $request->user();
        $token = Str::random(48);
        $link = $links->create([
            'school_id' => $teacher->school_id,
            'user_id' => $teacher->id,
            'explanation_keys' => $data['keys'],
            'expires_at' => now()->addHours((int) $data['valid_hours']),
            'token_digest' => hash('sha256', $token),
        ]);

        return response()->json([
            ...$this->summary($link),
            'url' => route('explanation-guest.entry').'#'.$token,
        ], 201)->header('Cache-Control', 'private, no-store');
    }

    public function destroy(int $link): JsonResponse
    {
        $this->links()->findOrFail($link)->delete();

        return response()->json(['revoked' => true])->header('Cache-Control', 'private, no-store');
    }

    private function links(): Builder
    {
        $teacher = $this->userHasRole(['admin', 'teaching_admin', 'teacher']);
        abort_unless($teacher && $teacher->is_active && $teacher->school_id, 403);
        abort_unless(Schema::hasTable('teaching_explanation_guest_links'), 503);

        return TeachingExplanationGuestLink::query()->where('school_id', $teacher->school_id)->where('user_id', $teacher->id);
    }

    private function summary(TeachingExplanationGuestLink $link): array
    {
        return [
            'id' => $link->id,
            'keys' => $link->explanation_keys,
            'expires_at' => $link->expires_at->toISOString(),
        ];
    }
}
