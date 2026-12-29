<?php

namespace App\Services;

use App\Models\Product;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Creating a product and saving its specifications. The admin pages use this through
 * ProductController and ProductSpecController; a command can use it too ($actor = null).
 * The data must already be checked (StoreProductRequest / SaveProductSpecsRequest rules).
 */
class ProductService
{
    public function __construct(private AuditLogger $audit, private StockService $stock, private FlashSaleService $flashSales) {}

    /**
     * Creates a product from checked data (the fields of StoreProductRequest).
     *
     * @param  array<string, mixed>  $data
     */
    public function create(?User $actor, array $data): Product
    {
        // Build the slug from the name when staff did not type one
        $data['slug'] = $this->makeUniqueSlug($data['slug'] ?? $data['name']);

        // New products start as drafts unless staff choose another status
        $data['status'] = $data['status'] ?? 'draft';

        $product = Product::create($data);
        $product->refresh(); // to get the category and images relationships loaded

        // The starting stock is the first row of the stock history (products with options
        // keep their stock on the options, which write their own first row)
        if (! $product->has_variants) {
            $this->stock->recordStart($product, null, $actor);
        }

        $this->audit->record(
            $actor,
            'product.created',
            "Created the product {$product->name} ({$product->status}).",
            $product,
            ['name' => $product->name, 'sku' => $product->sku, 'status' => $product->status, 'price' => (float) $product->price],
        );

        return $product;
    }

    /**
     * Changes a product with checked data (the fields of UpdateProductRequest that were sent),
     * and writes the same audit lines as the admin edit.
     *
     * @param  array<string, mixed>  $data
     */
    public function update(?User $actor, Product $product, array $data): Product
    {
        $product->fill($data);

        // A new price may not make the product free during a flash sale. With options, the product
        // price only counts when an active option follows it (or when no option is active).
        if ($product->isDirty('price')) {
            $optionPrices = $product->has_variants ? $product->variants()->where('is_active', true)->pluck('price') : collect();

            if ($optionPrices->isEmpty() || $optionPrices->contains(null)) {
                $this->flashSales->ensurePriceIsNotFree($product, $product->price);
            }
        }

        $changed = $product->getDirty();
        $before = array_intersect_key($product->getOriginal(), $changed);
        $product->save();

        $this->auditUpdate($actor, $product, $before, $changed);

        return $product;
    }

    // Fields whose old and new values are kept in the audit trail. Long texts (descriptions)
    // are only named, never copied, so the trail stays small and holds no full request.
    private const AUDITED_VALUES = [
        'name', 'sku', 'price', 'sale_price', 'stock_quantity', 'low_stock_threshold',
        'category_id', 'is_featured', 'has_variants', 'status', 'brand',
    ];

    /**
     * A status change is its own entry (published / archived / back to draft);
     * any other change is one "updated" entry listing the fields.
     *
     * @param  array<string, mixed>  $before
     * @param  array<string, mixed>  $changed
     */
    private function auditUpdate(?User $staff, Product $product, array $before, array $changed): void
    {
        if (array_key_exists('status', $changed)) {
            $action = match ($product->status) {
                'active' => 'product.published',
                'archived' => 'product.archived',
                default => 'product.unpublished',
            };
            $this->audit->record($staff, $action, "Changed the product {$product->name} from {$before['status']} to {$product->status}.", $product, [
                'from' => $before['status'],
                'to' => $product->status,
            ]);
            unset($changed['status']);
        }

        if ($changed === []) {
            return;
        }

        $values = [];
        foreach (array_intersect_key($changed, array_flip(self::AUDITED_VALUES)) as $field => $new) {
            $values[$field] = ['from' => $before[$field] ?? null, 'to' => $new];
        }

        $this->audit->record($staff, 'product.updated', "Updated the product {$product->name}: ".implode(', ', array_keys($changed)).'.', $product, [
            'fields' => array_keys($changed),
            'changes' => $values,
        ]);
    }

    /**
     * The new list replaces the old one. One audit line, only when something changed.
     *
     * @param  list<array{name: string, name_km: ?string, value: string, value_km: ?string}>  $specs
     * @return list<array{name: string, name_km: ?string, value: string, value_km: ?string}> the specs after saving
     */
    public function saveSpecs(?User $actor, Product $product, array $specs): array
    {
        $before = $this->specRows($product);

        // Delete and insert together: all or nothing
        DB::transaction(function () use ($product, $specs) {
            $product->specs()->delete();
            $product->specs()->createMany($specs);
        });

        $after = $this->specRows($product);
        if ($after !== $before) {
            $this->audit->record($actor, 'product.specs_updated', "Updated the specifications of the product {$product->name}.", $product, [
                'before' => count($before),
                'after' => count($after),
                'names' => array_column($after, 'name'),
            ]);
        }

        return $after;
    }

    /** @return list<array{name: string, name_km: ?string, value: string, value_km: ?string}> */
    public function specRows(Product $product): array
    {
        return $product->specs()->get(['name', 'name_km', 'value', 'value_km'])
            ->map(fn ($spec) => $spec->only(['name', 'name_km', 'value', 'value_km']))
            ->all();
    }

    // "Silver Chain" becomes "silver-chain". If it exists, we try silver-chain-2, -3, ...
    private function makeUniqueSlug(string $source): string
    {
        $base = Str::slug($source) ?: 'product';
        $slug = $base;
        $counter = 2;

        while (Product::where('slug', $slug)->exists()) {
            $slug = $base.'-'.$counter;
            $counter++;
        }

        return $slug;
    }
}
