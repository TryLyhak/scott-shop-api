<?php

namespace Tests\Feature;

use App\Models\Product;
use App\Models\ProductVariant;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

// The catalogue's price filter and price sorting: they use the price a shopper pays
// (a LOWER sale price, or the cheapest active variant), without flash sales.
class CatalogPriceTest extends TestCase
{
    private function variant(Product $product, array $attributes = []): ProductVariant
    {
        static $counter = 0;
        $counter++;

        return ProductVariant::create(array_merge([
            'product_id' => $product->id,
            'sku' => "SKU-{$counter}",
            'price' => null, // null = the product price
            'stock_quantity' => 10,
            'is_active' => true,
        ], $attributes));
    }

    /** The product names in the order the API returned them */
    private function names(TestResponse $response): array
    {
        return array_column($response->assertOk()->json('data'), 'name');
    }

    public function test_a_variant_product_is_filtered_by_its_cheapest_active_variant(): void
    {
        // The main price is $12, but the variants cost $15 and $20
        $shirt = $this->makeProduct(['name' => 'Shirt', 'price' => 12, 'has_variants' => true]);
        $this->variant($shirt, ['price' => 15]);
        $this->variant($shirt, ['price' => 20]);

        $this->assertSame([], $this->names($this->getJson('/api/v1/products?max_price=12')));
        $this->assertSame(['Shirt'], $this->names($this->getJson('/api/v1/products?max_price=15')));
        $this->assertSame(['Shirt'], $this->names($this->getJson('/api/v1/products?min_price=15&max_price=15')));
    }

    public function test_inactive_variants_do_not_count_and_a_variant_sale_price_does(): void
    {
        $shirt = $this->makeProduct(['name' => 'Shirt', 'price' => 30, 'has_variants' => true]);
        $this->variant($shirt, ['price' => 5, 'is_active' => false]); // switched off: ignored
        $this->variant($shirt, ['price' => 25, 'sale_price' => 18]); // on sale: $18
        $this->variant($shirt); // no own price: the product price, $30

        $this->assertSame([], $this->names($this->getJson('/api/v1/products?max_price=17')));
        $this->assertSame(['Shirt'], $this->names($this->getJson('/api/v1/products?max_price=18')));

        // Without any active variant, the product's own price is used
        $shirt->variants()->update(['is_active' => false]);
        $this->assertSame(['Shirt'], $this->names($this->getJson('/api/v1/products?min_price=30&max_price=30')));
    }

    public function test_a_sale_price_counts_only_when_it_is_lower_than_the_price(): void
    {
        $this->makeProduct(['name' => 'Real sale', 'price' => 20, 'sale_price' => 8]);
        // A mistake in the admin: the "sale" price is higher. The shop charges $10, so the filter must too.
        $this->makeProduct(['name' => 'Wrong sale', 'price' => 10, 'sale_price' => 50]);

        $this->assertSame(['Real sale'], $this->names($this->getJson('/api/v1/products?max_price=9')));
        $this->assertSame(['Wrong sale'], $this->names($this->getJson('/api/v1/products?min_price=10&max_price=10')));
        $this->assertSame([], $this->names($this->getJson('/api/v1/products?min_price=40')));
    }

    public function test_price_sorting_uses_the_same_price_in_both_directions(): void
    {
        $this->makeProduct(['name' => 'Mug', 'price' => 9]);
        $this->makeProduct(['name' => 'Lamp', 'price' => 40, 'sale_price' => 14]); // pays $14
        $shirt = $this->makeProduct(['name' => 'Shirt', 'price' => 5, 'has_variants' => true]);
        $this->variant($shirt, ['price' => 25]); // pays from $25, not $5

        $this->assertSame(['Mug', 'Lamp', 'Shirt'], $this->names($this->getJson('/api/v1/products?sort=price_asc')));
        $this->assertSame(['Shirt', 'Lamp', 'Mug'], $this->names($this->getJson('/api/v1/products?sort=price_desc')));
    }
}
