<?php

namespace Tests\Feature;

use App\Models\AttributeValue;
use App\Models\AuditLog;
use App\Models\Coupon;
use App\Models\FlashSale;
use App\Models\Product;
use App\Models\ProductAttribute;
use App\Models\ProductVariant;
use Illuminate\Support\Carbon;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class FlashSaleTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        // Every test runs at the same moment, so the dates below are easy to read
        $this->travelTo(Carbon::parse('2026-12-10 12:00:00', 'UTC'));
    }

    // A flash sale with some products. $lines: [[product, 'percent'|'fixed', value], ...]
    private function makeSale(array $lines, string $startsAt, string $endsAt, bool $active = true, string $name = '12.12 Sale'): FlashSale
    {
        $sale = FlashSale::create([
            'name' => $name,
            'starts_at' => Carbon::parse($startsAt, 'UTC'),
            'ends_at' => Carbon::parse($endsAt, 'UTC'),
            'is_active' => $active,
        ]);

        foreach ($lines as [$product, $type, $value]) {
            $sale->items()->create([
                'product_id' => $product->id,
                'discount_type' => $type,
                'discount_value' => $value,
            ]);
        }

        return $sale;
    }

    // A sale that is running right now (it started yesterday and ends tomorrow)
    private function makeLiveSale(Product $product, string $type = 'percent', float $value = 20): FlashSale
    {
        return $this->makeSale([[$product, $type, $value]], '2026-12-09 00:00', '2026-12-11 00:00');
    }

    // The body of a valid "create flash sale" request
    private function salePayload(Product $product, array $overrides = []): array
    {
        return array_merge([
            'name' => 'Weekend Sale',
            'starts_at' => '2026-12-12T00:00:00Z',
            'ends_at' => '2026-12-13T00:00:00Z',
            'products' => [
                ['product_id' => $product->id, 'discount_type' => 'percent', 'discount_value' => 25],
            ],
        ], $overrides);
    }

    private function productJson(Product $product): array
    {
        return $this->getJson("/api/v1/products/{$product->slug}")->assertOk()->json('data');
    }

    // ---- Prices ----

    public function test_a_live_flash_sale_lowers_the_product_price(): void
    {
        $product = $this->makeProduct(['price' => 100]);
        $sale = $this->makeLiveSale($product, 'percent', 20);

        $data = $this->productJson($product);

        $this->assertEquals(100, $data['price']);       // the old price, to show crossed out
        $this->assertEquals(80, $data['current_price']);
        $this->assertTrue($data['on_sale']);
        $this->assertSame($sale->id, $data['flash_sale']['id']);
        $this->assertSame('12.12 Sale', $data['flash_sale']['name']);
        $this->assertSame('2026-12-11T00:00:00+00:00', $data['flash_sale']['ends_at']);

        // The product list gives the same price
        $list = $this->getJson('/api/v1/products')->assertOk();
        $this->assertEquals(80, $list->json('data.0.current_price'));
    }

    public function test_the_sale_starts_and_ends_by_itself_without_a_cron_job(): void
    {
        $product = $this->makeProduct(['price' => 100]);
        $this->makeSale([[$product, 'percent', 50]], '2026-12-12 00:00', '2026-12-13 00:00');

        // Scheduled: not yet
        $this->assertEquals(100, $this->productJson($product)['current_price']);
        $this->assertNull($this->productJson($product)['flash_sale']);

        // At the start time it is live
        $this->travelTo(Carbon::parse('2026-12-12 00:00:00', 'UTC'));
        $this->assertEquals(50, $this->productJson($product)['current_price']);

        // At the end time it is over
        $this->travelTo(Carbon::parse('2026-12-13 00:00:00', 'UTC'));
        $this->assertEquals(100, $this->productJson($product)['current_price']);
        $this->assertFalse($this->productJson($product)['on_sale']);
    }

    public function test_an_inactive_sale_changes_nothing(): void
    {
        $product = $this->makeProduct(['price' => 100]);
        $this->makeSale([[$product, 'percent', 50]], '2026-12-09 00:00', '2026-12-11 00:00', active: false);

        $this->assertEquals(100, $this->productJson($product)['current_price']);
        $this->assertNull($this->productJson($product)['flash_sale']);
    }

    public function test_a_fixed_discount_bigger_than_the_price_is_ignored(): void
    {
        $cheap = $this->makeProduct(['price' => 10]);
        $other = $this->makeProduct(['price' => 30]);
        $this->makeSale([[$cheap, 'fixed', 15], [$other, 'fixed', 5.5]], '2026-12-09 00:00', '2026-12-11 00:00');

        // QA BUG-02: never free and never below zero. The product keeps its normal price.
        $this->assertEquals(10, $this->productJson($cheap)['current_price']);
        $this->assertNull($this->productJson($cheap)['flash_sale']);
        $this->assertEquals(24.5, $this->productJson($other)['current_price']);
    }

    public function test_the_normal_sale_price_and_the_flash_price_never_stack(): void
    {
        // Normal price 100, normal sale price 70
        $small = $this->makeProduct(['price' => 100, 'sale_price' => 70]);
        $big = $this->makeProduct(['price' => 100, 'sale_price' => 70]);

        // 20% off = 80: the normal sale price (70) is cheaper, so it stays
        // 40% off = 60: the flash price is cheaper. It is taken from 100, not from 70.
        $this->makeSale([[$small, 'percent', 20], [$big, 'percent', 40]], '2026-12-09 00:00', '2026-12-11 00:00');

        $smallData = $this->productJson($small);
        $this->assertEquals(70, $smallData['current_price']);
        $this->assertNull($smallData['flash_sale']);

        $bigData = $this->productJson($big);
        $this->assertEquals(60, $bigData['current_price']);
        $this->assertNotNull($bigData['flash_sale']);
    }

    public function test_variants_get_the_discount_on_their_own_price(): void
    {
        // Product price 20. Variant M has no own price (20). Variant L: price 30, sale price 25.
        $product = $this->makeProduct(['price' => 20, 'stock_quantity' => 0, 'has_variants' => true]);
        $size = ProductAttribute::firstOrCreate(['slug' => 'size'], ['name' => 'Size']);

        $medium = ProductVariant::create(['product_id' => $product->id, 'sku' => 'FS-M', 'stock_quantity' => 10, 'is_active' => true]);
        $medium->values()->attach(AttributeValue::firstOrCreate(['attribute_id' => $size->id, 'value' => 'M'])->id);

        $large = ProductVariant::create(['product_id' => $product->id, 'sku' => 'FS-L', 'price' => 30, 'sale_price' => 25, 'stock_quantity' => 5, 'is_active' => true]);
        $large->values()->attach(AttributeValue::firstOrCreate(['attribute_id' => $size->id, 'value' => 'L'])->id);

        $this->makeLiveSale($product, 'percent', 50);

        $data = $this->productJson($product);
        $this->assertEquals(10, $data['current_price']);
        $this->assertEquals(10, $data['variants'][0]['current_price']);   // 50% of 20
        $this->assertEquals(15, $data['variants'][1]['current_price']);   // 50% of 30 (cheaper than 25)
        $this->assertNotNull($data['variants'][1]['flash_sale']);

        // The cart uses the variant's flash price too
        Sanctum::actingAs($this->makeCustomer());
        $this->postJson('/api/v1/cart/items', ['product_id' => $product->id, 'variant_id' => $large->id, 'quantity' => 2])
            ->assertCreated();

        $cart = $this->getJson('/api/v1/cart')->assertOk();
        $this->assertEquals(15, $cart->json('data.items.0.unit_price'));
        $this->assertEquals(30, $cart->json('data.subtotal'));
    }

    // ---- Cart, quote and checkout ----

    public function test_the_cart_quote_and_checkout_use_the_flash_price_and_the_coupon_comes_after(): void
    {
        $product = $this->makeProduct(['price' => 50]);
        $sale = $this->makeLiveSale($product, 'percent', 20); // 40 each
        Coupon::create(['code' => 'WELCOME10', 'type' => 'percent', 'value' => 10, 'is_active' => true]);

        $customer = $this->makeCustomer();
        $address = $this->makeAddress($customer);
        $this->putInCart($customer, $product, 2);
        Sanctum::actingAs($customer);

        // Cart: 2 x 40 = 80
        $cart = $this->getJson('/api/v1/cart')->assertOk();
        $this->assertEquals(40, $cart->json('data.items.0.unit_price'));
        $this->assertEquals(80, $cart->json('data.subtotal'));
        $this->assertSame($sale->id, $cart->json('data.items.0.flash_sale.id'));

        // Quote: the coupon is 10% of the flash subtotal (80), not of the old one (100)
        $quote = $this->getJson("/api/v1/delivery/quote?address_id={$address->id}&coupon_code=WELCOME10")->assertOk();
        $this->assertEquals(80, $quote->json('data.subtotal'));
        $this->assertEquals(8, $quote->json('data.discount.amount'));

        // Checkout
        $this->app['auth']->forgetGuards();
        $order = $this->placeOrder($customer, $product, 2, ['coupon_code' => 'WELCOME10']);
        $item = $order->items()->first();

        $this->assertEquals(80, $order->subtotal);
        $this->assertEquals(8, $order->discount_total);
        $this->assertEquals(80 - 8 + (float) $order->delivery_fee, (float) $order->total);
        $this->assertEquals(40, $item->unit_price);  // the price paid is kept in the order
        $this->assertEquals(80, $item->line_total);
        $this->assertSame($sale->id, $item->flash_sale_id);
    }

    public function test_the_order_keeps_the_flash_price_after_the_sale_ends(): void
    {
        $product = $this->makeProduct(['price' => 50]);
        $this->makeLiveSale($product, 'fixed', 10);

        $order = $this->placeOrder($this->makeCustomer(), $product);

        // The sale is over: new orders pay the normal price, the old order does not change
        $this->travelTo(Carbon::parse('2026-12-12 00:00:00', 'UTC'));
        $later = $this->placeOrder($this->makeCustomer(), $product);

        $this->assertEquals(40, $order->items()->first()->unit_price);
        $this->assertEquals(50, $later->items()->first()->unit_price);
        $this->assertNull($later->items()->first()->flash_sale_id);
    }

    // ---- Admin: create, validation, overlap ----

    public function test_a_store_manager_can_create_a_flash_sale_and_it_is_audited(): void
    {
        $product = $this->makeProduct(['price' => 40]);
        $manager = $this->makeStaff('store_manager');
        Sanctum::actingAs($manager);

        // Phnom Penh time (+07:00) is stored as UTC: 20:00 in Phnom Penh = 13:00 UTC
        $response = $this->postJson('/api/v1/admin/flash-sales', $this->salePayload($product, [
            'starts_at' => '2026-12-12T20:00:00+07:00',
            'ends_at' => '2026-12-12T23:00:00+07:00',
        ]))->assertCreated();

        $response->assertJsonPath('data.status', 'scheduled')
            ->assertJsonPath('data.is_active', true)
            ->assertJsonPath('data.starts_at', '2026-12-12T13:00:00+00:00')
            ->assertJsonPath('data.products.0.product_id', $product->id)
            ->assertJsonPath('data.products.0.discount_type', 'percent');
        $this->assertEquals(30, $response->json('data.products.0.flash_price')); // 25% off 40

        $this->assertDatabaseHas('audit_logs', [
            'user_id' => $manager->id,
            'action' => 'flash_sale.created',
            'subject_id' => $response->json('data.id'),
        ]);
    }

    // Review finding B6: a fixed discount as big as the cheapest option's price made that option free
    public function test_a_fixed_discount_cannot_make_the_product_or_one_of_its_options_free(): void
    {
        // A T-shirt for $20 with three options: M uses the product price ($20), L costs $12,
        // and XL costs $5 but is switched off (customers cannot buy it, so it does not count)
        $shirt = $this->makeProduct(['price' => 20, 'has_variants' => true]);
        $size = ProductAttribute::firstOrCreate(['slug' => 'size'], ['name' => 'Size']);
        foreach ([['M', null, true], ['L', 12, true], ['XL', 5, false]] as [$value, $price, $active]) {
            $variant = ProductVariant::create([
                'product_id' => $shirt->id,
                'sku' => "SHIRT-{$value}",
                'price' => $price,
                'stock_quantity' => 5,
                'is_active' => $active,
            ]);
            $variant->values()->attach(AttributeValue::firstOrCreate(['attribute_id' => $size->id, 'value' => $value])->id);
        }
        $mug = $this->makeProduct(['price' => 30]);

        Sanctum::actingAs($this->makeStaff('store_manager'));

        $line = fn (Product $product, float $value) => ['products' => [
            ['product_id' => $product->id, 'discount_type' => 'fixed', 'discount_value' => $value],
        ]];

        // Equal to, or more than, the cheapest price the customer can buy: refused
        foreach ([[$shirt, 12], [$shirt, 15], [$mug, 30], [$mug, 31]] as [$product, $value]) {
            $this->postJson('/api/v1/admin/flash-sales', $this->salePayload($product, $line($product, $value)))
                ->assertUnprocessable()
                ->assertJsonValidationErrors('products.0.discount_value');
        }
        $this->assertSame(0, FlashSale::count());

        // Just under it: accepted
        $this->postJson('/api/v1/admin/flash-sales', $this->salePayload($shirt, $line($shirt, 11.99)))->assertCreated();
        $this->postJson('/api/v1/admin/flash-sales', $this->salePayload($mug, $line($mug, 29.99) + [
            'starts_at' => '2026-12-14T00:00:00Z',
            'ends_at' => '2026-12-15T00:00:00Z',
        ]))->assertCreated();
    }

    public function test_invalid_sales_are_refused(): void
    {
        $product = $this->makeProduct();
        Sanctum::actingAs($this->makeStaff('store_manager'));

        // The end must be after the start
        $this->postJson('/api/v1/admin/flash-sales', $this->salePayload($product, [
            'starts_at' => '2026-12-13T00:00:00Z',
            'ends_at' => '2026-12-12T00:00:00Z',
        ]))->assertUnprocessable()->assertJsonValidationErrors(['ends_at']);

        // A new sale cannot be over already
        $this->postJson('/api/v1/admin/flash-sales', $this->salePayload($product, [
            'starts_at' => '2026-12-01T00:00:00Z',
            'ends_at' => '2026-12-02T00:00:00Z',
        ]))->assertUnprocessable()->assertJsonValidationErrors(['ends_at']);

        // Percent above 100, no products, the same product twice
        $this->postJson('/api/v1/admin/flash-sales', $this->salePayload($product, [
            'products' => [['product_id' => $product->id, 'discount_type' => 'percent', 'discount_value' => 150]],
        ]))->assertUnprocessable()->assertJsonValidationErrors(['products.0.discount_value']);

        $this->postJson('/api/v1/admin/flash-sales', $this->salePayload($product, ['products' => []]))
            ->assertUnprocessable()->assertJsonValidationErrors(['products']);

        $line = ['product_id' => $product->id, 'discount_type' => 'fixed', 'discount_value' => 1];
        $this->postJson('/api/v1/admin/flash-sales', $this->salePayload($product, ['products' => [$line, $line]]))
            ->assertUnprocessable()->assertJsonValidationErrors(['products.1.product_id']);

        $this->assertDatabaseCount('flash_sales', 0);
    }

    public function test_a_product_cannot_be_in_two_overlapping_sales(): void
    {
        $product = $this->makeProduct(['name' => 'Blue Shirt']);
        $this->makeSale([[$product, 'percent', 10]], '2026-12-12 00:00', '2026-12-13 00:00', name: 'Big Sale');
        Sanctum::actingAs($this->makeStaff('store_manager'));

        // 12:00 to 18:00 on the 12th is inside Big Sale
        $response = $this->postJson('/api/v1/admin/flash-sales', $this->salePayload($product, [
            'starts_at' => '2026-12-12T12:00:00Z',
            'ends_at' => '2026-12-12T18:00:00Z',
        ]))->assertUnprocessable()->assertJsonValidationErrors(['products.0.product_id']);

        $this->assertStringContainsString('Blue Shirt is already in the flash sale "Big Sale"', $response->json('errors')['products.0.product_id'][0]);

        // Starting exactly when Big Sale ends is fine
        $this->postJson('/api/v1/admin/flash-sales', $this->salePayload($product, [
            'starts_at' => '2026-12-13T00:00:00Z',
            'ends_at' => '2026-12-14T00:00:00Z',
        ]))->assertCreated();
    }

    public function test_an_inactive_sale_does_not_block_and_cannot_be_reactivated_into_a_clash(): void
    {
        $product = $this->makeProduct();
        $old = $this->makeSale([[$product, 'percent', 10]], '2026-12-12 00:00', '2026-12-13 00:00', active: false);
        Sanctum::actingAs($this->makeStaff('store_manager'));

        // The switched-off sale does not block a new one at the same time
        $this->postJson('/api/v1/admin/flash-sales', $this->salePayload($product))->assertCreated();

        // But switching it back on would make two sales at once
        $this->patchJson("/api/v1/admin/flash-sales/{$old->id}", ['is_active' => true])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['products.0.product_id']);

        $this->assertFalse($old->fresh()->is_active);
    }

    // ---- Admin: update, delete, permissions ----

    public function test_a_sale_can_be_edited_and_switched_off(): void
    {
        $shirt = $this->makeProduct();
        $hat = $this->makeProduct();
        $sale = $this->makeSale([[$shirt, 'percent', 10]], '2026-12-12 00:00', '2026-12-13 00:00');
        $manager = $this->makeStaff('store_manager');
        Sanctum::actingAs($manager);

        // A sale never clashes with itself: the dates and the products can change
        $this->patchJson("/api/v1/admin/flash-sales/{$sale->id}", [
            'name' => 'Bigger Sale',
            'ends_at' => '2026-12-14T00:00:00Z',
            'products' => [['product_id' => $hat->id, 'discount_type' => 'fixed', 'discount_value' => 2]],
        ])->assertOk()
            ->assertJsonPath('data.name', 'Bigger Sale')
            ->assertJsonPath('data.ends_at', '2026-12-14T00:00:00+00:00')
            ->assertJsonPath('data.products.0.product_id', $hat->id)
            ->assertJsonCount(1, 'data.products');

        // Only one date sent: it is still checked against the other one
        $this->patchJson("/api/v1/admin/flash-sales/{$sale->id}", ['ends_at' => '2026-12-11T00:00:00Z'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['ends_at']);

        // Switch it off with only is_active
        $this->patchJson("/api/v1/admin/flash-sales/{$sale->id}", ['is_active' => false])
            ->assertOk()
            ->assertJsonPath('data.status', 'inactive');

        $this->assertSame(2, AuditLog::where('action', 'flash_sale.updated')->where('user_id', $manager->id)->count());
    }

    public function test_an_unused_sale_can_be_deleted_but_a_used_one_cannot(): void
    {
        $product = $this->makeProduct();
        $unused = $this->makeSale([[$product, 'percent', 10]], '2026-12-20 00:00', '2026-12-21 00:00');
        $used = $this->makeLiveSale($product);
        $this->placeOrder($this->makeCustomer(), $product);

        $manager = $this->makeStaff('store_manager');
        Sanctum::actingAs($manager);

        $this->deleteJson("/api/v1/admin/flash-sales/{$unused->id}")->assertOk();
        $this->assertDatabaseMissing('flash_sales', ['id' => $unused->id]);
        $this->assertDatabaseHas('audit_logs', ['action' => 'flash_sale.deleted', 'subject_id' => $unused->id]);

        $this->deleteJson("/api/v1/admin/flash-sales/{$used->id}")
            ->assertStatus(409)
            ->assertJsonPath('message', 'Orders were placed at this flash sale\'s prices, so it cannot be deleted. Deactivate it instead.');
        $this->assertDatabaseHas('flash_sales', ['id' => $used->id]);

        $this->getJson("/api/v1/admin/flash-sales/{$used->id}")
            ->assertOk()
            ->assertJsonPath('data.order_items_count', 1)
            ->assertJsonPath('data.status', 'live');
    }

    public function test_the_admin_list_can_filter_by_status(): void
    {
        $product = $this->makeProduct();
        $live = $this->makeLiveSale($product);
        $this->makeSale([[$product, 'percent', 10]], '2026-12-20 00:00', '2026-12-21 00:00', name: 'Later');
        Sanctum::actingAs($this->makeStaff('super_admin'));

        $this->getJson('/api/v1/admin/flash-sales')->assertOk()->assertJsonCount(2, 'data');

        $this->getJson('/api/v1/admin/flash-sales?status=live')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $live->id)
            ->assertJsonPath('data.0.products_count', 1);

        $this->getJson('/api/v1/admin/flash-sales?status=scheduled')
            ->assertOk()
            ->assertJsonPath('data.0.name', 'Later');
    }

    public function test_only_staff_with_promotions_manage_can_use_the_admin_api(): void
    {
        $product = $this->makeProduct();
        $sale = $this->makeLiveSale($product);

        foreach ([$this->makeCustomer(), $this->makeStaff('order_staff')] as $user) {
            Sanctum::actingAs($user);

            $this->getJson('/api/v1/admin/flash-sales')->assertForbidden();
            $this->postJson('/api/v1/admin/flash-sales', $this->salePayload($product))->assertForbidden();
            $this->patchJson("/api/v1/admin/flash-sales/{$sale->id}", ['is_active' => false])->assertForbidden();
            $this->deleteJson("/api/v1/admin/flash-sales/{$sale->id}")->assertForbidden();
        }

        $this->assertTrue($sale->fresh()->is_active);
    }

    // ---- Public ----

    public function test_the_active_endpoint_lists_only_live_sales_with_their_products(): void
    {
        $shirt = $this->makeProduct(['price' => 20]);
        $archived = $this->makeProduct(['status' => 'archived']);
        $later = $this->makeProduct();
        $off = $this->makeProduct();

        $live = $this->makeSale([[$shirt, 'percent', 50], [$archived, 'percent', 50]], '2026-12-09 00:00', '2026-12-11 00:00');
        $this->makeSale([[$later, 'percent', 10]], '2026-12-20 00:00', '2026-12-21 00:00');             // scheduled
        $this->makeSale([[$off, 'percent', 10]], '2026-12-09 00:00', '2026-12-11 00:00', active: false); // inactive
        $this->makeSale([[$off, 'percent', 10]], '2026-12-01 00:00', '2026-12-02 00:00');                // ended

        // No login needed
        $response = $this->getJson('/api/v1/flash-sales/active')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $live->id)
            ->assertJsonPath('data.0.ends_at', '2026-12-11T00:00:00+00:00')
            ->assertJsonCount(1, 'data.0.products') // the archived product is hidden
            ->assertJsonPath('data.0.products.0.id', $shirt->id)
            ->assertJsonPath('meta.server_time', '2026-12-10T12:00:00+00:00');

        $this->assertEquals(10, $response->json('data.0.products.0.current_price')); // 50% off 20
    }
}
