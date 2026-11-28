<?php

namespace App\Services;

use App\Models\DeliveryZone;

class DeliveryService
{
    // Works out the delivery fee for a province and a cart subtotal (in cents).
    // Returns null when we do not deliver to this province.
    public function quote(string $province, int $subtotalCents): ?array
    {
        $zone = DeliveryZone::query()
            ->where('is_active', true)
            ->whereHas('provinces', fn($query) => $query->where('province', $province))
            ->first();

        if (! $zone) {
            return null;
        }

        // Money is handled in whole cents to avoid rounding errors
        $feeCents = (int) round((float) $zone->fee * 100);
        $freeMinCents = $zone->free_delivery_min !== null
            ? (int) round((float) $zone->free_delivery_min * 100)
            : null;

        $isFree = $freeMinCents !== null && $subtotalCents >= $freeMinCents;
        $appliedCents = $isFree ? 0 : $feeCents;

        // How much more the customer must buy to get free delivery (null if not applicable)
        $amountToFreeCents = ($freeMinCents !== null && ! $isFree)
            ? $freeMinCents - $subtotalCents
            : null;

        return [
            'zone_id'                 => $zone->id,
            'zone'                    => $zone->name,
            'fee'                     => $appliedCents / 100,
            'standard_fee'            => $feeCents / 100,
            'free_delivery_min'       => $freeMinCents !== null ? $freeMinCents / 100 : null,
            'is_free'                 => $isFree,
            'amount_to_free_delivery' => $amountToFreeCents !== null ? $amountToFreeCents / 100 : null,
        ];
    }
}
