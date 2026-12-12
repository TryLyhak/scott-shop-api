<?php

namespace App\Http\Resources;

use App\Models\AttributeValue;
use App\Services\FlashSaleService;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class ProductVariantResource extends JsonResource
{
    // What shoppers see of one variant: prices and an availability label, never the exact stock
    public function toArray(Request $request): array
    {
        // An inactive variant cannot be bought, so it shows as out of stock
        $stockStatus = match (true) {
            ! $this->is_active || $this->stock_quantity <= 0 => 'out_of_stock',
            $this->stock_quantity <= $this->product->low_stock_threshold => 'low_stock',
            default => 'in_stock',
        };

        // The price right now, decided by the server: normal price, sale price or flash price
        $price = app(FlashSaleService::class)->priceFor($this->product, $this->resource);

        return [
            'id' => $this->id,
            'sku' => $this->sku,
            // The normal price (the product price when the variant has none of its own)
            'price' => $this->effective_price,
            // The sale price in effect (its own, or the product's when it has no own price)
            'sale_price' => $this->active_sale_price,
            'current_price' => (float) ($price['unit_cents'] / 100),
            'on_sale' => $this->on_sale || $price['flash_sale'] !== null,
            'flash_sale' => FlashSaleService::summary($price['flash_sale']),
            'stock_status' => $stockStatus,
            'is_active' => $this->is_active,
            'options' => $this->values->map(fn (AttributeValue $value) => [
                'attribute_id' => $value->attribute_id,
                'attribute' => $value->attribute->name,
                'attribute_km' => $value->attribute->name_km,
                'value_id' => $value->id,
                'value' => $value->value,
                'value_km' => $value->value_km,
            ])->values(),
        ];
    }
}
