<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\UpdateAdminShellColorPreferenceRequest;
use App\Http\Requests\Admin\UpdateAdminTileAnimationsRequest;
use App\Http\Requests\Admin\UpdateAdminTileColorSchemeRequest;
use Illuminate\Http\JsonResponse;

class AdminShellColorPreferenceController extends Controller
{
    public function updateTileAnimations(UpdateAdminTileAnimationsRequest $request): JsonResponse
    {
        $user = $request->user();
        $user->admin_tile_animations_enabled = $request->validated('admin_tile_animations_enabled');
        $user->save();

        return response()->json([
            'admin_tile_animations_enabled' => $user->admin_tile_animations_enabled,
        ]);
    }

    public function updateTileColorScheme(UpdateAdminTileColorSchemeRequest $request): JsonResponse
    {
        $user = $request->user();
        $user->admin_tile_color_scheme = $request->validated('admin_tile_color_scheme');
        $user->save();

        return response()->json([
            'admin_tile_color_scheme' => $user->admin_tile_color_scheme->value,
        ]);
    }

    public function update(UpdateAdminShellColorPreferenceRequest $request): JsonResponse
    {
        $user = $request->user();
        $user->use_school_color_for_admin_ui = $request->validated('use_school_color_for_admin_ui');
        $user->save();

        return response()->json([
            'use_school_color_for_admin_ui' => $user->use_school_color_for_admin_ui,
        ]);
    }
}
