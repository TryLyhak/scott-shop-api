<?php

namespace Tests\Feature;

use App\Models\AttributeValue;
use App\Models\FlashSale;
use App\Models\Product;
use App\Models\ProductAttribute;
use App\Models\ProductVariant;
use App\Models\User;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

// THE VARIANT PRICE RULE
// - No own price: the variant follows the product, its price AND its sale price.
// - Own price: the variant uses its own price and its own optional sale price.
// The card ("From $X"), the product page, the cart and the checkout all use the same price.
class VariantPricingAndStockTest extends TestCase
{
    // A product with options, priced $20 with a $15 sale price
    private function product(array $attributes = []): Product
    {
        return $this->makeProduct(array_merge([
            'has_variants' => true,
            'price' => 20,
            'sale_price' => 15,
            'stock_quantity' => 0,
            'low_stock_threshold' => 5,
        ], $attributes));
    }

    private function variant(Product $product, string $size, array $attributes = []): ProductVariant
    {
        $attribute = ProductAttribute::firstOrCreate(['slug' => 'size'], ['name' => 'Size']);
        $value = AttributeValue::firstOrCreate(['attribute_id' => $attribute->id, 'value' => $size]);

        $variant = ProductVariant::create(array_merge([
            'product_id' => $product->id,
            'sku' => "SKU-{$product->id}-{$size}",
            'price' => null,
            'sale_price' => null,
            'stock_quantity' => 10,
            'is_active' => true,
        ], $attributes));
        $variant->values()->attach($value->id);

        return $variant;
    }

    private function liveFlashSale(Product $product, float $percent): void
    {
        $sale = FlashSale::create([
            'name' => 'Test sale',
            'starts_at' => now()->subHour(),
            'ends_at' => now()->addHour(),
            'is_active' => true,
        ]);
        $sale->items()->create(['product_id' => $product->id, 'discount_type' => 'percent', 'discount_value' => $percent]);
    }

    // The unit price the cart charges for one variant
    private function cartUnitPrice(User $customer, Product $product, ProductVariant $variant): float
    {
        Sanctum::actingAs($customer);
        $this->postJson('/api/v1/cart/items', ['product_id' => $product->id, 'variant_id' => $variant->id])->assertSuccessful();

        $line = collect($this->getJson('/api/v1/cart')->assertOk()->json('data.items'))
            ->firstWhere('variant.id', $variant->id);

        return (float) $line['unit_price'];
    }

    // Places the order of everything in the cart and returns the unit price of that variant's line
    private function orderedUnitPrice(User $customer, ProductVariant $variant): float
    {
        Sanctum::actingAs($customer);
        $order = $this->postJson('/api/v1/checkout', $this->withExpectedTotal($customer, [
            'address_id' => $this->makeAddress($customer)->id,
            'payment_method' => 'cod',
            'idempotency_key' => Str::random(24),
        ]))->assertCreated();

        return (float) collect($order->json('data.items'))->firstWhere('variant_id', $variant->id)['unit_price'];
    }

    public function test_a_variant_without_its_own_price_follows_the_product_price_and_sale_price(): void
    {
        $product = $this->product();
        $medium = $this->variant($product, 'M');

        $this->getJson("/api/v1/products/{$product->slug}")
            ->assertOk()
            ->assertJsonPath('data.variants.0.price', 20)
            ->assertJsonPath('data.variants.0.sale_price', 15)
            ->assertJsonPath('data.variants.0.current_price', 15)
            ->assertJsonPath('data.variants.0.on_sale', true);

        // The cart and the order charge the same $15
        $customer = $this->makeCustomer();
        $this->assertEquals(15, $this->cartUnitPrice($customer, $product, $medium));
        $this->assertEquals(15, $this->orderedUnitPrice($customer, $medium));
    }

