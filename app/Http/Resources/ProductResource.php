<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class ProductResource extends JsonResource
{
    // Decides which fields the API returns for one product
    public function toArray(Request $request): array
    {
        $onSale = $this->sale_price !== null && $this->sale_price < $this->price;

        // Simple availability label. Variant stock will refine this in a later step.
        $stockStatus = match (true) {
            $this->stock_quantity <= 0                          => 'out_of_stock',
            $this->stock_quantity <= $this->low_stock_threshold => 'low_stock',
            default                                             => 'in_stock',
        };

        // The main image: the one marked is_main, otherwise the first one
        $images    = $this->relationLoaded('images') ? $this->images : collect();
        $mainImage = $images->firstWhere('is_main', true) ?? $images->first();

        return [
            'id'             => $this->id,
            'name'           => $this->name,
            'name_km'        => $this->name_km,
            'slug'           => $this->slug,
            'description'    => $this->description,
            'description_km' => $this->description_km,
            'brand'          => $this->brand,
            'price'          => (float) $this->price,
            'sale_price'     => $this->sale_price !== null ? (float) $this->sale_price : null,
            // The price the customer pays right now
            'current_price'  => (float) ($onSale ? $this->sale_price : $this->price),
            'on_sale'        => $onSale,
            'stock_status'   => $stockStatus,
            'is_featured'    => $this->is_featured,
            'rating_average' => round((float) $this->rating_average, 1),
            'reviews_count'  => (int) $this->reviews_count,
            'main_image'     => $mainImage ? asset('storage/' . $mainImage->path) : null,
            'images'         => ProductImageResource::collection($this->whenLoaded('images')),
            'category'       => new CategoryResource($this->whenLoaded('category')),
        ];
    }
}
