<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class AdminCouponResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        // The list loads this count in one query. A single coupon counts it here.
        $used = array_key_exists('used_count', $this->resource->getAttributes())
            ? (int) $this->resource->getAttributes()['used_count']
            : $this->usages()->whereNull('released_at')->count();

        // One word for the state of the coupon, for the admin screen
        $status = match (true) {
            ! $this->is_active                                      => 'inactive',
            $this->starts_at && $this->starts_at->isFuture()        => 'scheduled',
            $this->expires_at && $this->expires_at->isPast()        => 'expired',
            $this->usage_limit !== null && $used >= $this->usage_limit => 'used_up',
            default                                                 => 'active',
        };

        return [
            'id'                 => $this->id,
            'code'               => $this->code,
            'description'        => $this->description,
            'type'               => $this->type,
            'value'              => (float) $this->value,
            'min_subtotal'       => $this->min_subtotal !== null ? (float) $this->min_subtotal : null,
            'max_discount'       => $this->max_discount !== null ? (float) $this->max_discount : null,
            'starts_at'          => $this->starts_at?->toIso8601String(),
            'expires_at'         => $this->expires_at?->toIso8601String(),
            'usage_limit'        => $this->usage_limit,
            'per_customer_limit' => $this->per_customer_limit,
            'is_active'          => $this->is_active,
            'status'             => $status,
            'used_count'         => $used,
            'created_at'         => $this->created_at?->toIso8601String(),
        ];
    }
}
