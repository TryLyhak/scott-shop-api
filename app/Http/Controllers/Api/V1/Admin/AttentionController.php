<?php

namespace App\Http\Controllers\Api\V1\Admin;

use App\Http\Controllers\Controller;
use App\Services\AdminAttentionService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class AttentionController extends Controller
{
    // GET /api/v1/admin/attention-counts  (staff only; each count checks its own permission)
    public function index(Request $request, AdminAttentionService $attention): JsonResponse
    {
        // The same answer as the permission middleware gives
        if (! $request->user()->isStaff()) {
            return response()->json(['message' => __('shop.auth.no_permission')], 403);
        }

        // (object): staff without any of these permissions get {} and not []
        return response()->json(['data' => (object) $attention->countsFor($request->user())]);
    }
}
