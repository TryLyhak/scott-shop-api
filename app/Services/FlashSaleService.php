<?php

namespace App\Services;

use App\Models\FlashSale;
use App\Models\FlashSaleProduct;
use App\Models\Product;
use App\Models\ProductVariant;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class FlashSaleService
{
    // The relation to eager-load on products, so prices need no extra query per product
    public const RELATION = 'liveFlashSaleItem.flashSale';

    /**
     * The price a customer pays for one unit right now, in cents, and the flash sale that gave it.
     *
     * Rule: a flash discount and the normal sale price never stack. The customer gets the
     * LOWER of the two. "flash_sale" is only filled in when the flash price is the one used.
     *
     * @return array{unit_cents: int, flash_sale: ?FlashSale}
     */
    public function priceFor(Product $product, ?ProductVariant $variant = null): array
    {
        // The variant reads the product price from this relation (no new query)
        $variant?->setRelation('product', $product);

        // The normal price right now (it already includes a normal sale price)
        $normalCents = $this->toCents($variant ? $variant->current_price : $product->current_price);

        $product->loadMissing(self::RELATION);
        $item = $product->liveFlashSaleItem;

        if (! $item) {
            return ['unit_cents' => $normalCents, 'flash_sale' => null];
        }

        // The flash discount is taken from the full price: the variant's own price, or the product price
        $baseCents = $this->toCents($variant ? $variant->effective_price : $product->price);
        $flashCents = $this->discountedCents($baseCents, $item->discount_type, (float) $item->discount_value);

        // The normal sale price is cheaper (or the same): keep it, no flash sale
        if ($flashCents >= $normalCents) {
            return ['unit_cents' => $normalCents, 'flash_sale' => null];
        }

        return ['unit_cents' => $flashCents, 'flash_sale' => $item->flashSale];
    }

    // A price after a discount, in cents. It never goes below 0.
    public function discountedCents(int $baseCents, string $type, float $value): int
    {
        $discountCents = $type === 'percent'
            ? (int) round($baseCents * $value / 100)
            : $this->toCents($value);

        return max(0, $baseCents - $discountCents);
    }

    /**
     * The small block the shop shows next to a flash price (null when there is none).
     *
     * @return array{id: int, name: string, ends_at: string}|null
     */
    public static function summary(?FlashSale $sale): ?array
    {
        return $sale ? [
            'id' => $sale->id,
            'name' => $sale->name,
            'ends_at' => $sale->ends_at->toIso8601String(),
        ] : null;
    }

    /**
     * Creates a flash sale (when $sale is null) or updates one, with its products.
     * Fields that are missing from $data keep their current value.
     *
     * @param  array{name?: string, name_km?: ?string, description?: ?string, starts_at?: string, ends_at?: string, is_active?: bool, products?: array<int, array{product_id: int, discount_type: string, discount_value: float}>}  $data
     */
    public function save(?FlashSale $sale, array $data): FlashSale
    {
        return DB::transaction(function () use ($sale, $data) {
            $fields = collect($data)->except('products')->all();

            // The admin sends local times like "2026-12-12T20:00:00+07:00".
            // The database keeps UTC, so convert first (Laravel would drop the +07:00 otherwise).
            foreach (['starts_at', 'ends_at'] as $field) {
                if (isset($fields[$field])) {
                    $fields[$field] = Carbon::parse($fields[$field])->utc();
                }
            }

            $sale ??= new FlashSale(['is_active' => true]);
            $sale->fill($fields);

            // Checked here too, because an edit may send only one of the two dates
            if ($sale->ends_at->lte($sale->starts_at)) {
                throw ValidationException::withMessages([
                    'ends_at' => 'The end date must be after the start date.',
                ]);
            }

            // The products: the new list, or the ones the sale already has
            $lines = $data['products'] ?? $sale->items()->get(['product_id', 'discount_type', 'discount_value'])->toArray();
            $productIds = array_map(fn ($line) => (int) $line['product_id'], $lines);

            // Lock these products: two admins saving at the same moment cannot both pass the check
            Product::whereIn('id', $productIds)->orderBy('id')->lockForUpdate()->get();

            // An inactive sale changes no price, so it can never conflict
            if ($sale->is_active) {
                $this->ensureNoOverlap($productIds, $sale->starts_at, $sale->ends_at, $sale->id);
            }

            $sale->save();

            if (isset($data['products'])) {
                // Remove the products that are no longer in the list, then add or update the rest
                $sale->items()->whereNotIn('product_id', $productIds)->delete();

                foreach ($data['products'] as $line) {
                    $sale->items()->updateOrCreate(
                        ['product_id' => $line['product_id']],
                        ['discount_type' => $line['discount_type'], 'discount_value' => $line['discount_value']],
                    );
                }
            }

            return $sale;
        });
    }

    /**
     * A product can be in only ONE active sale at a time. Throws a 422 that names the clash.
     * Two date ranges overlap when each one starts before the other one ends.
     * A sale that ends at 20:00 and one that starts at 20:00 do NOT overlap.
     *
     * @param  array<int, int>  $productIds
     */
    public function ensureNoOverlap(array $productIds, Carbon $startsAt, Carbon $endsAt, ?int $ignoreSaleId = null): void
    {
        $clashes = FlashSaleProduct::query()
            ->with(['flashSale', 'product:id,name'])
            ->whereIn('product_id', $productIds)
            ->whereHas('flashSale', function ($sale) use ($startsAt, $endsAt, $ignoreSaleId) {
                $sale->where('is_active', true)
                    ->where('starts_at', '<', $endsAt)
                    ->where('ends_at', '>', $startsAt)
                    ->when($ignoreSaleId, fn ($query) => $query->whereKeyNot($ignoreSaleId));
            })
            ->get();

        if ($clashes->isEmpty()) {
            return;
        }

        // One message per product, on the line of the form where that product is
        $errors = [];
        foreach ($clashes->unique('product_id') as $clash) {
            $index = array_search($clash->product_id, $productIds, true);
            $errors["products.{$index}.product_id"] = sprintf(
                '%s is already in the flash sale "%s" (%s to %s UTC).',
                $clash->product->name,
                $clash->flashSale->name,
                $clash->flashSale->starts_at->format('Y-m-d H:i'),
                $clash->flashSale->ends_at->format('Y-m-d H:i'),
            );
        }

        throw ValidationException::withMessages($errors);
    }

    // Money as whole cents, to avoid rounding errors
    private function toCents(float|string|null $amount): int
    {
        return (int) round((float) $amount * 100);
    }
}
