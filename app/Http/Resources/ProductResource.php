<?php

namespace App\Http\Resources;

use App\Models\AttributeValue;
use App\Models\ProductVariant;
use App\Services\FlashSaleService;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Support\Collection;

class ProductResource extends JsonResource
{
    // Decides which fields the API returns for one product
    public function toArray(Request $request): array
    {
        $onSale = $this->sale_price !== null && $this->sale_price < $this->price;

        // The price right now, decided by the server: normal price, sale price or flash price
        $price = app(FlashSaleService::class)->priceFor($this->resource);

        // Simple availability label, from the product's own stock
        $stockStatus = match (true) {
            $this->stock_quantity <= 0 => 'out_of_stock',
            $this->stock_quantity <= $this->low_stock_threshold => 'low_stock',
            default => 'in_stock',
        };

        // A product with variants is in stock when at least one active variant has stock
        $variants = $this->has_variants ? $this->loadedVariants() : collect();
        if ($this->has_variants) {
            $stockStatus = $variants->contains(fn (ProductVariant $variant) => $variant->is_active && $variant->stock_quantity > 0)
                ? 'in_stock'
                : 'out_of_stock';
        }

        // The main image: the one marked is_main, otherwise the first one
        $images = $this->relationLoaded('images') ? $this->images : collect();
        $mainImage = $images->firstWhere('is_main', true) ?? $images->first();

        return [
            'id' => $this->id,
            'name' => $this->name,
            'name_km' => $this->name_km,
            'slug' => $this->slug,
            'description' => $this->description,
            'description_km' => $this->description_km,
            'brand' => $this->brand,
            'price' => (float) $this->price,
            'sale_price' => $this->sale_price !== null ? (float) $this->sale_price : null,
            // The price the customer pays right now (a live flash sale is already included)
            'current_price' => (float) ($price['unit_cents'] / 100),
            'on_sale' => $onSale || $price['flash_sale'] !== null,
            // {id, name, ends_at} while a flash sale gives this price, otherwise null
            'flash_sale' => FlashSaleService::summary($price['flash_sale']),
            'stock_status' => $stockStatus,
            'has_variants' => $this->has_variants,
            // Only for products with variants: every variant, and the choices to show (Size: S, M...)
            'variants' => $this->when($this->has_variants, fn () => ProductVariantResource::collection($variants)),
            'options' => $this->when($this->has_variants, fn () => $this->availableOptions($variants)),
            'is_featured' => $this->is_featured,
            'rating_average' => round((float) $this->rating_average, 1),
            'reviews_count' => (int) $this->reviews_count,
            'main_image' => $mainImage ? asset('storage/'.$mainImage->path) : null,
            'images' => ProductImageResource::collection($this->whenLoaded('images')),
            'category' => new CategoryResource($this->whenLoaded('category')),
        ];
    }

    /**
     * The product's variants with their values. Loaded here only when the controller did not load them.
     *
     * @return Collection<int, ProductVariant>
     */
    private function loadedVariants(): Collection
    {
        $this->resource->loadMissing('variants.values.attribute');

        // Each variant reads the product price and stock threshold without a new query
        return $this->variants->each(fn (ProductVariant $variant) => $variant->setRelation('product', $this->resource));
    }

    /**
     * The attributes used by the active variants, each with the values that can be chosen.
     *
     * @param  Collection<int, ProductVariant>  $variants
     * @return array<int, array{id: int, name: string, name_km: ?string, slug: string, values: array<int, array{id: int, value: string, value_km: ?string}>}>
     */
    private function availableOptions(Collection $variants): array
    {
        return $variants
            ->where('is_active', true)
            ->flatMap(fn (ProductVariant $variant) => $variant->values)
            ->unique('id')
            ->groupBy('attribute_id')
            ->sortKeys()
            ->map(function (Collection $values) {
                $attribute = $values->first()->attribute;

                return [
                    'id' => $attribute->id,
                    'name' => $attribute->name,
                    'name_km' => $attribute->name_km,
                    'slug' => $attribute->slug,
                    'values' => $values->sortBy('id')->map(fn (AttributeValue $value) => [
                        'id' => $value->id,
                        'value' => $value->value,
                        'value_km' => $value->value_km,
                    ])->values()->all(),
                ];
            })
            ->values()
            ->all();
    }
}
