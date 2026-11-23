<?php

namespace App\Http\Resources\Admin;

use App\Http\Resources\CategoryResource;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class AdminProductResource extends JsonResource
{
    // Staff see everything, including status, SKU and exact stock
    public function toArray(Request $request): array
    {
        return [
            'id'                  => $this->id,
            'category_id'         => $this->category_id,
            'name'                => $this->name,
            'name_km'             => $this->name_km,
            'slug'                => $this->slug,
            'description'         => $this->description,
            'description_km'      => $this->description_km,
            'brand'               => $this->brand,
            'price'               => (float) $this->price,
            'sale_price'          => $this->sale_price !== null ? (float) $this->sale_price : null,
            'sku'                 => $this->sku,
            'stock_quantity'      => $this->stock_quantity,
            'low_stock_threshold' => $this->low_stock_threshold,
            'has_variants'        => $this->has_variants,
            'is_featured'         => $this->is_featured,
            'status'              => $this->status,
            'category'            => new CategoryResource($this->whenLoaded('category')),
            'created_at'          => $this->created_at,
            'updated_at'          => $this->updated_at,
        ];
    }
}
