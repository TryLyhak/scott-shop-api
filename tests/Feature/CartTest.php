<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Database\Connection;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class CartTest extends TestCase
{
    // Review finding B2 (double-click): the FIRST click commits its cart line right after the
    // SECOND click's first normal read of the cart. Returns the customer, already signed in.
    private function firstClickLandsDuringSecondClick(Connection $race, int $productId, int $quantity, ?int $variantId = null): User
    {
        $customer = $this->makeCustomer();
        $cart = $customer->cart()->create();
        Sanctum::actingAs($customer);

        $this->afterOnce('from `carts`', fn () => $race->table('cart_items')->insert([
            'cart_id' => $cart->id,
            'product_id' => $productId,
            'variant_id' => $variantId,
            'quantity' => $quantity,
            'created_at' => now(),
            'updated_at' => now(),
        ]), notPart: 'for update');

        return $customer;
    }

    // B2, query order: in both "add" and "merge" the cart lock is the first query of the transaction
    public function test_adding_and_merging_lock_the_cart_before_anything_else(): void
    {
        $product = $this->makeProduct(['stock_quantity' => 50]);
        $customer = $this->makeCustomer();
        Sanctum::actingAs($customer);

        $adding = $this->queriesInsideTransaction(
            fn () => $this->postJson('/api/v1/cart/items', ['product_id' => $product->id])->assertCreated()
        );
        $this->assertStringContainsString('from `carts`', $adding[0]);
        $this->assertStringContainsString('for update', $adding[0]);

        $merging = $this->queriesInsideTransaction(
            fn () => $this->postJson('/api/v1/cart/merge', ['items' => [['product_id' => $product->id, 'quantity' => 1]]])->assertOk()
        );
        $this->assertStringContainsString('from `carts`', $merging[0]);
        $this->assertStringContainsString('for update', $merging[0]);
    }

    public function test_a_double_click_on_add_to_cart_makes_one_line_not_two(): void
    {
        $race = $this->startRaceTest();
        $product = $this->makeProduct(['stock_quantity' => 50]);
        $customer = $this->firstClickLandsDuringSecondClick($race, $product->id, 1);

        $this->postJson('/api/v1/cart/items', ['product_id' => $product->id, 'quantity' => 1])->assertSuccessful();

        $lines = $customer->cart->items()->get();
        $this->assertCount(1, $lines);
        $this->assertSame(2, $lines->first()->quantity);
    }

    public function test_a_double_click_cannot_get_past_twenty_of_one_product(): void
    {
        $race = $this->startRaceTest();
        $product = $this->makeProduct(['stock_quantity' => 50]);
        $customer = $this->firstClickLandsDuringSecondClick($race, $product->id, 20);

        $this->postJson('/api/v1/cart/items', ['product_id' => $product->id, 'quantity' => 1])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('quantity');

        $this->assertSame(20, (int) $customer->cart->items()->sum('quantity'));
        $this->assertSame(1, $customer->cart->items()->count());
    }

    public function test_merging_a_browser_cart_at_the_same_moment_as_add_to_cart_makes_one_line(): void
    {
        $race = $this->startRaceTest();
        $product = $this->makeProduct(['stock_quantity' => 50]);
        $customer = $this->firstClickLandsDuringSecondClick($race, $product->id, 1);

        $this->postJson('/api/v1/cart/merge', ['items' => [['product_id' => $product->id, 'quantity' => 2]]])->assertOk();

        $lines = $customer->cart->items()->get();
        $this->assertCount(1, $lines);
        $this->assertSame(3, $lines->first()->quantity);
    }

    public function test_a_customer_can_add_a_product_to_the_cart(): void
    {
        $product = $this->makeProduct(['price' => 12]);
        Sanctum::actingAs($this->makeCustomer());

        $response = $this->postJson('/api/v1/cart/items', ['product_id' => $product->id, 'quantity' => 2])
            ->assertCreated();

        $this->assertEquals(2, $response->json('data.items_count'));
        $this->assertEquals(24, $response->json('data.subtotal'));
        $this->assertDatabaseHas('cart_items', ['product_id' => $product->id, 'quantity' => 2]);
    }

    public function test_adding_without_a_quantity_adds_one(): void
    {
        $product = $this->makeProduct();
        Sanctum::actingAs($this->makeCustomer());

        $this->postJson('/api/v1/cart/items', ['product_id' => $product->id])->assertCreated();

        $this->assertDatabaseHas('cart_items', ['product_id' => $product->id, 'quantity' => 1]);
    }

    public function test_adding_the_same_product_again_raises_the_quantity(): void
    {
        $product = $this->makeProduct();
        Sanctum::actingAs($this->makeCustomer());

        $this->postJson('/api/v1/cart/items', ['product_id' => $product->id, 'quantity' => 2])->assertCreated();
        $this->postJson('/api/v1/cart/items', ['product_id' => $product->id, 'quantity' => 3])->assertOk();

        // Still one line, with the quantities added up
        $this->assertDatabaseCount('cart_items', 1);
        $this->assertDatabaseHas('cart_items', ['product_id' => $product->id, 'quantity' => 5]);
    }

    public function test_more_than_the_stock_cannot_be_added(): void
    {
        $product = $this->makeProduct(['stock_quantity' => 3]);
        Sanctum::actingAs($this->makeCustomer());

        $this->postJson('/api/v1/cart/items', ['product_id' => $product->id, 'quantity' => 4])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('quantity');

        $this->assertDatabaseCount('cart_items', 0);
    }

    public function test_what_is_already_in_the_cart_counts_against_the_stock(): void
    {
        $product = $this->makeProduct(['stock_quantity' => 5]);
        Sanctum::actingAs($this->makeCustomer());

        $this->postJson('/api/v1/cart/items', ['product_id' => $product->id, 'quantity' => 3])->assertCreated();

        // 3 + 3 is more than the 5 in stock
        $this->postJson('/api/v1/cart/items', ['product_id' => $product->id, 'quantity' => 3])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('quantity');

        $this->assertDatabaseHas('cart_items', ['product_id' => $product->id, 'quantity' => 3]);
    }

    public function test_products_that_cannot_be_bought_are_refused(): void
    {
        Sanctum::actingAs($this->makeCustomer());

        $draft = $this->makeProduct(['status' => 'draft']);
        $soldOut = $this->makeProduct(['stock_quantity' => 0]);

        $this->postJson('/api/v1/cart/items', ['product_id' => $draft->id])
            ->assertUnprocessable()->assertJsonValidationErrors('product_id');

        $this->postJson('/api/v1/cart/items', ['product_id' => $soldOut->id])
            ->assertUnprocessable()->assertJsonValidationErrors('product_id');

        $this->postJson('/api/v1/cart/items', ['product_id' => 99999])
            ->assertUnprocessable()->assertJsonValidationErrors('product_id');

        $this->assertDatabaseCount('cart_items', 0);
    }

    public function test_at_most_twenty_of_one_product_can_be_in_the_cart(): void
    {
        $product = $this->makeProduct(['stock_quantity' => 100]);
        Sanctum::actingAs($this->makeCustomer());

        // 21 in one go is refused by the validation
        $this->postJson('/api/v1/cart/items', ['product_id' => $product->id, 'quantity' => 21])
            ->assertUnprocessable()->assertJsonValidationErrors('quantity');

        // 20 is fine, and then one more would make 21
        $this->postJson('/api/v1/cart/items', ['product_id' => $product->id, 'quantity' => 20])->assertCreated();
        $this->postJson('/api/v1/cart/items', ['product_id' => $product->id, 'quantity' => 1])
            ->assertUnprocessable()->assertJsonValidationErrors('quantity');

        $this->assertDatabaseHas('cart_items', ['product_id' => $product->id, 'quantity' => 20]);
    }

    public function test_the_server_works_out_the_prices_and_uses_the_sale_price(): void
    {
        $customer = $this->makeCustomer();
        $product = $this->makeProduct(['price' => 20, 'sale_price' => 15]);
        $this->putInCart($customer, $product, 2);

        Sanctum::actingAs($customer);

        $response = $this->getJson('/api/v1/cart')->assertOk();

        $this->assertEquals(15, $response->json('data.items.0.unit_price'));
        $this->assertEquals(30, $response->json('data.items.0.line_total'));
        $this->assertEquals(30, $response->json('data.subtotal'));
        $this->assertFalse($response->json('data.has_issues'));
    }

    public function test_problems_are_flagged_and_left_out_of_the_subtotal(): void
    {
        $customer = $this->makeCustomer();

        $fine = $this->makeProduct(['price' => 10, 'stock_quantity' => 50]);
        $low = $this->makeProduct(['price' => 10, 'stock_quantity' => 5]);
        $soldOut = $this->makeProduct(['price' => 10, 'stock_quantity' => 5]);
        $archived = $this->makeProduct(['price' => 10, 'stock_quantity' => 5]);

        $this->putInCart($customer, $fine, 2);
        $this->putInCart($customer, $low, 5);
        $this->putInCart($customer, $soldOut, 1);
        $this->putInCart($customer, $archived, 1);

        // After the customer filled the cart, things changed in the shop
        $low->update(['stock_quantity' => 2]);
        $soldOut->update(['stock_quantity' => 0]);
        $archived->update(['status' => 'archived']);

        Sanctum::actingAs($customer);

        $response = $this->getJson('/api/v1/cart')->assertOk();
        $lines = collect($response->json('data.items'))->keyBy('product.id');

        $this->assertNull($lines[$fine->id]['issue']);
        $this->assertSame('insufficient_stock', $lines[$low->id]['issue']);
        $this->assertEquals(2, $lines[$low->id]['available_quantity']);
        $this->assertSame('out_of_stock', $lines[$soldOut->id]['issue']);
        $this->assertSame('unavailable', $lines[$archived->id]['issue']);

        // Only the line without a problem counts: 2 x 10
        $this->assertEquals(20, $response->json('data.subtotal'));
        $this->assertTrue($response->json('data.has_issues'));
    }

    public function test_a_new_customer_has_an_empty_cart(): void
    {
        Sanctum::actingAs($this->makeCustomer());

        $response = $this->getJson('/api/v1/cart')
            ->assertOk()
            ->assertJsonPath('data.items', [])
            ->assertJsonPath('data.has_issues', false);

        $this->assertEquals(0, $response->json('data.subtotal'));

        // Looking at the cart creates nothing in the database
        $this->assertDatabaseCount('carts', 0);
    }

    public function test_each_customer_has_a_separate_cart(): void
    {
        $product = $this->makeProduct();
        $first = $this->makeCustomer();
        $second = $this->makeCustomer();

        Sanctum::actingAs($first);
        $this->postJson('/api/v1/cart/items', ['product_id' => $product->id])->assertCreated();

        Sanctum::actingAs($second);
        $this->getJson('/api/v1/cart')->assertOk()->assertJsonPath('data.items', []);
    }

    public function test_a_quantity_can_be_set_and_is_limited(): void
    {
        $customer = $this->makeCustomer();
        $product = $this->makeProduct(['stock_quantity' => 10, 'price' => 5]);
        $this->putInCart($customer, $product, 2);
        $itemId = $customer->cart->items()->value('id');

        Sanctum::actingAs($customer);

        // Setting a quantity replaces the old one
        $response = $this->patchJson("/api/v1/cart/items/{$itemId}", ['quantity' => 6])->assertOk();
        $this->assertEquals(30, $response->json('data.subtotal'));
        $this->assertDatabaseHas('cart_items', ['id' => $itemId, 'quantity' => 6]);

        // More than the stock is refused, and nothing changes
        $this->patchJson("/api/v1/cart/items/{$itemId}", ['quantity' => 11])
            ->assertUnprocessable()->assertJsonValidationErrors('quantity');
        $this->assertDatabaseHas('cart_items', ['id' => $itemId, 'quantity' => 6]);

        // Zero is refused (use the delete route instead)
        $this->patchJson("/api/v1/cart/items/{$itemId}", ['quantity' => 0])->assertUnprocessable();
    }

    public function test_a_customer_cannot_touch_the_cart_of_another_customer(): void
    {
        $owner = $this->makeCustomer();
        $product = $this->makeProduct();
        $this->putInCart($owner, $product, 2);
        $itemId = $owner->cart->items()->value('id');

        Sanctum::actingAs($this->makeCustomer());

        // It looks as if the item does not exist
        $this->patchJson("/api/v1/cart/items/{$itemId}", ['quantity' => 5])->assertNotFound();
        $this->deleteJson("/api/v1/cart/items/{$itemId}")->assertNotFound();

        $this->assertDatabaseHas('cart_items', ['id' => $itemId, 'quantity' => 2]);
    }

    public function test_items_can_be_removed_and_the_cart_can_be_emptied(): void
    {
        $customer = $this->makeCustomer();
        $first = $this->makeProduct();
        $second = $this->makeProduct();
        $this->putInCart($customer, $first, 1);
        $this->putInCart($customer, $second, 1);
        $itemId = $customer->cart->items()->where('product_id', $first->id)->value('id');

        Sanctum::actingAs($customer);

        $this->deleteJson("/api/v1/cart/items/{$itemId}")->assertOk();
        $this->assertDatabaseCount('cart_items', 1);

        $this->deleteJson('/api/v1/cart')->assertOk()->assertJsonPath('data.items', []);
        $this->assertDatabaseCount('cart_items', 0);
    }

    public function test_a_visitors_cart_is_merged_and_the_problems_are_reported(): void
    {
        $plenty = $this->makeProduct(['stock_quantity' => 10]);
        $scarce = $this->makeProduct(['stock_quantity' => 2]);
        $draft = $this->makeProduct(['status' => 'draft']);

        Sanctum::actingAs($this->makeCustomer());

        $response = $this->postJson('/api/v1/cart/merge', ['items' => [
            ['product_id' => $plenty->id, 'quantity' => 4],
            ['product_id' => $plenty->id, 'quantity' => 3],   // the same product twice: combined
            ['product_id' => $scarce->id, 'quantity' => 5],   // more than the stock
            ['product_id' => $draft->id, 'quantity' => 1],    // not for sale
            ['product_id' => 99999, 'quantity' => 1],         // does not exist
        ]])->assertOk();

        $this->assertSame(2, $response->json('merged'));
        $this->assertDatabaseHas('cart_items', ['product_id' => $plenty->id, 'quantity' => 7]);
        $this->assertDatabaseHas('cart_items', ['product_id' => $scarce->id, 'quantity' => 2]);
        $this->assertDatabaseMissing('cart_items', ['product_id' => $draft->id]);

        $response->assertJsonFragment(['product_id' => $scarce->id, 'requested' => 5, 'added' => 2]);
        $response->assertJsonFragment(['product_id' => $draft->id, 'reason' => 'unavailable']);
        $response->assertJsonFragment(['product_id' => 99999, 'reason' => 'not_found']);
    }
}
