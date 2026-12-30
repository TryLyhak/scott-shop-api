<?php

namespace App\Console\Commands;

use App\Http\Requests\Admin\SaveProductSpecsRequest;
use App\Http\Requests\Admin\SaveProductVariantRequest;
use App\Http\Requests\Admin\StoreProductRequest;
use App\Http\Requests\Admin\UpdateProductRequest;
use App\Services\AuditLogger;
use App\Services\ProductService;
use App\Services\ProductVariantService;
use Illuminate\Console\Command;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

/**
 * Deletes the old orders and products and adds 27 new products (3 in each product category),
 * so the shop starts fresh. The products are created through the same services and checked with
 * the same rules as in the admin (ProductService, ProductVariantService, the admin Form Requests).
 *
 * DRY RUN by default: it only checks and prints. With --force (and a "yes") it does everything in
 * ONE database transaction; picture files are removed only after the transaction succeeded.
 * It refuses to run in production, stops (touching nothing) when anything is not as expected,
 * and does nothing when the new products already exist (safe to run twice).
 *
 * Kept: users, addresses, categories, banners, coupons, delivery fees, roles, chat, the audit log.
 */
class FreshCatalog extends Command
{
    protected $signature = 'shop:fresh-catalog
                            {--force : Really do it (without it, this is a dry run that changes nothing)}';

    protected $description = 'Dry run (default) or delete the old orders and products and add 27 new products';

    /** Emptied in this order (children first, so no foreign key blocks a delete) */
    public const TABLES = [
        'payment_events', 'refunds', 'return_requests', 'payments', 'coupon_usages', 'order_status_histories', 'order_items', 'orders',
        'loyalty_transactions', 'notifications', 'stock_movements', 'reviews', 'wishlist_items', 'cart_items',
        'product_comparisons', 'recently_viewed_products', 'flash_sale_products', 'flash_sales',
        'product_variant_values', 'product_variants', 'product_specs', 'product_images', 'products',
    ];

    private const CONFIRM = 'Delete all the rows and files listed above and add the 27 new products? This cannot be undone';

    public function handle(ProductService $products, ProductVariantService $variants): int
    {
        if (app()->isProduction()) {
            $this->error('Refused: APP_ENV is production. This command is only for the development database.');

            return self::FAILURE;
        }

        $force = (bool) $this->option('force');
        $this->line($force ? '<fg=red>DELETE AND ADD MODE (--force)</>' : '<fg=green>DRY RUN: nothing will be changed</>');

        $catalog = require database_path('data/fresh_catalog_products.php');
        $newSkus = array_column($catalog, 'sku');

        // Safe to run twice: all new products there = already done; only some = something went wrong
        $existing = DB::table('products')->whereIn('sku', $newSkus)->count();
        if ($existing === count($newSkus)) {
            $this->info('Already done: the '.count($newSkus).' new products (FC-...) exist. Nothing was changed.');

            return self::SUCCESS;
        }

        [$problems, $prepared] = $this->check($catalog, $existing);
        if ($problems !== []) {
            $this->error('Stopped: the data is not as expected. Nothing was changed.');
            foreach ($problems as $problem) {
                $this->line(" - {$problem}");
            }

            return self::FAILURE;
        }

        $files = $this->picturesToDelete();
        $this->printPlan($prepared, $files);

        if (! $force) {
            $this->newLine();
            $this->info('Dry run finished. Nothing was changed. Run again with --force to do it.');

            return self::SUCCESS;
        }

        if (! $this->confirm(self::CONFIRM, false)) {
            $this->warn('Cancelled. Nothing was changed.');

            return self::FAILURE;
        }

        // One transaction: if any step fails, nothing at all changes.
        // asSystem(): the audit lines written here say "System" on the audit page.
        $deleted = AuditLogger::asSystem(fn () => DB::transaction(function () use ($prepared, $products, $variants) {
            $counts = [];
            foreach (self::TABLES as $table) {
                $counts[$table] = DB::table($table)->delete();
            }
            DB::table('loyalty_accounts')->where('balance', '!=', 0)->update(['balance' => 0, 'updated_at' => now()]);

            foreach ($prepared as $item) {
                $this->addProduct($item, $products, $variants);
            }

            app(AuditLogger::class)->record(
                null,
                'system.catalog_reset',
                "Reset the catalog: deleted {$counts['orders']} orders and {$counts['products']} products, added ".count($prepared).' products (shop:fresh-catalog).',
                null,
                ['deleted' => $counts, 'products_added' => count($prepared)],
            );

            return $counts;
        }));

        $this->table(['Table', 'Deleted'], collect($deleted)->map(fn ($count, $table) => [$table, $count])->values()->all());

        // Files last, only after the rows are gone for good
        $disk = Storage::disk('public');
        foreach ($files as $file) {
            $disk->delete($file);
        }
        foreach ($disk->directories('products') as $folder) {
            if ($disk->allFiles($folder) === []) {
                $disk->deleteDirectory($folder);
            }
        }

        $this->info('Done. Added '.count($prepared).' products, removed '.count($files).' picture files. Add the pictures in Admin > Products.');

        return self::SUCCESS;
    }