    public function test_a_variant_with_its_own_price_ignores_the_product_sale_price(): void
    {
        $product = $this->product();
        $large = $this->variant($product, 'L', ['price' => 25]);
        $extraLarge = $this->variant($product, 'XL', ['price' => 30, 'sale_price' => 27]);

        $this->getJson("/api/v1/products/{$product->slug}")
            ->assertOk()
            // Own price, no own sale price: $25, not on sale (the product's $15 does not count)
            ->assertJsonPath('data.variants.0.current_price', 25)
            ->assertJsonPath('data.variants.0.sale_price', null)
            ->assertJsonPath('data.variants.0.on_sale', false)
            // Own price with its own sale price
            ->assertJsonPath('data.variants.1.price', 30)
            ->assertJsonPath('data.variants.1.current_price', 27)
            ->assertJsonPath('data.variants.1.on_sale', true);

        $customer = $this->makeCustomer();
        $this->assertEquals(25, $this->cartUnitPrice($customer, $product, $large));
        $this->assertEquals(27, $this->cartUnitPrice($customer, $product, $extraLarge));
    }

    public function test_the_card_shows_the_cheapest_option_with_its_own_normal_price(): void
    {
        $product = $this->product();
        $this->variant($product, 'M', ['price' => 25]);                       // $25
        $this->variant($product, 'L');                                         // follows the product: $15 (was $20)
        $this->variant($product, 'XL', ['price' => 9, 'is_active' => false]); // switched off: never counts

        $card = collect($this->getJson('/api/v1/products')->assertOk()->json('data'))->firstWhere('id', $product->id);

        // "From $15", crossed-out $20, on sale: exactly the L option
        $this->assertEquals(15, $card['current_price']);
        $this->assertEquals(20, $card['price']);
        $this->assertEquals(15, $card['sale_price']);
        $this->assertTrue($card['on_sale']);

        // The price filter and sort use the same price
        $this->assertContains($product->id, collect($this->getJson('/api/v1/products?max_price=15')->json('data'))->pluck('id'));
        $this->assertNotContains($product->id, collect($this->getJson('/api/v1/products?max_price=14')->json('data'))->pluck('id'));
    }

    public function test_the_card_is_not_on_sale_when_its_cheapest_option_is_not(): void
    {
        // The product sale price exists, but every option has its own (higher) price
        $product = $this->product();
        $this->variant($product, 'M', ['price' => 11]);
        $this->variant($product, 'L', ['price' => 12]);

        $card = $this->getJson("/api/v1/products/{$product->slug}")->assertOk()->json('data');

        $this->assertEquals(11, $card['current_price']);
        $this->assertEquals(11, $card['price']);
        $this->assertNull($card['sale_price']);
        $this->assertFalse($card['on_sale']);
    }

    public function test_a_flash_sale_discounts_each_variant_from_its_own_full_price(): void
    {
        $product = $this->product();
        $medium = $this->variant($product, 'M');                    // full price $20 (sale $15)
        $large = $this->variant($product, 'L', ['price' => 30]);   // full price $30
        $this->liveFlashSale($product, 50);

        $page = $this->getJson("/api/v1/products/{$product->slug}")->assertOk();
        // 50% of $20 = $10 (cheaper than the $15 sale price), 50% of $30 = $15
        $page->assertJsonPath('data.variants.0.current_price', 10)
            ->assertJsonPath('data.variants.1.current_price', 15)
            ->assertJsonPath('data.current_price', 10)
            ->assertJsonPath('data.flash_sale.name', 'Test sale');

        $customer = $this->makeCustomer();
        $this->assertEquals(10, $this->cartUnitPrice($customer, $product, $medium));
        $this->assertEquals(15, $this->cartUnitPrice($customer, $product, $large));
        $this->assertEquals(15, $this->orderedUnitPrice($customer, $large));
    }

