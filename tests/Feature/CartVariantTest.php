<?php

namespace Tests\Feature;

use App\Models\AttributeValue;
use App\Models\ProductAttribute;
use App\Models\ProductVariant;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class CartVariantTest extends TestCase
{
    // A T-shirt (price 20) with two variants:
    //   M: no own price, stock 10     L: price 30, sale price 25, stock 5
    // The product's own stock is 0 on purpose: variant stock is what counts.
    private function makeVariantProduct(): array
    {
        $product = $this->makeProduct(['price' => 20, 'stock_quantity' => 0, 'has_variants' => true]);

        // Reuse the Size option if an earlier call of this helper already made it
        $size = ProductAttribute::firstOrCreate(['slug' => 'size'], ['name' => 'Size']);
        $valueM = AttributeValue::firstOrCreate(['attribute_id' => $size->id, 'value' => 'M']);
        $valueL = AttributeValue::firstOrCreate(['attribute_id' => $size->id, 'value' => 'L']);

        $medium = ProductVariant::create([
            'product_id' => $product->id,
            'sku' => 'TS-M-' . $product->id,
            'price' => null,
            'sale_price' => null,
            'stock_quantity' => 10,
            'is_active' => true,
        ]);
        $medium->values()->attach($valueM->id);

        $large = ProductVariant::create([
            'product_id' => $product->id,
            'sku' => 'TS-L-' . $product->id,
            'price' => 30,
            'sale_price' => 25,
            'stock_quantity' => 5,
            'is_active' => true,
        ]);
        $large->values()->attach($valueL->id);

        return [$product, $medium, $large];
    }

    public function test_a_variant_can_be_added_with_its_own_price_and_options(): void
    {
        [$product,, $large] = $this->makeVariantProduct();
        Sanctum::actingAs($this->makeCustomer());

        $response = $this->postJson('/api/v1/cart/items', [
            'product_id' => $product->id,
            'variant_id' => $large->id,
            'quantity'   => 2,
        ])->assertCreated();

        $response->assertJsonPath('data.items.0.variant.sku', 'TS-L-' . $product->id);
        $response->assertJsonPath('data.items.0.variant.options.0.value', 'L');
        // The sale price of the variant (25), not the product price (20)
        $this->assertEquals(25, $response->json('data.items.0.unit_price'));
        $this->assertEquals(50, $response->json('data.items.0.line_total'));
        $this->assertEquals(50, $response->json('data.subtotal'));
    }

    public function test_a_variant_product_needs_a_variant(): void
    {
        [$product] = $this->makeVariantProduct();
        Sanctum::actingAs($this->makeCustomer());

        $this->postJson('/api/v1/cart/items', ['product_id' => $product->id])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['variant_id']);
    }

    public function test_a_simple_product_refuses_a_variant(): void
    {
        [, $medium] = $this->makeVariantProduct();
        $simple = $this->makeProduct();
        Sanctum::actingAs($this->makeCustomer());

        $this->postJson('/api/v1/cart/items', ['product_id' => $simple->id, 'variant_id' => $medium->id])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['variant_id']);
    }

    public function test_a_variant_of_another_product_is_refused(): void
    {
        [, $medium] = $this->makeVariantProduct();
        [$otherProduct] = $this->makeVariantProduct();
        Sanctum::actingAs($this->makeCustomer());

        $this->postJson('/api/v1/cart/items', ['product_id' => $otherProduct->id, 'variant_id' => $medium->id])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['variant_id']);
    }

    public function test_two_variants_make_two_lines_and_the_same_variant_adds_up(): void
    {
        [$product, $medium, $large] = $this->makeVariantProduct();
        Sanctum::actingAs($this->makeCustomer());

        $this->postJson('/api/v1/cart/items', ['product_id' => $product->id, 'variant_id' => $medium->id])->assertCreated();
        $this->postJson('/api/v1/cart/items', ['product_id' => $product->id, 'variant_id' => $large->id])->assertCreated();

        // The same variant again: the quantity goes up, no new line
        $this->postJson('/api/v1/cart/items', ['product_id' => $product->id, 'variant_id' => $large->id, 'quantity' => 2])
            ->assertOk()
            ->assertJsonCount(2, 'data.items')
            ->assertJsonPath('data.items_count', 4);
    }

    public function test_the_variant_stock_is_the_limit_not_the_product_stock(): void
    {
        [$product,, $large] = $this->makeVariantProduct();
        Sanctum::actingAs($this->makeCustomer());

        // Product stock is 0, but the variant has 5, so 5 is fine
        $this->postJson('/api/v1/cart/items', ['product_id' => $product->id, 'variant_id' => $large->id, 'quantity' => 5])
            ->assertCreated();

        // 5 more would be 10 in total, and the variant has only 5
        $this->postJson('/api/v1/cart/items', ['product_id' => $product->id, 'variant_id' => $large->id])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['quantity']);
    }

    public function test_a_variant_without_stock_cannot_be_added(): void
    {
        [$product, $medium] = $this->makeVariantProduct();
        $medium->update(['stock_quantity' => 0]);
        Sanctum::actingAs($this->makeCustomer());

        $this->postJson('/api/v1/cart/items', ['product_id' => $product->id, 'variant_id' => $medium->id])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['product_id']);
    }

    public function test_an_inactive_variant_cannot_be_added(): void
    {
        [$product, $medium] = $this->makeVariantProduct();
        $medium->update(['is_active' => false]);
        Sanctum::actingAs($this->makeCustomer());

        $this->postJson('/api/v1/cart/items', ['product_id' => $product->id, 'variant_id' => $medium->id])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['variant_id']);
    }

    public function test_changing_the_quantity_respects_the_variant_stock(): void
    {
        [$product,, $large] = $this->makeVariantProduct();
        Sanctum::actingAs($this->makeCustomer());

        $itemId = $this->postJson('/api/v1/cart/items', ['product_id' => $product->id, 'variant_id' => $large->id])
            ->json('data.items.0.id');

        $this->patchJson("/api/v1/cart/items/{$itemId}", ['quantity' => 6])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['quantity']);

        $this->patchJson("/api/v1/cart/items/{$itemId}", ['quantity' => 5])->assertOk();
    }

    // Review finding B2: a double-click on an option used to give a duplicate-key error (500).
    // The first click commits its line right after the second click's first normal read of the cart.
    public function test_a_double_click_on_an_option_makes_one_line_not_an_error(): void
    {
        $race = $this->startRaceTest();
        [$product, $medium] = $this->makeVariantProduct();
        $customer = $this->makeCustomer();
        $cart = $customer->cart()->create();
        Sanctum::actingAs($customer);

        $this->afterOnce('from `carts`', fn () => $race->table('cart_items')->insert([
            'cart_id' => $cart->id,
            'product_id' => $product->id,
            'variant_id' => $medium->id,
            'quantity' => 1,
            'created_at' => now(),
            'updated_at' => now(),
        ]), notPart: 'for update');

        $this->postJson('/api/v1/cart/items', ['product_id' => $product->id, 'variant_id' => $medium->id, 'quantity' => 1])
            ->assertSuccessful();

        $lines = $customer->cart->items()->get();
        $this->assertCount(1, $lines);
        $this->assertSame(2, $lines->first()->quantity);
    }

    public function test_a_browser_cart_with_variants_is_merged(): void
    {
        [$product, $medium, $large] = $this->makeVariantProduct();
        Sanctum::actingAs($this->makeCustomer());

        $response = $this->postJson('/api/v1/cart/merge', [
            'items' => [
                ['product_id' => $product->id, 'variant_id' => $medium->id, 'quantity' => 2],
                // The browser asks for 50, the variant has only 5
                ['product_id' => $product->id, 'variant_id' => $large->id, 'quantity' => 50],
            ],
        ])->assertOk();

        $response->assertJsonPath('merged', 2);
        $response->assertJsonPath('adjusted.0.variant_id', $large->id);
        $response->assertJsonCount(2, 'data.items');
        $this->assertEquals(7, $response->json('data.items_count'));
    }

    public function test_a_browser_line_without_a_variant_is_skipped_for_a_variant_product(): void
    {
        [$product] = $this->makeVariantProduct();
        Sanctum::actingAs($this->makeCustomer());

        $this->postJson('/api/v1/cart/merge', [
            'items' => [['product_id' => $product->id, 'quantity' => 1]],
        ])
            ->assertOk()
            ->assertJsonPath('merged', 0)
            ->assertJsonPath('skipped.0.reason', 'variant_required');
    }

    public function test_deleting_a_variant_removes_its_cart_line(): void
    {
        [$product,, $large] = $this->makeVariantProduct();
        Sanctum::actingAs($this->makeCustomer());

        $this->postJson('/api/v1/cart/items', ['product_id' => $product->id, 'variant_id' => $large->id])->assertCreated();

        $large->delete();

        $this->getJson('/api/v1/cart')->assertOk()->assertJsonCount(0, 'data.items');
    }

    public function test_the_cart_reports_a_variant_whose_stock_dropped(): void
    {
        [$product, $medium] = $this->makeVariantProduct();
        Sanctum::actingAs($this->makeCustomer());

        $this->postJson('/api/v1/cart/items', ['product_id' => $product->id, 'variant_id' => $medium->id, 'quantity' => 4])
            ->assertCreated();

        // Someone else buys most of the stock
        $medium->update(['stock_quantity' => 2]);

        $this->getJson('/api/v1/cart')
            ->assertOk()
            ->assertJsonPath('data.has_issues', true)
            ->assertJsonPath('data.items.0.issue', 'insufficient_stock')
            ->assertJsonPath('data.items.0.available_quantity', 2);
    }
}
