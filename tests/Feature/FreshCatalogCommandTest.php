<?php

namespace Tests\Feature;

use App\Models\AuditLog;
use App\Models\Category;
use App\Models\Product;
use App\Models\StockMovement;
use App\Models\User;
use App\Services\AuditLogger;
use App\Services\ProductVariantService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * shop:fresh-catalog: deletes the old orders and products and adds 27 new products
 * (3 in each of the 9 product categories) through the same services as the admin.
 */
class FreshCatalogCommandTest extends TestCase
{
    private const CONFIRM = 'Delete all the rows and files listed above and add the 27 new products? This cannot be undone';

    /** The tables the command must never empty */
    private const KEPT = ['users', 'addresses', 'categories', 'promotional_banners', 'coupons', 'delivery_zones',
        'delivery_zone_provinces', 'roles', 'permissions', 'conversations', 'messages', 'carts', 'wishlists', 'loyalty_accounts'];

    /** The tables the command empties */
    private const EMPTIED = ['payment_events', 'refunds', 'return_requests', 'payments', 'coupon_usages', 'order_status_histories', 'order_items',
        'orders', 'loyalty_transactions', 'notifications', 'stock_movements', 'reviews', 'wishlist_items', 'cart_items',
        'product_comparisons', 'recently_viewed_products', 'flash_sale_products', 'flash_sales', 'product_variant_values',
        'product_variants', 'product_specs', 'product_images', 'products'];

    private User $customer;

