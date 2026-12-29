<?php

namespace Tests\Feature;

use App\Models\AttributeValue;
use App\Models\FlashSale;
use App\Models\Product;
use App\Models\ProductAttribute;
use App\Models\ProductVariant;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

// QA BUG-02: a flash sale can never make a product free.
// 1. Staff cannot save a price, an option or a flash sale that would lead to $0.
// 2. Whatever is in the database, a flash price of $0 is never used: the normal price counts.
class FlashSaleNeverFreeTest extends TestCase
{
    // A flash sale written straight into the database, so without the checks of the admin API
    private function sale(Product $product, string $type, float $value, array $attributes = []): FlashSale
    {
        $sale = FlashSale::create(array_merge([
            'name' => 'Weekend Sale',
            'starts_at' => now()->subHour(),
            'ends_at' => now()->addDay(),
            'is_active' => true,
        ], $attributes));
        $sale->items()->create(['product_id' => $product->id, 'discount_type' => $type, 'discount_value' => $value]);

        return $sale;
    }

    private function option(Product $product, string $sku, ?float $price, bool $active = true): ProductVariant
    {
        return ProductVariant::create([
            'product_id' => $product->id, 'sku' => $sku, 'price' => $price, 'stock_quantity' => 10, 'is_active' => $active,
        ]);
    }

    private function asManager(): void
    {
        Sanctum::actingAs($this->makeStaff('store_manager'));
    }

    private function shown(Product $product): array
    {
        return $this->getJson("/api/v1/products/{$product->slug}")->assertOk()->json('data');
    }

    private function salePayload(Product $product, string $type, float $value): array
    {
        return [
            'name' => 'New sale',
            'starts_at' => now()->addDay()->toIso8601String(),
            'ends_at' => now()->addDays(2)->toIso8601String(),
            'products' => [['product_id' => $product->id, 'discount_type' => $type, 'discount_value' => $value]],
        ];
    }

    // ---- 1. Changing the product price ----

    // The case from the QA report: $10 off a $15 product, then the price is lowered to $9
    public function test_a_product_price_cannot_drop_to_the_fixed_flash_discount(): void
    {
        $product = $this->makeProduct(['price' => 15]);
        $this->sale($product, 'fixed', 10);
        $this->asManager();
        $url = "/api/v1/admin/products/{$product->id}";

        foreach ([9, 10] as $price) {
            $this->patchJson($url, ['price' => $price])
                ->assertUnprocessable()
                ->assertJsonPath('errors.price.0', 'With the flash sale "Weekend Sale" ($10.00 off), this price would make the product free. Use a higher price, or change the flash sale first.');
        }
        $this->assertEquals(15, $product->fresh()->price);
        $this->assertDatabaseMissing('audit_logs', ['action' => 'product.updated']);

        // One cent above the discount is allowed, and so is a higher price
        $this->patchJson($url, ['price' => 10.01])->assertOk();
        $this->assertEquals(0.01, $this->shown($product)['current_price']);
        $this->patchJson($url, ['price' => 25])->assertOk();
        $this->assertEquals(15, $this->shown($product)['current_price']);
    }

    public function test_a_planned_sale_counts_but_an_ended_or_switched_off_sale_does_not(): void
    {
        $this->asManager();
        $cases = [
            [['starts_at' => now()->addDay(), 'ends_at' => now()->addDays(2)], 422],
            [['starts_at' => now()->subDays(2), 'ends_at' => now()->subDay()], 200],
            [['is_active' => false], 200],
        ];

        foreach ($cases as [$attributes, $status]) {
            $product = $this->makeProduct(['price' => 15]);
            $this->sale($product, 'fixed', 10, $attributes);

            $this->patchJson("/api/v1/admin/products/{$product->id}", ['price' => 9])->assertStatus($status);
        }
    }

    public function test_other_edits_still_work_when_an_old_sale_is_already_wrong(): void
    {
        $product = $this->makeProduct(['price' => 9]);
        $this->sale($product, 'fixed', 10);
        $this->asManager();

        // The admin form always sends the price too: an unchanged price is not a price change
        $this->patchJson("/api/v1/admin/products/{$product->id}", ['name' => 'New name', 'price' => 9])->assertOk();
        $this->assertSame('New name', $product->fresh()->name);
    }

    public function test_a_percent_sale_and_a_product_without_a_sale_do_not_block_price_changes(): void
    {
        $percent = $this->makeProduct(['price' => 100]);
        $this->sale($percent, 'percent', 20);
        $normal = $this->makeProduct(['price' => 100]);
        $this->asManager();

        foreach ([$percent, $normal] as $product) {
            $this->patchJson("/api/v1/admin/products/{$product->id}", ['price' => 5])->assertOk();
        }
        $this->assertEquals(4, $this->shown($percent)['current_price']);
        $this->assertEquals(5, $this->shown($normal)['current_price']);
    }

    // ---- 2. Options (variants) ----