    public function test_a_variant_without_its_own_price_cannot_get_its_own_sale_price(): void
    {
        $product = $this->product();
        $medium = $this->variant($product, 'M');
        Sanctum::actingAs($this->makeStaff('product_manager'));

        $this->patchJson("/api/v1/admin/products/{$product->id}/variants/{$medium->id}", ['sale_price' => 12])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('sale_price');

        $this->patchJson("/api/v1/admin/products/{$product->id}/variants/{$medium->id}", ['price' => 18, 'sale_price' => 12])
            ->assertOk()
            ->assertJsonPath('data.current_price', 12);
    }

    public function test_admin_stock_and_low_stock_use_the_active_variants(): void
    {
        // Own stock field 100, but the options decide
        $withOptions = $this->product(['name' => 'Hoodie', 'stock_quantity' => 100]);
        $this->variant($withOptions, 'M', ['stock_quantity' => 40]);
        $this->variant($withOptions, 'L', ['stock_quantity' => 3]);                         // at or under 5: low
        $this->variant($withOptions, 'XL', ['stock_quantity' => 0, 'is_active' => false]); // off: ignored

        // Plenty of stock in every active option, but a low inactive one
        $healthy = $this->product(['name' => 'Cap', 'stock_quantity' => 0]);
        $this->variant($healthy, 'M', ['stock_quantity' => 20]);
        $this->variant($healthy, 'L', ['stock_quantity' => 1, 'is_active' => false]);

        $simpleLow = $this->makeProduct(['name' => 'Mug', 'stock_quantity' => 2, 'low_stock_threshold' => 5]);

        Sanctum::actingAs($this->makeStaff('super_admin'));

        $rows = collect($this->getJson('/api/v1/admin/products?per_page=50')->assertOk()->json('data'))->keyBy('id');
        $this->assertSame(43, $rows[$withOptions->id]['total_stock']);
        $this->assertTrue($rows[$withOptions->id]['is_low_stock']);
        $this->assertSame(20, $rows[$healthy->id]['total_stock']);
        $this->assertFalse($rows[$healthy->id]['is_low_stock']);
        $this->assertSame(2, $rows[$simpleLow->id]['total_stock']);

        // The "Low stock only" filter
        $low = collect($this->getJson('/api/v1/admin/products?low_stock=1&per_page=50')->json('data'))->pluck('id');
        $this->assertEqualsCanonicalizing([$withOptions->id, $simpleLow->id], $low->all());

        // Sorting by stock uses the total
        $sorted = collect($this->getJson('/api/v1/admin/products?sort=stock_asc&per_page=50')->json('data'))->pluck('id');
        $this->assertTrue($sorted->search($simpleLow->id) < $sorted->search($healthy->id));
        $this->assertTrue($sorted->search($healthy->id) < $sorted->search($withOptions->id));

        // The dashboard card: same count as the filter, and the low option by name
        $dashboard = $this->getJson('/api/v1/admin/dashboard')->assertOk();
        $dashboard->assertJsonPath('data.low_stock_count', 2);
        $items = collect($dashboard->json('data.low_stock_items'));
        $this->assertSame(['Mug', 'Hoodie (L)'], $items->pluck('name')->all());
        $this->assertSame([2, 3], $items->pluck('stock_quantity')->all());
        $this->assertSame($withOptions->id, $items[1]['id']);
    }

    public function test_admin_order_items_show_the_chosen_option(): void
    {
        $product = $this->product();
        $medium = $this->variant($product, 'M');

        // Order the M option through the real cart and checkout
        $customer = $this->makeCustomer();
        $this->cartUnitPrice($customer, $product, $medium);
        $this->orderedUnitPrice($customer, $medium);
        $orderId = $customer->orders()->value('id');

        Sanctum::actingAs($this->makeStaff('super_admin'));
        $this->getJson("/api/v1/admin/orders/{$orderId}")
            ->assertOk()
            ->assertJsonPath('data.items.0.variant_options.0.attribute', 'Size')
            ->assertJsonPath('data.items.0.variant_options.0.value', 'M');
    }
}