    private string $oldPicture;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('public');
        $this->makeCategoriesAndOptions();
        $this->makeOldShopData();
    }

    // ---- The shop as it is before the reset ----

    private function makeCategoriesAndOptions(): void
    {
        $parents = ['electronics' => 'Electronics', 'fashion' => 'Fashion', 'toys-games' => 'Toys & Games'];
        foreach ($parents as $slug => $name) {
            Category::create(['name' => $name, 'slug' => $slug]);
        }
        $leaves = [
            'phones' => ['Phones', 'electronics'], 'laptops' => ['Laptops', 'electronics'],
            'mens-clothing' => ["Men's Clothing", 'fashion'], 'womens-clothing' => ["Women's Clothing", 'fashion'],
            'jewelry' => ['Jewelry', null], 'home-living' => ['Home & Living', null],
            'anime' => ['Anime', 'toys-games'], 'car' => ['Car', 'toys-games'], 'airplane' => ['Airplane', 'toys-games'],
        ];
        foreach ($leaves as $slug => [$name, $parent]) {
            Category::create(['name' => $name, 'slug' => $slug, 'parent_id' => $parent ? Category::where('slug', $parent)->value('id') : null]);
        }

        $options = ['size' => ['Size', ['S', 'M', 'L', 'XL']], 'color' => ['Color', ['Black', 'Blue', 'Red', 'White']], 'storage' => ['Storage', ['64GB', '128GB', '256GB']]];
        foreach ($options as $slug => [$name, $values]) {
            $attributeId = DB::table('attributes')->insertGetId(['name' => $name, 'slug' => $slug, 'created_at' => now(), 'updated_at' => now()]);
            foreach ($values as $value) {
                DB::table('attribute_values')->insert(['attribute_id' => $attributeId, 'value' => $value, 'created_at' => now(), 'updated_at' => now()]);
            }
        }
    }

    private function makeOldShopData(): void
    {
        $this->customer = $this->makeCustomer();
        $product = $this->makeProduct(['name' => 'Old Lamp', 'sku' => 'OLD-1']);

        // A picture file and its row
        $this->oldPicture = "products/{$product->id}/old.jpg";
        Storage::disk('public')->put($this->oldPicture, 'x');
        $product->images()->create(['path' => $this->oldPicture, 'is_main' => true, 'sort_order' => 0]);
        $product->specs()->create(['name' => 'Colour', 'value' => 'Red', 'sort_order' => 0]);

        $order = $this->placeOrder($this->customer, $product); // order, items, payment, history, stock movement
        $order->returnRequest()->create(['reason' => 'damaged']);

        DB::table('reviews')->insert(['product_id' => $product->id, 'user_id' => $this->customer->id, 'rating' => 5, 'status' => 'approved', 'created_at' => now(), 'updated_at' => now()]);
        $wishlistId = DB::table('wishlists')->insertGetId(['user_id' => $this->customer->id, 'created_at' => now(), 'updated_at' => now()]);
        DB::table('wishlist_items')->insert(['wishlist_id' => $wishlistId, 'product_id' => $product->id, 'created_at' => now(), 'updated_at' => now()]);
        $this->putInCart($this->customer, $product);
        DB::table('product_comparisons')->insert(['user_id' => $this->customer->id, 'product_id' => $product->id, 'created_at' => now()]);
        DB::table('recently_viewed_products')->insert(['user_id' => $this->customer->id, 'product_id' => $product->id, 'viewed_at' => now()]);
        $accountId = DB::table('loyalty_accounts')->insertGetId(['user_id' => $this->customer->id, 'balance' => 50, 'created_at' => now(), 'updated_at' => now()]);
        DB::table('loyalty_transactions')->insert(['account_id' => $accountId, 'type' => 'earn', 'points' => 50, 'balance_after' => 50, 'created_at' => now()]);
        DB::table('notifications')->insert(['id' => (string) Str::uuid(), 'type' => 'qa', 'notifiable_type' => User::class, 'notifiable_id' => $this->customer->id, 'data' => '{}', 'created_at' => now(), 'updated_at' => now()]);
        DB::table('coupons')->insert(['code' => 'QAKEEP', 'type' => 'fixed', 'value' => 1, 'is_active' => true, 'created_at' => now(), 'updated_at' => now()]);
        DB::table('promotional_banners')->insert(['title' => 'QA Banner kept', 'image_path' => 'banners/qa.jpg', 'sort_order' => 1, 'is_active' => true, 'created_at' => now(), 'updated_at' => now()]);
        app(AuditLogger::class)->record($this->makeStaff('super_admin'), 'product.created', 'An old line that must stay.');
    }

    /** @return array<string, int> rows per table */
    private function counts(): array
    {
        return collect([...self::KEPT, ...self::EMPTIED, 'audit_logs'])->mapWithKeys(fn ($table) => [$table => DB::table($table)->count()])->all();
    }

    private function runForce(): void
    {
        $this->artisan('shop:fresh-catalog', ['--force' => true])->expectsConfirmation(self::CONFIRM, 'yes')->assertSuccessful();
    }

    // ---- Tests ----

    public function test_the_dry_run_lists_everything_and_changes_nothing(): void
    {
        $before = $this->counts();

        $this->artisan('shop:fresh-catalog')
            ->expectsOutputToContain('DRY RUN')
            ->expectsOutputToContain('FC-PHN-001')
            ->expectsOutputToContain('Dry run finished. Nothing was changed.')
            ->assertSuccessful();

        $this->assertSame($before, $this->counts());
        Storage::disk('public')->assertExists($this->oldPicture);
    }

    public function test_force_deletes_the_old_orders_and_products_and_keeps_everything_else(): void
    {
        $before = $this->counts();
        $oldAuditIds = AuditLog::pluck('id')->all();

        $this->runForce();

        foreach (self::KEPT as $table) {
            $this->assertSame($before[$table], DB::table($table)->count(), "{$table} is kept");
        }
        foreach (['payment_events', 'refunds', 'return_requests', 'payments', 'coupon_usages', 'order_status_histories', 'order_items', 'orders',
            'loyalty_transactions', 'notifications', 'reviews', 'wishlist_items', 'cart_items', 'product_comparisons',
            'recently_viewed_products', 'flash_sale_products', 'flash_sales', 'product_images'] as $table) {
            $this->assertSame(0, DB::table($table)->count(), "{$table} is emptied");
        }
        $this->assertFalse(Product::where('sku', 'OLD-1')->exists());
        $this->assertSame(0, (int) DB::table('loyalty_accounts')->sum('balance'), 'every points balance is back to 0');
        Storage::disk('public')->assertMissing($this->oldPicture);

        // The audit log keeps every old line and gets the new ones
        $this->assertSame(count($oldAuditIds), AuditLog::whereIn('id', $oldAuditIds)->count());
        $this->assertSame(27, AuditLog::where('action', 'product.created')->whereNotIn('id', $oldAuditIds)->count());
    }

    public function test_the_27_products_are_complete_in_both_languages_and_have_their_stock_history(): void
    {
        $this->runForce();

        $products = Product::with(['specs', 'variants.values', 'category'])->get();
        $this->assertCount(27, $products);
        $this->assertSame(9, $products->pluck('category_id')->unique()->count());
        $perCategory = $products->countBy(fn ($product) => $product->category->slug)->all();
        ksort($perCategory);
        $this->assertSame(['airplane' => 3, 'anime' => 3, 'car' => 3, 'home-living' => 3, 'jewelry' => 3, 'laptops' => 3,
            'mens-clothing' => 3, 'phones' => 3, 'womens-clothing' => 3], $perCategory);

        foreach ($products as $product) {
            $this->assertStringStartsWith('FC-', $product->sku);
            $this->assertSame('active', $product->status, $product->sku);
            foreach (['name_km', 'description', 'description_km', 'brand'] as $field) {
                $this->assertNotEmpty($product->{$field}, "{$product->sku} {$field}");
            }
            $this->assertGreaterThanOrEqual(3, $product->specs->count(), $product->sku);
            foreach ($product->specs as $spec) {
                $this->assertNotEmpty($spec->name_km, "{$product->sku} spec {$spec->name}");
                $this->assertNotEmpty($spec->value_km, "{$product->sku} spec {$spec->name}");
            }

            if ($product->has_variants) {
                $this->assertGreaterThan(0, $product->variants->count(), $product->sku);
                foreach ($product->variants as $variant) {
                    $this->assertGreaterThan(5, $variant->stock_quantity, $variant->sku); // above the low-stock level
                    $this->assertSame(1, StockMovement::where('variant_id', $variant->id)->where('reason', 'variant_created')->count(), $variant->sku);
                }
            } else {
                $this->assertGreaterThan(5, $product->stock_quantity, $product->sku);
                $this->assertSame(1, StockMovement::where('product_id', $product->id)->where('reason', 'product_created')->count(), $product->sku);
            }
        }

        // Phones use Storage x Color, clothing uses Size x Color
        $phone = $products->firstWhere('sku', 'FC-PHN-001');
        $this->assertTrue($phone->has_variants);
        $this->assertEqualsCanonicalizing(['Storage', 'Color'], $phone->variants->first()->values->map(fn ($value) => $value->attribute->name)->all());
        $shirt = $products->firstWhere('sku', 'FC-MEN-001');
        $this->assertEqualsCanonicalizing(['Size', 'Color'], $shirt->variants->first()->values->map(fn ($value) => $value->attribute->name)->all());

        // The shop shows them
        $this->assertSame(27, $this->getJson('/api/v1/products?per_page=50')->assertOk()->json('meta.total'));
        $this->getJson("/api/v1/products/{$phone->slug}")->assertOk()->assertJsonPath('data.slug', $phone->slug)->assertJsonPath('data.name_km', $phone->name_km);
    }

    public function test_the_audit_lines_of_the_command_have_no_user_and_are_marked_as_the_system(): void
    {
        $this->runForce();

        $reset = AuditLog::where('action', 'system.catalog_reset')->sole();
        $this->assertNull($reset->user_id);
        $this->assertTrue($reset->metadata[AuditLogger::SYSTEM_MARK]);
        $this->assertSame(27, $reset->metadata['products_added']);
        $this->assertStringStartsWith('Reset the catalog: deleted 1 orders and 1 products, added 27 products', $reset->description);
        // The IP a command line records (Laravel's stand-in request in the console)
        $this->assertSame('127.0.0.1', $reset->ip_address);

        $created = AuditLog::where('action', 'product.created')->whereNull('user_id')->get();
        $this->assertCount(27, $created);
        $this->assertTrue($created->every(fn ($line) => ($line->metadata[AuditLogger::SYSTEM_MARK] ?? false) === true));

        // The admin page gets "by_system" for them
        Sanctum::actingAs($this->makeStaff('super_admin'));
        $row = collect($this->getJson('/api/v1/admin/audit-logs?per_page=100')->json('data'))->firstWhere('action', 'system.catalog_reset');
        $this->assertTrue($row['by_system']);
        $this->assertNull($row['actor']);
    }

    public function test_the_khmer_texts_are_khmer_and_each_spec_name_has_one_khmer_word(): void
    {
        $catalog = require database_path('data/fresh_catalog_products.php');
        $khmerWords = [];

        foreach ($catalog as $item) {
            foreach (['name_km', 'description_km'] as $field) {
                $this->assertMatchesRegularExpression('/\p{Khmer}/u', $item[$field], "{$item['sku']} {$field} has Khmer words");
            }
            foreach ($item['specs'] as $spec) {
                $khmerWords[$spec['name']][$spec['name_km']] = true;
            }
        }

        // The compare page lines specs up by name: the same name must always read the same in Khmer
        foreach ($khmerWords as $name => $words) {
            $this->assertCount(1, $words, "\"{$name}\" is written as: ".implode(', ', array_keys($words)));
        }
    }

    public function test_a_second_force_run_adds_nothing(): void
    {
        $this->runForce();
        $after = $this->counts();

        $this->artisan('shop:fresh-catalog', ['--force' => true])
            ->expectsOutputToContain('Already done')
            ->assertSuccessful(); // no question: nothing to do

        $this->assertSame($after, $this->counts());
    }

    public function test_it_stops_and_changes_nothing_when_only_some_of_the_new_products_exist(): void
    {
        $this->makeProduct(['sku' => 'FC-LAP-002', 'name' => 'Half done']);
        $before = $this->counts();

        $this->artisan('shop:fresh-catalog', ['--force' => true])
            ->expectsOutputToContain('Stopped')
            ->expectsOutputToContain('1 of the 27 new SKUs already exist')
            ->assertFailed();

        $this->assertSame($before, $this->counts());
    }

    public function test_it_stops_and_changes_nothing_when_a_category_is_missing(): void
    {
        Category::where('slug', 'airplane')->update(['slug' => 'planes']);
        $before = $this->counts();

        $this->artisan('shop:fresh-catalog', ['--force' => true])
            ->expectsOutputToContain('Stopped')
            ->expectsOutputToContain('airplane')
            ->assertFailed();

        $this->assertSame($before, $this->counts());
    }

    public function test_it_stops_and_changes_nothing_when_an_option_value_is_missing(): void
    {
        DB::table('attribute_values')->where('value', '256GB')->delete();
        $before = $this->counts();

        $this->artisan('shop:fresh-catalog')->expectsOutputToContain('Storage = 256GB')->assertFailed();

        $this->assertSame($before, $this->counts());
    }

    public function test_it_stops_when_an_unknown_table_points_at_a_table_it_would_empty(): void
    {
        // A new table that the command does not know, pointing at reviews (not only at orders or products).
        // Creating a table ends the test's transaction, so this test empties every table afterwards.
        $this->startRaceTest();
        DB::statement('CREATE TABLE qa_review_notes (id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, review_id BIGINT UNSIGNED NOT NULL,
            CONSTRAINT qa_review_notes_review FOREIGN KEY (review_id) REFERENCES reviews (id) ON DELETE CASCADE)');

        try {
            $before = $this->counts();
            $this->artisan('shop:fresh-catalog', ['--force' => true])
                ->expectsOutputToContain('qa_review_notes')
                ->assertFailed();
            $this->assertSame($before, $this->counts());
        } finally {
            DB::statement('DROP TABLE IF EXISTS qa_review_notes');
        }
    }

    public function test_a_failure_halfway_changes_nothing_at_all(): void
    {
        $before = $this->counts();
        // Adding the first option fails, after the old rows were already deleted inside the transaction
        $this->mock(ProductVariantService::class)
            ->shouldReceive('create')->andThrow(new \RuntimeException('QA: something broke halfway'));

        try {
            $this->artisan('shop:fresh-catalog', ['--force' => true])->expectsConfirmation(self::CONFIRM, 'yes')->run();
            $this->fail('The command should have stopped with the error.');
        } catch (\RuntimeException $exception) {
            $this->assertSame('QA: something broke halfway', $exception->getMessage());
        }

        $this->assertSame($before, $this->counts());
        Storage::disk('public')->assertExists($this->oldPicture);
    }

    public function test_the_specs_are_saved_in_the_same_shape_as_the_admin_form_saves_them(): void
    {
        $this->runForce();

        $phone = Product::where('sku', 'FC-PHN-001')->firstOrFail();
        $this->assertSame([0, 1, 2], $phone->specs()->orderBy('sort_order')->pluck('sort_order')->all());
        $this->assertSame('អេក្រង់', $phone->specs()->where('name', 'Screen')->value('name_km'));
    }

    public function test_answering_no_changes_nothing(): void
    {
        $before = $this->counts();

        $this->artisan('shop:fresh-catalog', ['--force' => true])->expectsConfirmation(self::CONFIRM, 'no')->assertFailed();

        $this->assertSame($before, $this->counts());
        Storage::disk('public')->assertExists($this->oldPicture);
    }

    public function test_it_refuses_to_run_in_production(): void
    {
        $before = $this->counts();
        $this->app['env'] = 'production';

        try {
            $this->artisan('shop:fresh-catalog', ['--force' => true])->expectsOutputToContain('production')->assertFailed();
        } finally {
            $this->app['env'] = 'testing';
        }

        $this->assertSame($before, $this->counts());
    }
}
