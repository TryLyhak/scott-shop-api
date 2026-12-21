<?php

namespace App\Http\Resources\Admin;

use App\Models\AttributeValue;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class AdminProductVariantResource extends JsonResource
{
    // Staff see everything about a variant, including the exact stock
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'product_id' => $this->product_id,
            'sku' => $this->sku,
            // null = the variant uses the product price
            'price' => $this->price !== null ? (float) $this->price : null,
            'sale_price' => $this->sale_price !== null ? (float) $this->sale_price : null,
            'effective_price' => $this->effective_price,
            'current_price' => $this->current_price,
            'on_sale' => $this->on_sale,
            'stock_quantity' => $this->stock_quantity,
            'is_active' => $this->is_active,
            'options' => $this->whenLoaded('values', fn () => $this->values->map(fn (AttributeValue $value) => [
                'attribute_id' => $value->attribute_id,
                'attribute' => $value->attribute->name,
                'attribute_km' => $value->attribute->name_km,
                'value_id' => $value->id,
                'value' => $value->value,
                'value_km' => $value->value_km,
            ])),
            'created_at' => $this->created_at,
            'updated_at' => $this->updated_at,
        ];
    }
}
