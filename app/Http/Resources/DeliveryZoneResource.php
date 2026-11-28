<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class DeliveryZoneResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id'                => $this->id,
            'name'              => $this->name,
            'name_km'           => $this->name_km,
            'fee'               => (float) $this->fee,
            'free_delivery_min' => $this->free_delivery_min !== null ? (float) $this->free_delivery_min : null,
            'is_active'         => $this->is_active,
            // Only included when the provinces were loaded in the controller
            'provinces'         => $this->whenLoaded(
                'provinces',
                fn() => $this->provinces->pluck('province')->sort()->values()
            ),
        ];
    }
}