    public function test_the_product_price_counts_only_when_an_option_uses_it(): void
    {
        $this->asManager();

        // Every option has its own price: nobody pays the product price
        $own = $this->makeProduct(['price' => 20, 'has_variants' => true]);
        $this->option($own, 'OWN-M', 30);
        $this->sale($own, 'fixed', 10);
        $this->patchJson("/api/v1/admin/products/{$own->id}", ['price' => 9])->assertOk();

        // One option follows the product price
        $follows = $this->makeProduct(['price' => 20, 'has_variants' => true]);
        $this->option($follows, 'FOL-M', 30);
        $this->option($follows, 'FOL-L', null);
        $this->sale($follows, 'fixed', 10);
        $this->patchJson("/api/v1/admin/products/{$follows->id}", ['price' => 9])
            ->assertUnprocessable()->assertJsonValidationErrors('price');
    }

    public function test_an_option_price_cannot_drop_to_the_flash_discount(): void
    {
        $product = $this->makeProduct(['price' => 20, 'has_variants' => true]);
        $option = $this->option($product, 'OPT-M', 30);
        $this->sale($product, 'fixed', 10);
        $this->asManager();
        $url = "/api/v1/admin/products/{$product->id}/variants/{$option->id}";

        $this->patchJson($url, ['price' => 10])->assertUnprocessable()->assertJsonValidationErrors('price');
        $this->assertEquals(30, $option->fresh()->price);

        $this->patchJson($url, ['price' => 12])->assertOk();
        $this->patchJson($url, ['price' => null])->assertOk(); // follows the product price of $20
        $this->assertEquals(10, $this->shown($product)['current_price']);

        // An empty price is refused when the product price is too low
        $this->patchJson($url, ['price' => 30])->assertOk();
        $product->update(['price' => 5]);
        $this->patchJson($url, ['price' => null])->assertUnprocessable()->assertJsonValidationErrors('price');
    }

    public function test_a_cheap_option_cannot_be_added_or_switched_on_during_the_sale(): void
    {
        $product = $this->makeProduct(['price' => 20, 'has_variants' => true]);
        $cheap = $this->option($product, 'CHEAP', 8, active: false); // cannot be bought, so it may exist
        $this->sale($product, 'fixed', 10);
        $this->asManager();
        $url = "/api/v1/admin/products/{$product->id}/variants";

        $this->patchJson("{$url}/{$cheap->id}", ['is_active' => true])->assertUnprocessable()->assertJsonValidationErrors('price');
        $this->assertFalse($cheap->fresh()->is_active);

        // Switched off, its price can still be changed
        $this->patchJson("{$url}/{$cheap->id}", ['price' => 7])->assertOk();

        $cheap->delete();
        $attribute = ProductAttribute::create(['name' => 'Size', 'slug' => 'size']);
        $value = AttributeValue::create(['attribute_id' => $attribute->id, 'value' => 'M']);
        $new = ['sku' => 'NEW-M', 'price' => 8, 'attribute_value_ids' => [$value->id]];
        $this->postJson($url, $new)->assertUnprocessable()->assertJsonValidationErrors('price');
        $this->assertSame(0, $product->variants()->count());
        $this->postJson($url, ['price' => 11] + $new)->assertCreated();
    }

    // ---- 3. Creating and changing a flash sale ----

    #[DataProvider('discountsThatMakeItFree')]
    public function test_a_flash_sale_that_makes_a_product_free_is_refused(float $price, string $type, float $value): void
    {
        $product = $this->makeProduct(['price' => $price]);
        $this->asManager();

        $this->postJson('/api/v1/admin/flash-sales', $this->salePayload($product, $type, $value))
            ->assertUnprocessable()
            ->assertJsonValidationErrors('products.0.discount_value');
        $this->assertDatabaseCount('flash_sales', 0);

        // The same when an existing sale is edited
        $sale = $this->sale($product, 'percent', 10);
        $this->patchJson("/api/v1/admin/flash-sales/{$sale->id}", ['products' => $this->salePayload($product, $type, $value)['products']])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('products.0.discount_value');
        $this->assertEquals(10, $sale->items()->first()->discount_value);
    }

    public static function discountsThatMakeItFree(): array
    {
        return [
            '100 percent' => [10, 'percent', 100],
            'rounds to $0.00' => [0.5, 'percent', 99.99],
            'fixed, same as the price' => [10, 'fixed', 10],
            'fixed, more than the price' => [10, 'fixed', 15],
        ];
    }

    public function test_a_very_big_discount_that_leaves_a_cent_is_allowed(): void
    {
        $this->asManager();
        $product = $this->makeProduct(['price' => 1]);

        $response = $this->postJson('/api/v1/admin/flash-sales', $this->salePayload($product, 'percent', 99))->assertCreated();

        $this->assertEquals(0.01, $response->json('data.products.0.flash_price'));
    }