    /**
     * Checks everything before anything changes, and turns each product into checked data.
     *
     * @param  list<array<string, mixed>>  $catalog
     * @return array{0: list<string>, 1: list<array<string, mixed>>}
     */
    private function check(array $catalog, int $existingSkus): array
    {
        $problems = [];

        if ($existingSkus > 0) {
            $problems[] = "{$existingSkus} of the ".count($catalog).' new SKUs already exist (FC-...). Delete them in the admin, or restore your backup, then try again.';
        }

        foreach ([...self::TABLES, 'loyalty_accounts', 'audit_logs'] as $table) {
            if (! Schema::hasTable($table)) {
                $problems[] = "The table {$table} is missing.";
            }
        }

        // Every table that points at a table this command empties must be emptied too: otherwise
        // a delete would be blocked, or would silently delete rows of a table nobody listed
        $pointing = collect(DB::select(
            'SELECT DISTINCT TABLE_NAME AS name, REFERENCED_TABLE_NAME AS target FROM information_schema.KEY_COLUMN_USAGE
             WHERE TABLE_SCHEMA = DATABASE() AND REFERENCED_TABLE_NAME IN ('.implode(',', array_fill(0, count(self::TABLES), '?')).')',
            self::TABLES,
        ))->reject(fn ($row) => in_array($row->name, self::TABLES, true));
        foreach ($pointing as $row) {
            $problems[] = "The table {$row->name} points at {$row->target}, and this command does not know it.";
        }

        // Pictures must be inside products/
        foreach (DB::table('product_images')->pluck('path') as $path) {
            if (! str_starts_with($path, 'products/') || str_contains($path, '..')) {
                $problems[] = "A product picture is outside storage/app/public/products: {$path}";
            }
        }

        $categories = DB::table('categories')->pluck('id', 'slug');
        $values = DB::table('attribute_values')
            ->join('attributes', 'attributes.id', '=', 'attribute_values.attribute_id')
            ->get(['attribute_values.id', 'attributes.slug', 'attribute_values.value'])
            ->mapWithKeys(fn ($row) => ["{$row->slug}={$row->value}" => $row->id]);

        $prepared = [];
        foreach ($catalog as $item) {
            $sku = $item['sku'];
            $categoryId = $categories[$item['category']] ?? null;
            if ($categoryId === null) {
                $problems[] = "{$sku}: the category with the slug \"{$item['category']}\" is missing.";

                continue;
            }

            $hasVariants = ($item['variants'] ?? []) !== [];
            $product = [
                'category_id' => $categoryId,
                'name' => $item['name'],
                'name_km' => $item['name_km'],
                'description' => $item['description'],
                'description_km' => $item['description_km'],
                'brand' => $item['brand'],
                'price' => $item['price'],
                'sale_price' => $item['sale_price'] ?? null,
                'sku' => $sku,
                // Products with options keep their stock on the options
                'stock_quantity' => $hasVariants ? 0 : $item['stock'],
                'low_stock_threshold' => 5,
                'is_featured' => $item['is_featured'] ?? false,
                'status' => 'active',
            ];

            $options = [];
            foreach ($item['variants'] ?? [] as $variant) {
                $ids = [];
                foreach ($variant['values'] as $attribute => $value) {
                    $id = $values["{$attribute}={$value}"] ?? null;
                    if ($id === null) {
                        $problems[] = "{$variant['sku']}: the option value ".ucfirst($attribute)." = {$value} is missing (Admin > Options).";
                    }
                    $ids[] = $id;
                }
                $options[] = ['sku' => $variant['sku'], 'price' => $variant['price'], 'stock_quantity' => $variant['stock'], 'is_active' => true, 'attribute_value_ids' => $ids];
            }

            // The same shape as SaveProductSpecsRequest::specs() (the admin form)
            $specs = array_map(fn (array $spec, int $position) => [
                'name' => $spec['name'],
                'name_km' => $spec['name_km'] ?? null,
                'value' => $spec['value'],
                'value_km' => $spec['value_km'] ?? null,
                'sort_order' => $position,
            ], $item['specs'], array_keys($item['specs']));

            // The same rules as the admin forms
            $problems = [...$problems, ...$this->validate($sku, new StoreProductRequest, $product)];
            if ($hasVariants) {
                $problems = [...$problems, ...$this->validate($sku, new UpdateProductRequest, ['has_variants' => true])];
                foreach ($options as $option) {
                    if (! in_array(null, $option['attribute_value_ids'], true)) {
                        $problems = [...$problems, ...$this->validate($option['sku'], new SaveProductVariantRequest, $option)];
                    }
                }
            }
            $problems = [...$problems, ...$this->validate($sku, new SaveProductSpecsRequest, ['specs' => $item['specs']])];

            $prepared[] = ['category' => $item['category'], 'product' => $product, 'variants' => $options, 'specs' => $specs];
        }

        return [$problems, $prepared];
    }

