<?php

namespace Tests\Feature;

use App\Models\Category;
use App\Models\StockMovement;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class AdminProductStoreTest extends TestCase
{
    public function test_a_new_product_shows_the_values_the_database_filled_in(): void
    {
        $category = Category::create(['name' => 'Phones', 'slug' => 'phones']);

        Sanctum::actingAs($this->makeStaff('product_manager'));

        // Only the required fields are sent
        $this->postJson('/api/v1/admin/products', [
            'category_id' => $category->id,
            'name' => 'Test Phone',
            'price' => 100,
        ])
            ->assertCreated()
            ->assertJsonPath('data.slug', 'test-phone')
            ->assertJsonPath('data.status', 'draft')
            ->assertJsonPath('data.stock_quantity', 0)
            ->assertJsonPath('data.low_stock_threshold', 5)
            ->assertJsonPath('data.is_featured', false)
            ->assertJsonPath('data.has_variants', false);
    }

    public function test_a_repeated_name_gets_the_next_free_slug_and_a_typed_slug_is_kept(): void
    {
        $category = Category::create(['name' => 'Phones', 'slug' => 'phones']);
        Sanctum::actingAs($this->makeStaff('product_manager'));
        $product = ['category_id' => $category->id, 'name' => 'Test Phone', 'price' => 100];

        $this->postJson('/api/v1/admin/products', $product)->assertCreated()->assertJsonPath('data.slug', 'test-phone');
        $this->postJson('/api/v1/admin/products', $product)->assertCreated()->assertJsonPath('data.slug', 'test-phone-2');
        $this->postJson('/api/v1/admin/products', $product)->assertCreated()->assertJsonPath('data.slug', 'test-phone-3');
        $this->postJson('/api/v1/admin/products', $product + ['slug' => 'my-own-slug'])
            ->assertCreated()->assertJsonPath('data.slug', 'my-own-slug');
    }

    public function test_a_new_product_gets_a_start_stock_row_only_when_it_has_stock(): void
    {
        $category = Category::create(['name' => 'Phones', 'slug' => 'phones']);
        Sanctum::actingAs($this->makeStaff('product_manager'));

        $withStock = $this->postJson('/api/v1/admin/products', [
            'category_id' => $category->id, 'name' => 'With stock', 'price' => 10, 'stock_quantity' => 7,
        ])->assertCreated()->json('data.id');
        $empty = $this->postJson('/api/v1/admin/products', [
            'category_id' => $category->id, 'name' => 'Empty', 'price' => 10,
        ])->assertCreated()->json('data.id');

        $start = StockMovement::where('product_id', $withStock)->sole();
        $this->assertSame('product_created', $start->reason);
        $this->assertSame([0, 7], [$start->quantity_before, $start->quantity_after]);
        $this->assertSame(0, StockMovement::where('product_id', $empty)->count());
    }

    public function test_options_cannot_be_switched_on_when_creating_only_by_editing_afterwards(): void
    {
        $category = Category::create(['name' => 'Phones', 'slug' => 'phones']);
        Sanctum::actingAs($this->makeStaff('product_manager'));

        $this->postJson('/api/v1/admin/products', [
            'category_id' => $category->id, 'name' => 'Shirt', 'price' => 10, 'has_variants' => true,
        ])->assertCreated()->assertJsonPath('data.has_variants', false);
    }
}
