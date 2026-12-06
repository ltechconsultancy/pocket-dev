<?php

namespace App\Http\Controllers;

use App\Services\BarStateService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

/**
 * PocketDev Bar: the always-on-top desktop sidebar (bar-shell/, a thin Tauri app)
 * loads GET /bar. All UI and logic live here; the shell only offers a few native
 * functions (see public/js/bar-bridge.js). Works in a normal browser too.
 */
class BarController extends Controller
{
    public function show(): View
    {
        return view('bar');
    }

    public function state(Request $request, BarStateService $bar): JsonResponse
    {
        $validated = $request->validate([
            'workspace_id' => 'nullable|uuid',
            'limit' => 'nullable|integer|min:1|max:40',
        ]);

        return response()->json($bar->state($validated['workspace_id'] ?? null, (int) ($validated['limit'] ?? 12)));
    }
}
