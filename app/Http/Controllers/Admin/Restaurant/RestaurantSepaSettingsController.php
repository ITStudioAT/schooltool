<?php

namespace App\Http\Controllers\Admin\Restaurant;

use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\Restaurant\RestaurantSepaSettingsUpdateRequest;
use App\Models\School;
use App\Models\User;
use App\Services\ProfileSecurityConfirmation;
use App\Services\RestaurantSepaMandatePdfService;
use App\Services\RestaurantService;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpFoundation\StreamedResponse;

class RestaurantSepaSettingsController extends Controller
{
    public function preview(
        RestaurantService $service,
        RestaurantSepaMandatePdfService $pdfService
    ): StreamedResponse {
        if (! $authUser = $this->userHasRole(['admin', 'lunch_admin'])) {
            abort(403, 'Sie haben keine Berechtigung.');
        }

        $school = School::query()->findOrFail($authUser->school_id);
        $pdf = $pdfService->createPreviewPdf($school, $service->sepaSettingsForUser($authUser));

        return response()->stream(
            static function () use ($pdf): void {
                echo $pdf;
            },
            200,
            [
                'Content-Type' => 'application/pdf',
                'Content-Disposition' => 'inline; filename="sepa_lastschriftmandat_vorschau.pdf"',
                'Content-Length' => (string) strlen($pdf),
                'Cache-Control' => 'private, no-store, max-age=0',
                'X-Content-Type-Options' => 'nosniff',
            ],
        );
    }

    public function update(
        RestaurantSepaSettingsUpdateRequest $request,
        RestaurantService $service,
        ProfileSecurityConfirmation $confirmation,
    ): JsonResponse {
        if (! $authUser = $this->userHasRole(['admin', 'lunch_admin'])) {
            abort(403, 'Sie haben keine Berechtigung.');
        }

        $change = RestaurantSepaSettingsUpdateRequest::confirmationContext($request->validated('data'));
        $settings = DB::transaction(function () use ($authUser, $request, $service, $confirmation, $change): array {
            $actor = User::query()->lockForUpdate()->findOrFail($authUser->id);
            abort_unless($actor->school_id === $authUser->school_id && $actor->hasAnyRole(['admin', 'lunch_admin']), 403);
            $confirmation->assertConfirmed($request, $actor, ProfileSecurityConfirmation::SEPA_SETTINGS_CHANGE,
                consume: true, context: $change);

            return $service->updateSepaSettings($actor, $change);
        });

        return response()->json([
            'data' => $settings,
        ]);
    }
}
