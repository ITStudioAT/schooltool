<?php

namespace App\Http\Controllers\Admin\Materials;

use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\Materials\MaterialCardIndexRequest;
use App\Http\Requests\Admin\Materials\MaterialCardUpdateRequest;
use App\Http\Resources\Admin\Materials\MaterialCardResource;
use App\Http\Resources\Admin\Materials\MaterialCardSummaryResource;
use App\Http\Resources\Admin\PaginateResource;
use App\Models\MaterialCard;
use App\Models\MaterialShareTarget;
use App\Models\User;
use App\Services\Materials\MaterialService;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Gate;

class MaterialSettingsController extends Controller
{
    public function config(MaterialService $service): JsonResponse
    {
        $authUser = $this->authorizeForMaterials();

        return response()->json($service->config($authUser), 200);
    }

    public function index(MaterialCardIndexRequest $request, MaterialService $service): JsonResponse
    {
        $authUser = $this->authorizeForMaterials();
        $validated = $request->validated();

        $cards = $service->listForUser($authUser, $validated);

        return response()->json([
            'data' => MaterialCardSummaryResource::collection($cards),
            'meta' => new PaginateResource($cards),
        ], 200);
    }

    public function update(MaterialCardUpdateRequest $request, MaterialCard $material_card, MaterialService $service): JsonResponse
    {
        $authUser = $this->authorizeForMaterials();
        Gate::authorize('update', $material_card);
        $this->assertLinkedCardAllowsEdit($service, $authUser, $material_card);
        $validated = $request->validated()['data'];

        $card = $service->updateCard($material_card, $validated, $authUser);
        $service->propagateLinkedWritableCardFromTarget($authUser, $card);

        return response()->json(new MaterialCardResource($this->loadCardForResponse($card)), 200);
    }

    private function authorizeForMaterials(): User
    {
        if (! $authUser = $this->userHasRole(['admin', 'materials_admin', 'materials_moderator'])) {
            abort(403, 'Sie haben keine Berechtigung');
        }

        return $authUser;
    }

    private function linkedPermissionForCard(MaterialService $service, User $authUser, MaterialCard $card): ?string
    {
        $permission = trim((string) ($service->linkedPermissionForCard($authUser, $card) ?? ''));
        if (! in_array($permission, MaterialShareTarget::PERMISSIONS, true)) {
            return null;
        }

        return $permission;
    }

    private function assertLinkedCardAllowsEdit(MaterialService $service, User $authUser, MaterialCard $card): void
    {
        $permission = $this->linkedPermissionForCard($service, $authUser, $card);
        if ($permission !== null && ! in_array($permission, [MaterialShareTarget::PERMISSION_READ_WRITE, MaterialShareTarget::PERMISSION_FULL_ACCESS], true)) {
            abort(403, 'Dieses verlinkte Material ist auf NUR LESEN gesetzt.');
        }
    }

    private function loadCardForResponse(MaterialCard $card): MaterialCard
    {
        return $card->loadMissing(
            'attachments',
            'classifications.subject',
            'classifications.topic',
            'classifications.unit',
            'inboxImports',
        );
    }
}
