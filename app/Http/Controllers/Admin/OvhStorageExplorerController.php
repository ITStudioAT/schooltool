<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Services\OvhStorageExplorer;
use Illuminate\Http\JsonResponse;

class OvhStorageExplorerController extends Controller
{
    public function index(OvhStorageExplorer $explorer): JsonResponse
    {
        return response()->json($explorer->overview())->header('Cache-Control', 'private, no-store');
    }
}
