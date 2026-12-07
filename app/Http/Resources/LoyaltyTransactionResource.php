<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

// One line of a points history
class LoyaltyTransactionResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'type' => $this->type, // earned, redeemed, refunded, reversed, expired or adjusted
            'points' => $this->points, // + added, - removed
            'balance_after' => $this->balance_after,
            'note' => $this->note,
            'order' => $this->whenLoaded('order', fn () => $this->order ? [
                'id' => $this->order->id,
                'order_number' => $this->order->order_number,
            ] : null),
            // Only the admin history loads who made a manual change
            'created_by' => $this->whenLoaded('createdBy', fn () => $this->createdBy?->name),
            'expires_at' => $this->expires_at?->toIso8601String(),
            'created_at' => $this->created_at?->toIso8601String(),
        ];
    }
}
