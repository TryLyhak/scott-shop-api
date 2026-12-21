<?php

namespace App\Http\Resources\Admin;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class StockMovementResource extends JsonResource
{
    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'product' => $this->product
                ? ['id' => $this->product->id, 'name' => $this->product->name, 'name_km' => $this->product->name_km, 'sku' => $this->product->sku]
                : null,
            'variant_id' => $this->variant_id,
            'variant_label' => $this->variant_label,
            'change' => $this->change,
            'quantity_before' => $this->quantity_before,
            'quantity_after' => $this->quantity_after,
            'reason' => $this->reason,
            'note' => $this->note,
            'order' => $this->order ? ['id' => $this->order->id, 'order_number' => $this->order->order_number] : null,
            // The staff member (null when an order changed the stock)
            'staff' => $this->user ? ['id' => $this->user->id, 'name' => $this->user->name] : null,
            'created_at' => $this->created_at,
        ];
    }
}
