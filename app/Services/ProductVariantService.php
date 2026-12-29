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
    public function __construct(private AuditLogger $audit, private FlashSaleService $flashSales) {}

    /**
     * Adds a variant to a product.
     *
     * @param  array{sku: string, price?: ?float, sale_price?: ?float, stock_quantity?: int, is_active?: bool, attribute_value_ids: array<int, int>}  $data
     */
    public function create(?User $actor, Product $product, array $data): ProductVariant
    {
        return DB::transaction(function () use ($actor, $product, $data) {
            $product = Product::query()->lockForUpdate()->findOrFail($product->id);

            if (! $product->has_variants) {
                throw ValidationException::withMessages([
                    'has_variants' => ['Switch on variants for this product (has_variants = true) before adding variants.'],
                ]);
            }

            $valueIds = $this->normalizeIds($data['attribute_value_ids']);
            $this->ensureValidCombination($product, $valueIds);
            $this->ensureSalePriceIsLower($data['price'] ?? null, $data['sale_price'] ?? null);

            // An option that can be bought may not be free during a flash sale (no own price = the product price)
            if ($data['is_active'] ?? true) {
                $this->flashSales->ensurePriceIsNotFree($product, $data['price'] ?? $product->price);
            }

            $variant = $product->variants()->create(collect($data)->except('attribute_value_ids')->all());
            $variant->values()->sync($valueIds);

            $variant->load('values');
            // The starting stock is the first row of this option's stock history
            app(StockService::class)->recordStart($product, $variant, $actor);
            $this->audit->record($actor, 'product_variant.created', "Added the variant {$variant->sku} ({$variant->label()}) to the product {$product->name}.", $product, [
                'variant_id' => $variant->id,
                'sku' => $variant->sku,
                'options' => $variant->label(),
                'price' => $variant->price !== null ? (float) $variant->price : null,
                'stock_quantity' => $variant->stock_quantity,
            ]);

            return $variant;
        });
    }

    /**
     * Changes a variant. Only the fields that were sent are changed.
     *
     * @param  array{sku?: string, price?: ?float, sale_price?: ?float, stock_quantity?: int, is_active?: bool, attribute_value_ids?: array<int, int>}  $data
     */
    public function update(?User $actor, Product $product, ProductVariant $variant, array $data): ProductVariant
    {
        return DB::transaction(function () use ($actor, $product, $variant, $data) {
            $product = Product::query()->lockForUpdate()->findOrFail($product->id);

            if (array_key_exists('attribute_value_ids', $data)) {
                $valueIds = $this->normalizeIds($data['attribute_value_ids']);
                $this->ensureValidCombination($product, $valueIds, $variant->id);
            }

            // Use the value from the request if sent, otherwise the saved value
            $price = array_key_exists('price', $data) ? $data['price'] : $variant->price;
            $salePrice = array_key_exists('sale_price', $data) ? $data['sale_price'] : $variant->sale_price;
            $this->ensureSalePriceIsLower($price, $salePrice);

            $variant->fill(collect($data)->except('attribute_value_ids')->all());

            // The same check as for a new option, when its price changes or it is switched on
            if ($variant->is_active && $variant->isDirty(['price', 'is_active'])) {
                $this->flashSales->ensurePriceIsNotFree($product, $variant->price ?? $product->price);
            }

            $changed = $variant->getDirty();
            $before = array_intersect_key($variant->getOriginal(), $changed);
            $variant->save();

            if (isset($valueIds)) {
                $synced = $variant->values()->sync($valueIds);
                if ($synced['attached'] || $synced['detached']) {
                    $changed['options'] = true;
                }
            }

            if ($changed !== []) {
                $variant->load('values');
                $values = [];
                foreach (array_intersect_key($changed, array_flip(['sku', 'price', 'sale_price', 'stock_quantity', 'is_active'])) as $field => $new) {
                    $values[$field] = ['from' => $before[$field] ?? null, 'to' => $new];
                }
                $this->audit->record($actor, 'product_variant.updated', "Updated the variant {$variant->sku} ({$variant->label()}) of the product {$product->name}: ".implode(', ', array_keys($changed)).'.', $product, [
                    'variant_id' => $variant->id,
                    'fields' => array_keys($changed),
                    'changes' => $values,
                ]);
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
            // Lock the product, then the option (the same order as checkout: no deadlocks)
            $product = Product::query()->lockForUpdate()->findOrFail($product->id);
            $variant = $product->variants()->lockForUpdate()->findOrFail($variant->id);
            $stock = app(StockService::class);

            // Remember these first, because the variant will be gone afterwards
            $options = $variant->values()->with('attribute')->get()
                ->map(fn (AttributeValue $value) => "{$value->attribute->name}: {$value->value}")
                ->implode(', ');
            $variantId = $variant->id;
            $sku = $variant->sku;

            // The option's stock leaves with it: one stock history row (it keeps the option's name)
            if ($variant->stock_quantity > 0) {
                $stock->change($product, $variant, -$variant->stock_quantity, 'variant_deleted', null, $actor);
            }

            $variant->delete();

            $wasLast = ! $product->variants()->exists();

            if ($wasLast) {
                $product->update(['has_variants' => false]);

                // The product's own stock is from before it had options. It must not come back
                // to life, so it goes to 0 (staff set the real stock with "Adjust stock").
                if ($product->stock_quantity > 0) {
                    $stock->change($product, null, -$product->stock_quantity, 'variant_deleted', null, $actor);
                }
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

    // A variant sale price needs the variant's own price, and must be lower than it
    private function ensureSalePriceIsLower(mixed $price, mixed $salePrice): void
    {
        // No own price: the variant follows the product's price and sale price
        if ($salePrice !== null && $price === null) {
            throw ValidationException::withMessages([
                'sale_price' => ['Give this option its own price first. Without one, it follows the product price and sale price.'],
            ]);
        }

        if ($salePrice !== null && (float) $salePrice >= (float) $price) {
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
