<?php

namespace App\Http\Controllers\Admin\Restaurant;

use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\Restaurant\PreviewRestaurantBillingRequest;
use App\Http\Requests\Admin\Restaurant\StoreRestaurantBillingRequest;
use App\Http\Resources\Admin\Restaurant\RestaurantBillingResource;
use App\Services\RestaurantBillingPdfService;
use App\Services\RestaurantBillingService;
use App\Support\RestaurantPdfFile;
use Illuminate\Http\JsonResponse;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

class RestaurantBillingController extends Controller
{
    public function index(RestaurantBillingService $service): JsonResponse
    {
        if (! $authUser = $this->userHasRole(['admin', 'lunch_admin'])) {
            abort(403, 'Sie haben keine Berechtigung.');
        }

        $billings = $service->billingsForUser($authUser);

        return response()->json([
            'data' => RestaurantBillingResource::collection($billings),
            'weeks' => $service->weeksForUser($authUser, $billings),
        ]);
    }

    public function store(StoreRestaurantBillingRequest $request, RestaurantBillingService $service): JsonResponse
    {
        if (! $authUser = $this->userHasRole(['admin', 'lunch_admin'])) {
            abort(403, 'Sie haben keine Berechtigung.');
        }

        $billing = $service->createForUser($authUser, $request->validated());

        return response()->json([
            'message' => 'Abrechnung erstellt: '.$billing->selectedDatesLabel().'.',
            'data' => RestaurantBillingResource::make($billing),
        ], 201);
    }

    public function preview(PreviewRestaurantBillingRequest $request, RestaurantBillingService $service, RestaurantBillingPdfService $pdfService): BinaryFileResponse
    {
        if (! $authUser = $this->userHasRole(['admin', 'lunch_admin'])) {
            abort(403, 'Sie haben keine Berechtigung.');
        }

        $billing = $service->previewForUser($authUser, $request->validated());
        $path = $pdfService->createPdf($billing);

        return response()
            ->file($path, [
                'Content-Type' => 'application/pdf',
                'Content-Disposition' => 'inline; filename="'.RestaurantPdfFile::downloadName($path).'"',
                'Cache-Control' => 'private, no-store, max-age=0',
                'X-Content-Type-Options' => 'nosniff',
            ])
            ->deleteFileAfterSend(true);
    }

    public function print(int $id, RestaurantBillingService $service, RestaurantBillingPdfService $pdfService): BinaryFileResponse
    {
        if (! $authUser = $this->userHasRole(['admin', 'lunch_admin'])) {
            abort(403, 'Sie haben keine Berechtigung.');
        }

        $billing = $service->findForUser($authUser, $id);

        if (! $billing) {
            abort(404, 'Abrechnung nicht gefunden.');
        }

        $path = $pdfService->createPdf($billing);

        return response()
            ->download($path, RestaurantPdfFile::downloadName($path), [
                'Content-Type' => 'application/pdf',
                'Cache-Control' => 'private, no-store, max-age=0',
                'X-Content-Type-Options' => 'nosniff',
            ])
            ->deleteFileAfterSend(true);
    }
}
