<?php

namespace Tests\Feature;

use App\Models\Wishlist;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class WishlistTest extends TestCase
{
    use RefreshDatabase;

    public function test_guests_cannot_use_the_wishlist(): void
    {
        $this->getJson('/api/v1/wishlist')->assertStatus(401);
        $this->postJson('/api/v1/wishlist/1')->assertStatus(401);
    }

    public function test_a_customer_can_save_and_list_a_product(): void
    {
        $product = $this->makeProduct(['status' => 'active']);
        Sanctum::actingAs($this->makeCustomer());

        $this->postJson("/api/v1/wishlist/{$product->id}")->assertStatus(201);

        $this->getJson('/api/v1/wishlist')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $product->id);
    }

    public function test_saving_the_same_product_twice_creates_one_item(): void
    {
        $product = $this->makeProduct(['status' => 'active']);
        Sanctum::actingAs($this->makeCustomer());

        $this->postJson("/api/v1/wishlist/{$product->id}")->assertStatus(201);
        $this->postJson("/api/v1/wishlist/{$product->id}")->assertStatus(200);

        $this->assertDatabaseCount('wishlist_items', 1);
    }

    public function test_an_inactive_product_cannot_be_saved(): void
    {
        $product = $this->makeProduct(['status' => 'archived']);
        Sanctum::actingAs($this->makeCustomer());

        $this->postJson("/api/v1/wishlist/{$product->id}")->assertStatus(404);

        $this->assertDatabaseCount('wishlist_items', 0);
    }

    public function test_an_unknown_product_gives_404(): void
    {
        Sanctum::actingAs($this->makeCustomer());

        $this->postJson('/api/v1/wishlist/999999')->assertStatus(404);
    }

    public function test_a_customer_can_remove_a_product(): void
    {
        $product = $this->makeProduct(['status' => 'active']);
        Sanctum::actingAs($this->makeCustomer());

        $this->postJson("/api/v1/wishlist/{$product->id}");
        $this->deleteJson("/api/v1/wishlist/{$product->id}")->assertOk();

        $this->getJson('/api/v1/wishlist')->assertJsonCount(0, 'data');

        // Removing it again is harmless
        $this->deleteJson("/api/v1/wishlist/{$product->id}")->assertOk();
    }

    public function test_customers_only_see_their_own_wishlist(): void
    {
        $product = $this->makeProduct(['status' => 'active' ]);

        Sanctum::actingAs($this->makeCustomer());
        $this->postJson("/api/v1/wishlist/{$product->id}")->assertStatus(201);

        // A different customer starts with an empty list
        Sanctum::actingAs($this->makeCustomer());
        $this->getJson('/api/v1/wishlist')->assertJsonCount(0, 'data');
        $this->getJson('/api/v1/wishlist/ids')->assertJsonCount(0, 'data');
    }

    public function test_archived_products_are_hidden_from_the_list(): void
    {
        $product = $this->makeProduct(['status' => 'active']);
        Sanctum::actingAs($this->makeCustomer());

        $this->postJson("/api/v1/wishlist/{$product->id}");
        $product->update(['status' => 'archived']);

        $this->getJson('/api/v1/wishlist')->assertJsonCount(0, 'data');
    }

    public function test_the_ids_endpoint_lists_saved_product_numbers(): void
    {
        $first = $this->makeProduct(['status' => 'active', 'sku' => 'WISH-A', 'slug' => 'wish-a']);
        $second = $this->makeProduct(['status' => 'active', 'sku' => 'WISH-B', 'slug' => 'wish-b']);
        Sanctum::actingAs($this->makeCustomer());

        $this->postJson("/api/v1/wishlist/{$first->id}");
        $this->postJson("/api/v1/wishlist/{$second->id}");

        $this->getJson('/api/v1/wishlist/ids')
            ->assertOk()
            ->assertJsonCount(2, 'data')
            ->assertJsonPath('data.0', $first->id)
            ->assertJsonPath('data.1', $second->id);
    }

    public function test_the_wishlist_has_a_size_limit(): void
    {
        $user = $this->makeCustomer();
        Sanctum::actingAs($user);

        // Fill the wishlist with 100 products (unique SKU and slug for each)
        $wishlist = Wishlist::create(['user_id' => $user->id]);

        for ($i = 1; $i <= 100; $i++) {
            $product = $this->makeProduct(['status' => 'active', 'sku' => "LIMIT-{$i}", 'slug' => "limit-{$i}"]);
            $wishlist->items()->create(['product_id' => $product->id]);
        }

        $extra = $this->makeProduct(['status' => 'active', 'sku' => 'LIMIT-EXTRA', 'slug' => 'limit-extra']);

        $this->postJson("/api/v1/wishlist/{$extra->id}")->assertStatus(422);
    }
}