    /**
     * @param  array<string, mixed>  $data
     * @return list<string> the problems (empty = the admin would accept it)
     */
    private function validate(string $sku, FormRequest $request, array $data): array
    {
        try {
            Validator::make($data, $request->rules(), $request->messages())->validate();

            return [];
        } catch (ValidationException $exception) {
            return array_map(fn (string $message) => "{$sku}: {$message}", array_merge(...array_values($exception->errors())));
        }
    }

    /** Adds one product the way the admin does: create, switch on options, add options, save specs */
    private function addProduct(array $item, ProductService $products, ProductVariantService $variants): void
    {
        $product = $products->create(null, $item['product']);

        if ($item['variants'] !== []) {
            $products->update(null, $product, ['has_variants' => true]);
            foreach ($item['variants'] as $variant) {
                $variants->create(null, $product, $variant);
            }
        }

        $products->saveSpecs(null, $product, $item['specs']);
    }

    /** @return list<string> paths inside the public disk */
    private function picturesToDelete(): array
    {
        return DB::table('product_images')->orderBy('id')->pluck('path')->all();
    }

    /**
     * @param  list<array<string, mixed>>  $prepared
     * @param  list<string>  $files
     */
    private function printPlan(array $prepared, array $files): void
    {
        $this->newLine();
        $this->line('Rows to delete, in this order:');
        $this->table(['Table', 'Rows'], array_map(fn ($table) => [$table, DB::table($table)->count()], self::TABLES));
        $this->line('Points balances set back to 0: '.DB::table('loyalty_accounts')->where('balance', '!=', 0)->count().' accounts');
        $this->line('Picture files to delete: '.count($files).' (in storage/app/public/products)');
        $this->line('Kept: users, addresses, categories, banners, coupons, delivery fees, roles, chat and the audit log.');

        $this->newLine();
        $this->line('Products to add ('.count($prepared).'):');
        $this->table(['Category', 'SKU', 'Name', 'Price', 'Options', 'Stock'], array_map(fn ($item) => [
            $item['category'],
            $item['product']['sku'],
            $item['product']['name'],
            '$'.number_format((float) $item['product']['price'], 2).($item['product']['sale_price'] ? ' (sale $'.number_format((float) $item['product']['sale_price'], 2).')' : ''),
            count($item['variants']) ?: '-',
            $item['variants'] === [] ? $item['product']['stock_quantity'] : array_sum(array_column($item['variants'], 'stock_quantity')),
        ], $prepared));
    }
}
