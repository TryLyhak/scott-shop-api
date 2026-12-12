<?php

namespace App\Http\Resources\Admin;

use App\Http\Resources\CategoryResource;
use App\Http\Resources\ProductImageResource;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class AdminProductResource extends JsonResource
{
    // Staff see everything, including status, SKU and exact stock
    public function toArray(Request $request): array
    {
        // The main image: the one marked is_main, otherwise the first one
        $images = $this->relationLoaded('images') ? $this->images : collect();
        $mainImage = $images->firstWhere('is_main', true) ?? $images->first();

        return [
            'id' => $this->id,
            'category_id' => $this->category_id,
            'name' => $this->name,
            'name_km' => $this->name_km,
            'slug' => $this->slug,
            'description' => $this->description,
            'description_km' => $this->description_km,
            'brand' => $this->brand,
            'price' => (float) $this->price,
            'sale_price' => $this->sale_price !== null ? (float) $this->sale_price : null,
            'sku' => $this->sku,
            // The product's own stock field (used by simple products only)
            'stock_quantity' => $this->stock_quantity,
            // What staff should read: own stock, or the total of the active options
            'total_stock' => $this->totalStock(),
            'is_low_stock' => $this->isLowStock(),
            'low_stock_threshold' => $this->low_stock_threshold,
            'has_variants' => $this->has_variants,
            'is_featured' => $this->is_featured,
            'status' => $this->status,
            'main_image' => $mainImage ? asset('storage/'.$mainImage->path) : null,
            'images' => ProductImageResource::collection($this->whenLoaded('images')),
            'category' => new CategoryResource($this->whenLoaded('category')),
            'created_at' => $this->created_at,
            'updated_at' => $this->updated_at,
        ];
    }

    // From the list query (withStockSummary), or counted here after a create or an update
    private function totalStock(): int
    {
        if ($this->total_stock !== null) {
            return (int) $this->total_stock;
        }

        return $this->has_variants
            ? (int) $this->variants()->where('is_active', true)->sum('stock_quantity')
            : (int) $this->stock_quantity;
    }

    private function isLowStock(): bool
    {
        if ($this->is_low_stock !== null) {
            return (bool) $this->is_low_stock;
        }

        return $this->has_variants
            ? $this->variants()->where('is_active', true)->where('stock_quantity', '<=', $this->low_stock_threshold)->exists()
            : $this->stock_quantity <= $this->low_stock_threshold;
    }
}
