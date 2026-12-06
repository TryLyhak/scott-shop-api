<?php

namespace App\Services;

use App\Models\AttributeValue;
use App\Models\Product;
use App\Models\ProductAttribute;
use App\Models\ProductVariant;
use App\Models\User;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

// Creates, changes and deletes the variants of a product.
// The product row is locked while doing so, so two staff members saving at the same
// moment can never create the same combination twice.
class ProductVariantService
{
    public function __construct(private AuditLogger $audit) {}

    /**
     * Adds a variant to a product.
     *
     * @param  array{sku: string, price?: ?float, sale_price?: ?float, stock_quantity?: int, is_active?: bool, attribute_value_ids: array<int, int>}  $data
     */
    public function create(Product $product, array $data): ProductVariant
    {
        return DB::transaction(function () use ($product, $data) {
            $product = Product::query()->lockForUpdate()->findOrFail($product->id);

            if (! $product->has_variants) {
                throw ValidationException::withMessages([
                    'has_variants' => ['Switch on variants for this product (has_variants = true) before adding variants.'],
                ]);
            }

            $valueIds = $this->normalizeIds($data['attribute_value_ids']);
            $this->ensureValidCombination($product, $valueIds);
            $this->ensureSalePriceIsLower($product, $data['price'] ?? null, $data['sale_price'] ?? null);

            $variant = $product->variants()->create(collect($data)->except('attribute_value_ids')->all());
            $variant->values()->sync($valueIds);

            return $variant;
        });
    }

    /**
     * Changes a variant. Only the fields that were sent are changed.
     *
     * @param  array{sku?: string, price?: ?float, sale_price?: ?float, stock_quantity?: int, is_active?: bool, attribute_value_ids?: array<int, int>}  $data
     */
    public function update(Product $product, ProductVariant $variant, array $data): ProductVariant
    {
        return DB::transaction(function () use ($product, $variant, $data) {
            $product = Product::query()->lockForUpdate()->findOrFail($product->id);

            if (array_key_exists('attribute_value_ids', $data)) {
                $valueIds = $this->normalizeIds($data['attribute_value_ids']);
                $this->ensureValidCombination($product, $valueIds, $variant->id);
            }

            // Use the value from the request if sent, otherwise the saved value
            $price = array_key_exists('price', $data) ? $data['price'] : $variant->price;
            $salePrice = array_key_exists('sale_price', $data) ? $data['sale_price'] : $variant->sale_price;
            $this->ensureSalePriceIsLower($product, $price, $salePrice);

            $variant->update(collect($data)->except('attribute_value_ids')->all());

            if (isset($valueIds)) {
                $variant->values()->sync($valueIds);
            }

            return $variant;
        });
    }

    /**
     * Deletes a variant and records it in the audit trail.
     * When it was the last one, the product switches back to a simple product (has_variants = false).
     *
     * @return bool True when the product has no variants left
     */
    public function delete(?User $actor, Product $product, ProductVariant $variant): bool
    {
        return DB::transaction(function () use ($actor, $product, $variant) {
            $product = Product::query()->lockForUpdate()->findOrFail($product->id);

            // Remember these first, because the variant will be gone afterwards
            $options = $variant->values()->with('attribute')->get()
                ->map(fn (AttributeValue $value) => "{$value->attribute->name}: {$value->value}")
                ->implode(', ');
            $variantId = $variant->id;
            $sku = $variant->sku;

            $variant->delete();

            $wasLast = ! $product->variants()->exists();

            if ($wasLast) {
                $product->update(['has_variants' => false]);
            }

            $this->audit->record(
                $actor,
                'product_variant.deleted',
                "Deleted the variant {$sku} ({$options}) of the product {$product->name}",
                $product,
                ['variant_id' => $variantId, 'sku' => $sku, 'options' => $options, 'was_last_variant' => $wasLast],
            );

            return $wasLast;
        });
    }

    /**
     * The combination rules: one value per attribute, the same attributes as the
     * product's other variants, and no other variant with exactly these values.
     *
     * @param  array<int, int>  $valueIds  sorted attribute value ids
     */
    private function ensureValidCombination(Product $product, array $valueIds, ?int $ignoreVariantId = null): void
    {
        $attributeIds = AttributeValue::query()->whereIn('id', $valueIds)->pluck('attribute_id');

        if ($attributeIds->count() !== $attributeIds->unique()->count()) {
            throw ValidationException::withMessages([
                'attribute_value_ids' => ['Choose only one value per attribute.'],
            ]);
        }

        $otherVariants = $product->variants()
            ->when($ignoreVariantId, fn ($query) => $query->whereKeyNot($ignoreVariantId))
            ->with('values')
            ->get();

        if ($otherVariants->isEmpty()) {
            return;
        }

        $expectedAttributeIds = $this->sortedIds($otherVariants->first()->values->pluck('attribute_id'));

        if ($this->sortedIds($attributeIds) !== $expectedAttributeIds) {
            $names = ProductAttribute::query()->whereIn('id', $expectedAttributeIds)->orderBy('id')->pluck('name')->implode(', ');

            throw ValidationException::withMessages([
                'attribute_value_ids' => ["All variants of this product must use the same attributes: {$names}."],
            ]);
        }

        $duplicate = $otherVariants->first(
            fn (ProductVariant $other) => $this->sortedIds($other->values->pluck('id')) === $valueIds
        );

        if ($duplicate) {
            throw ValidationException::withMessages([
                'attribute_value_ids' => ["A variant with this combination already exists (SKU {$duplicate->sku})."],
            ]);
        }
    }

    // A sale price must be lower than the variant's price, or the product price when the variant has none
    private function ensureSalePriceIsLower(Product $product, mixed $price, mixed $salePrice): void
    {
        $effectivePrice = $price ?? $product->price;

        if ($salePrice !== null && (float) $salePrice >= (float) $effectivePrice) {
            throw ValidationException::withMessages([
                'sale_price' => ['The sale price must be lower than the price.'],
            ]);
        }
    }

    /**
     * @param  array<int, int|string>  $ids
     * @return array<int, int>
     */
    private function normalizeIds(array $ids): array
    {
        return $this->sortedIds(collect($ids));
    }

    /**
     * @return array<int, int>
     */
    private function sortedIds(Collection $ids): array
    {
        return $ids->map(fn ($id) => (int) $id)->unique()->sort()->values()->all();
    }
}
