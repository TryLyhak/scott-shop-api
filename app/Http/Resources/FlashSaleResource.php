<?php

namespace App\Http\Resources;

use App\Models\FlashSaleProduct;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

// A live flash sale for the shop: the countdown needs ends_at, the cards need the products
class FlashSaleResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        // Only products that are visible in the shop
        $products = $this->items
            ->map(fn (FlashSaleProduct $item) => $item->product)
            ->filter(fn ($product) => $product && $product->status === 'active')
            ->values();

        return [
            'id' => $this->id,
            'name' => $this->name,
            'description' => $this->description,
            'starts_at' => $this->starts_at->toIso8601String(),
            'ends_at' => $this->ends_at->toIso8601String(),
            // Each product already has its flash price in current_price
            'products' => ProductResource::collection($products),
        ];
    }
}
