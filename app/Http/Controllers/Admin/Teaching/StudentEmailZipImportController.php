<?php

namespace App\Http\Controllers\Admin\Teaching;

use App\Http\Controllers\Controller;
use App\Services\ProfileSecurityConfirmation;
use App\Services\StudentEmailZipImportService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class StudentEmailZipImportController extends Controller
{
    public function __invoke(Request $request, StudentEmailZipImportService $importer, ProfileSecurityConfirmation $security): JsonResponse
    {
        if (! $user = $this->userHasRole(['admin'])) {
            abort(403, 'Sie haben keine Berechtigung');
        }

        if (! $user->schoolyear_id) {
            abort(422, 'Kein persönliches Schuljahr ausgewählt.');
        }

        $validated = $request->validate([
            'file' => ['required', 'file', 'mimes:zip', 'max:10240'],
            'preview' => ['sometimes', 'required', 'regex:/\A[a-f0-9]{64}\z/'],
        ]);
        $preview = $validated['preview'] ?? null;
        if ($preview !== null) {
            $security->assertConfirmed($request, $user, ProfileSecurityConfirmation::STUDENT_EMAIL_IMPORT,
                (int) $user->schoolyear_id, consume: true, context: ['preview' => $preview]);
        }

        return response()->json($importer->prepare($validated['file']->getRealPath(), $user, $preview));
    }
}
