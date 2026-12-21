<?php

namespace App\Http\Resources;

use App\Models\FlashSaleProduct;
use App\Services\FlashSaleService;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

// A flash sale as the admin screen sees it
class AdminFlashSaleResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        $flashSales = app(FlashSaleService::class);

        return [
            'id' => $this->id,
            'name' => $this->name,
            'name_km' => $this->name_km, // admin only: the shop shows the English name
            'description' => $this->description,
            'starts_at' => $this->starts_at->toIso8601String(),
            'ends_at' => $this->ends_at->toIso8601String(),
            'is_active' => $this->is_active,
            'status' => $this->status, // inactive, scheduled, live or ended
            'products_count' => $this->items_count ?? $this->items()->count(),
            // How many order lines were bought at this sale's price (> 0 = cannot be deleted)
            'order_items_count' => $this->order_items_count ?? $this->orderItems()->count(),
            // Only in the detail view and after saving
            'products' => $this->whenLoaded('items', fn () => $this->items->map(fn (FlashSaleProduct $item) => [
                'product_id' => $item->product_id,
                'name' => $item->product->name,
                'name_km' => $item->product->name_km,
                'sku' => $item->product->sku,
                'status' => $item->product->status,
                'has_variants' => $item->product->has_variants,
                'price' => (float) $item->product->price,
                'discount_type' => $item->discount_type,
                'discount_value' => (float) $item->discount_value,
                // The product price after the discount (variants get the same discount on their own price)
                'flash_price' => $flashSales->discountedCents(
                    (int) round((float) $item->product->price * 100),
                    $item->discount_type,
                    (float) $item->discount_value,
                ) / 100,
            ])->values()),
            'created_at' => $this->created_at?->toIso8601String(),
        ];
    }
}
