<?php

namespace Tests\Feature;

use App\Models\AttributeValue;
use App\Models\Product;
use App\Models\ProductAttribute;
use App\Models\User;
use App\Models\Wishlist;
use App\Services\CartService;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

// P2: the number of database queries of a list page stays the same when the list grows
// (no "N+1": one extra query for every row).
class QueryCountTest extends TestCase
{
    private AttributeValue $medium;

    protected function setUp(): void
    {
        parent::setUp();

        $size = ProductAttribute::create(['name' => 'Size', 'slug' => 'size-count']);
        $this->medium = $size->values()->create(['value' => 'M']);
    }

    // Half of the products have options (they need their variants), half do not
    private function product(int $number): Product
    {
        if ($number % 2 === 0) {
            return $this->makeProduct(['stock_quantity' => 50]);
        }

        $product = $this->makeProduct(['has_variants' => true, 'stock_quantity' => 0]);
        $variant = $product->variants()->create(['sku' => "QC-{$product->id}", 'stock_quantity' => 50, 'is_active' => true]);
        $variant->values()->attach($this->medium->id);

        return $product;
    }

    // How many queries one GET by this customer makes
    private function queriesFor(User $customer, string $url): int
    {
        // A fresh copy: nothing remembered from setting up the rows
        Sanctum::actingAs($customer->fresh());
        DB::flushQueryLog();
        DB::enableQueryLog();
        $this->getJson($url)->assertOk();
        $count = count(DB::getQueryLog());
        DB::disableQueryLog();

        return $count;
    }

    // The same page with 2 rows and with 6 rows must make the same number of queries
    private function assertFlat(User $customer, string $url, callable $addRow): void
    {
        $addRow(1);
        $addRow(2);
        $small = $this->queriesFor($customer, $url);

        for ($i = 3; $i <= 6; $i++) {
            $addRow($i);
        }
        $large = $this->queriesFor($customer, $url);

        $this->assertSame($small, $large, "{$url}: {$small} queries for 2 rows, {$large} for 6 rows");
    }

    public function test_the_wishlist_makes_the_same_number_of_queries_for_more_products(): void
    {
        $customer = $this->makeCustomer();

        $this->assertFlat($customer, '/api/v1/wishlist', function (int $i) use ($customer) {
            Wishlist::firstOrCreate(['user_id' => $customer->id])->items()->create(['product_id' => $this->product($i)->id]);
        });
    }

    public function test_the_cart_makes_the_same_number_of_queries_for_more_lines(): void
    {
        $customer = $this->makeCustomer();

        $this->assertFlat($customer, '/api/v1/cart', function (int $i) use ($customer) {
            $product = $this->product($i);
            app(CartService::class)->addItem($customer, $product, 1, $product->has_variants ? $product->variants()->value('id') : null);
        });
    }

    public function test_my_orders_make_the_same_number_of_queries_for_more_orders(): void
    {
        $customer = $this->makeCustomer();

        $this->assertFlat($customer, '/api/v1/orders', function (int $i) use ($customer) {
            // Pending online orders: the page checks their payments (can the customer cancel?)
            $this->placeOrder($customer, $this->makeProduct(['stock_quantity' => 5]), 1, ['payment_method' => 'khqr']);
        });
    }
}
