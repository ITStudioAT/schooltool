<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Services\OvhStorageExplorer;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class OvhStorageExplorerController extends Controller
{
    public function index(Request $request, OvhStorageExplorer $explorer): JsonResponse
    {
        return response()->json($explorer->overview($request->boolean('refresh')))
            ->header('Cache-Control', 'private, no-store');
    }
}