    public function test_an_old_sale_cannot_be_switched_on_or_moved_when_it_would_make_a_product_free(): void
    {
        $product = $this->makeProduct(['name' => 'Blue Shirt', 'price' => 9]);
        $off = $this->sale($product, 'fixed', 10, ['is_active' => false]);
        $ended = $this->sale($product, 'fixed', 10, ['starts_at' => now()->subDays(3), 'ends_at' => now()->subDays(2)]);
        $this->asManager();

        $response = $this->patchJson("/api/v1/admin/flash-sales/{$off->id}", ['is_active' => true])->assertUnprocessable();
        $this->assertStringContainsString('Blue Shirt', $response->json('errors')['products.0.discount_value'][0]);
        $this->assertFalse($off->fresh()->is_active);

        $this->patchJson("/api/v1/admin/flash-sales/{$ended->id}", ['ends_at' => now()->addDay()->toIso8601String()])
            ->assertUnprocessable()->assertJsonValidationErrors('products.0.discount_value');

        // A normal sale can be switched on; a wrong one can always be renamed or switched off
        $good = $this->sale($this->makeProduct(['price' => 30]), 'fixed', 10, ['is_active' => false]);
        $this->patchJson("/api/v1/admin/flash-sales/{$good->id}", ['is_active' => true])->assertOk();
        $wrong = $this->sale($product, 'fixed', 10);
        $this->patchJson("/api/v1/admin/flash-sales/{$wrong->id}", ['name' => 'Renamed'])->assertOk();
        $this->patchJson("/api/v1/admin/flash-sales/{$wrong->id}", ['is_active' => false])->assertOk();
    }

    // ---- 4. The guarantee: whatever is in the database, a flash price is never $0 ----

    #[DataProvider('discountsThatMakeItFree')]
    public function test_a_wrong_sale_in_the_database_is_ignored_everywhere(float $price, string $type, float $value): void
    {
        $product = $this->makeProduct(['price' => $price]);
        $this->sale($product, $type, $value);

        $data = $this->shown($product);
        $this->assertEquals($price, $data['current_price']);
        $this->assertNull($data['flash_sale']);
        $this->assertFalse($data['on_sale']);
        $this->assertEquals($price, $this->getJson('/api/v1/products')->json('data.0.current_price'));

        $customer = $this->makeCustomer();
        $address = $this->makeAddress($customer);
        $this->putInCart($customer, $product, 2);
        Sanctum::actingAs($customer);
        $this->assertEquals($price, $this->getJson('/api/v1/cart')->json('data.items.0.unit_price'));
        $this->assertEquals($price * 2, $this->getJson("/api/v1/delivery/quote?address_id={$address->id}")->json('data.subtotal'));

        $order = $this->postJson('/api/v1/checkout', [
            'address_id' => $address->id,
            'payment_method' => 'cod',
            'expected_total' => $price * 2 + 1.5,
            'idempotency_key' => Str::random(24),
        ])->assertCreated();
        $this->assertEquals($price * 2, $order->json('data.subtotal'));
        $this->assertDatabaseHas('order_items', ['product_id' => $product->id, 'unit_price' => $price, 'flash_sale_id' => null]);
    }

    public function test_a_wrong_sale_falls_back_to_the_normal_sale_price(): void
    {
        $product = $this->makeProduct(['price' => 10, 'sale_price' => 7]);
        $this->sale($product, 'fixed', 10);

        $data = $this->shown($product);
        $this->assertEquals(7, $data['current_price']);
        $this->assertTrue($data['on_sale']);
        $this->assertNull($data['flash_sale']);
    }

    public function test_only_the_option_that_would_be_free_loses_the_flash_price(): void
    {
        $product = $this->makeProduct(['price' => 20, 'has_variants' => true]);
        $this->option($product, 'TOO-CHEAP', 8);
        $this->option($product, 'NORMAL', null);
        $this->sale($product, 'fixed', 15);

        $prices = collect($this->shown($product)['variants'])->pluck('current_price', 'sku');

        $this->assertEquals(8, $prices['TOO-CHEAP']); // its normal price
        $this->assertEquals(5, $prices['NORMAL']);    // $20 - $15
    }

    public function test_deleting_the_last_option_never_makes_the_product_free(): void
    {
        $product = $this->makeProduct(['price' => 5, 'has_variants' => true]);
        $option = $this->option($product, 'LAST', 30);
        $this->sale($product, 'fixed', 10);
        $this->assertEquals(20, $this->shown($product)['current_price']);

        // The product now sells at its own price of $5, which is below the $10 discount
        $this->asManager();
        $this->deleteJson("/api/v1/admin/products/{$product->id}/variants/{$option->id}")->assertOk();

        $this->assertEquals(5, $this->shown($product)['current_price']);
    }

    public function test_the_message_is_in_khmer_for_khmer_staff(): void
    {
        $product = $this->makeProduct(['price' => 15]);
        $this->sale($product, 'fixed', 10);
        $this->asManager();

        $this->withHeader('Accept-Language', 'km')
            ->patchJson("/api/v1/admin/products/{$product->id}", ['price' => 9])
            ->assertUnprocessable()
            ->assertJsonPath('errors.price.0', __('shop.flash_sale.price_too_low', ['sale' => 'Weekend Sale', 'discount' => '$10.00'], 'km'));
    }
}
