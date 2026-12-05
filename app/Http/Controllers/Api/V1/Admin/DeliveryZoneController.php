<?php

namespace App\Http\Controllers\Api\V1\Admin;

use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\UpdateDeliveryZoneRequest;
use App\Http\Resources\DeliveryZoneResource;
use App\Models\DeliveryZone;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use App\Services\AuditLogger;

class DeliveryZoneController extends Controller
{
    // GET /api/v1/admin/delivery-zones  (needs settings.manage). Includes inactive zones.
    public function index(): AnonymousResourceCollection
    {
        $zones = DeliveryZone::query()->with('provinces')->orderBy('sort_order')->get();

        return DeliveryZoneResource::collection($zones);
    }

    // PATCH /api/v1/admin/delivery-zones/{zone}  (needs settings.manage)
    public function update(UpdateDeliveryZoneRequest $request, AuditLogger $audit, DeliveryZone $zone): JsonResponse
    {
        // The values the audit trail compares (the same types before and after)
        $snapshot = fn(DeliveryZone $item) => [
            'name_km'           => $item->name_km,
            'fee'               => (float) $item->fee,
            'free_delivery_min' => $item->free_delivery_min !== null ? (float) $item->free_delivery_min : null,
            'is_active'         => (bool) $item->is_active,
        ];

        $before = $snapshot($zone);

        $zone->update($request->validated());
        $zone->refresh();

        $after = $snapshot($zone);

        // Only what really changed, with the old and new values
        $changes = [];
        foreach ($after as $field => $value) {
            if ($value !== $before[$field]) {
                $changes[$field] = ['from' => $before[$field], 'to' => $value];
            }
        }

        if ($changes) {
            $audit->record(
                $request->user(),
                'delivery_zone.updated',
                "Changed the delivery zone {$zone->name}: " . implode(', ', array_keys($changes)),
                $zone,
                ['changes' => $changes],
            );
        }

        return response()->json([
            'message' => 'Delivery zone updated',
            'data'    => new DeliveryZoneResource($zone->load('provinces')),
        ]);
    }
}
