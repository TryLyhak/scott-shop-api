<?php

namespace App\Http\Controllers\Api\V1\Admin;

use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\UpdateDeliveryZoneRequest;
use App\Http\Resources\DeliveryZoneResource;
use App\Models\DeliveryZone;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;

class DeliveryZoneController extends Controller
{
    // GET /api/v1/admin/delivery-zones  (needs settings.manage). Includes inactive zones.
    public function index(): AnonymousResourceCollection
    {
        $zones = DeliveryZone::query()->with('provinces')->orderBy('sort_order')->get();

        return DeliveryZoneResource::collection($zones);
    }

    // PATCH /api/v1/admin/delivery-zones/{zone}  (needs settings.manage)
    public function update(UpdateDeliveryZoneRequest $request, DeliveryZone $zone): JsonResponse
    {
        $zone->update($request->validated());

        return response()->json([
            'message' => 'Delivery zone updated',
            'data'    => new DeliveryZoneResource($zone->load('provinces')),
        ]);
    }
}
