<?php

namespace Tests\Feature;

use App\Models\Category;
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
            'name'        => 'Test Phone',
            'price'       => 100,
        ])
            ->assertCreated()
            ->assertJsonPath('data.slug', 'test-phone')
            ->assertJsonPath('data.status', 'draft')
            ->assertJsonPath('data.stock_quantity', 0)
            ->assertJsonPath('data.low_stock_threshold', 5)
            ->assertJsonPath('data.is_featured', false)
            ->assertJsonPath('data.has_variants', false);
    }
}
