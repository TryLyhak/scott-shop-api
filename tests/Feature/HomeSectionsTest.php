<?php

namespace Tests\Feature;

use App\Models\Category;
use App\Models\Product;
use App\Models\ProductVariant;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

// GET /home and GET /products/lookup, and the best-sellers ranking they share with the dashboard
class HomeSectionsTest extends TestCase
{
    // Sells $units of a product in one order placed $daysAgo days ago
    private function sell(Product $product, int $units, int $daysAgo = 1, string $status = 'pending'): void
    {
        $order = $this->placeOrder($this->makeCustomer(), $product, $units);
        DB::table('orders')->where('id', $order->id)->update(['created_at' => now()->subDays($daysAgo), 'status' => $status]);
    }

    // A product with options whose only option is active or not, with stock or not
    private function productWithOption(bool $active, int $stock, array $attributes = []): Product
    {
        $product = $this->makeProduct(['has_variants' => true, 'stock_quantity' => 0] + $attributes);
        ProductVariant::create(['product_id' => $product->id, 'sku' => 'OPT-'.$product->id, 'stock_quantity' => $stock, 'is_active' => $active]);

        return $product;
    }

    private function home(): array
    {
        return $this->getJson('/api/v1/home')->assertOk()->json('data');
    }

    private function ids(array $products): array
    {
        return array_column($products, 'id');
    }

    public function test_featured_shows_only_active_featured_products_that_can_be_bought(): void
    {
        $shown = $this->makeProduct(['is_featured' => true]);
        $withOption = $this->productWithOption(true, 3, ['is_featured' => true]);
        $this->makeProduct(['is_featured' => true, 'status' => 'draft']);
        $this->makeProduct(['is_featured' => true, 'status' => 'archived']);
        $this->makeProduct(['is_featured' => true, 'stock_quantity' => 0]);
        $this->productWithOption(false, 5, ['is_featured' => true]); // stock only in a switched-off option
        $this->productWithOption(true, 0, ['is_featured' => true]);
        $this->makeProduct(); // not featured

        $featured = $this->home()['featured'];

        $this->assertEqualsCanonicalizing([$shown->id, $withOption->id], $this->ids($featured));
        // The price comes from the server, like everywhere else
        $this->assertEquals(10, collect($featured)->firstWhere('id', $shown->id)['current_price']);
    }

    public function test_new_arrivals_are_the_8_newest_products_in_stock(): void
    {
        $products = collect(range(1, 10))->map(function (int $i) {
            $product = $this->makeProduct();
            DB::table('products')->where('id', $product->id)->update(['created_at' => now()->subDays(20 - $i)]);

            return $product;
        });
        $soldOut = $this->makeProduct(['stock_quantity' => 0]); // the newest, but cannot be bought

        $newArrivals = $this->home()['new_arrivals'];

        $this->assertCount(8, $newArrivals);
        $this->assertSame($products->reverse()->take(8)->pluck('id')->values()->all(), $this->ids($newArrivals));
        $this->assertNotContains($soldOut->id, $this->ids($newArrivals));
    }

    public function test_best_sellers_count_units_of_the_last_90_days(): void
    {
        [$a, $b, $c, $d, $old] = collect(range(1, 5))->map(fn () => $this->makeProduct())->all();
        $this->sell($a, 1);
        $this->sell($b, 3);
        $this->sell($c, 2);
        $this->sell($d, 1);
        $this->sell($d, 1, 30); // two orders add up: 2 units
        $this->sell($old, 9, 100); // older than 90 days
        $this->sell($a, 5, 2, 'cancelled'); // cancelled and returned orders are not sales
        $this->sell($a, 5, 2, 'returned');

        // 4 products sold in the last 90 days: the old big seller is not used
        $this->assertSame([$b->id, $c->id, $d->id, $a->id], $this->ids($this->home()['best_sellers']));
    }

    public function test_best_sellers_use_all_time_when_fewer_than_4_products_sold_in_90_days(): void
    {
        [$recent, $old, $older] = collect(range(1, 3))->map(fn () => $this->makeProduct())->all();
        $this->sell($recent, 1);
        $this->sell($old, 4, 120);
        $this->sell($older, 2, 400);

        $this->assertSame([$old->id, $older->id, $recent->id], $this->ids($this->home()['best_sellers']));
    }

    public function test_best_sellers_skip_hidden_and_sold_out_products_but_the_dashboard_counts_them(): void
    {
        $products = collect(range(1, 5))->map(fn () => $this->makeProduct());
        foreach ($products as $i => $product) {
            $this->sell($product, 5 - $i); // the first one sells the most
        }
        $products[0]->update(['status' => 'archived']);
        $products[1]->update(['stock_quantity' => 0]);

        // 3 products still on sale is fewer than 4, so the shop looks at all time: the same 3
        $this->assertSame($products->slice(2)->pluck('id')->values()->all(), $this->ids($this->home()['best_sellers']));

        // Staff see every product on the dashboard, the hidden ones included
        Sanctum::actingAs($this->makeStaff('store_manager'));
        $dashboard = $this->getJson('/api/v1/admin/dashboard')->assertOk()->json('data.best_sellers');
        $this->assertSame($products->pluck('id')->all(), array_column($dashboard, 'product_id'));
        $this->assertSame(5, $dashboard[0]['units']);
        $this->assertEquals(50, $dashboard[0]['revenue']);
    }

    public function test_categories_count_active_products_with_their_sub_categories_and_hide_empty_ones(): void
    {
        $phones = Category::create(['name' => 'Phones', 'slug' => 'phones', 'sort_order' => 1]);
        $cases = Category::create(['name' => 'Cases', 'slug' => 'cases', 'parent_id' => $phones->id]);
        $hiddenChild = Category::create(['name' => 'Old', 'slug' => 'old', 'parent_id' => $phones->id, 'is_active' => false]);
        $empty = Category::create(['name' => 'Empty', 'slug' => 'empty']);
        $off = Category::create(['name' => 'Off', 'slug' => 'off', 'is_active' => false]);

        $this->makeProduct(['category_id' => $phones->id]);
        $this->makeProduct(['category_id' => $cases->id]);
        $this->makeProduct(['category_id' => $cases->id, 'stock_quantity' => 0]); // sold out still counts: the list shows it
        $this->makeProduct(['category_id' => $cases->id, 'status' => 'draft']);
        $this->makeProduct(['category_id' => $hiddenChild->id]);
        $this->makeProduct(['category_id' => $empty->id, 'status' => 'draft']);
        $this->makeProduct(['category_id' => $off->id]);

        $categories = collect($this->home()['categories'])->keyBy('slug');

        $this->assertSame(3, $categories['phones']['product_count']);
        $this->assertFalse($categories->has('cases')); // sub-categories are counted in their parent
        $this->assertFalse($categories->has('empty'));
        $this->assertFalse($categories->has('off'));
        $this->assertSame(['id', 'name', 'name_km', 'slug', 'product_count'], array_keys($categories['phones']));
    }

    public function test_the_home_page_works_with_an_empty_shop(): void
    {
        $this->assertSame(['banners' => [], 'featured' => [], 'new_arrivals' => [], 'best_sellers' => [], 'categories' => []], $this->home());
    }

    public function test_lookup_returns_active_products_in_the_order_asked_and_lists_the_missing_ids(): void
    {
        $first = $this->makeProduct();
        $soldOut = $this->makeProduct(['stock_quantity' => 0]);
        $draft = $this->makeProduct(['status' => 'draft']);

        $response = $this->getJson("/api/v1/products/lookup?ids={$soldOut->id},999999,{$draft->id},{$first->id}")->assertOk();

        // Out of stock is still shown (the card has the label); hidden and unknown ids are "missing"
        $this->assertSame([$soldOut->id, $first->id], array_column($response->json('data'), 'id'));
        $this->assertSame('out_of_stock', $response->json('data.0.stock_status'));
        $this->assertSame([999999, $draft->id], $response->json('missing'));
    }

    public function test_lookup_checks_the_ids(): void
    {
        $tooMany = implode(',', range(1, 21));

        $this->getJson('/api/v1/products/lookup')->assertUnprocessable()->assertJsonValidationErrors('ids');
        $this->getJson('/api/v1/products/lookup?ids=')->assertUnprocessable();
        $this->getJson('/api/v1/products/lookup?ids=1,abc')->assertUnprocessable()->assertJsonValidationErrors('ids.1');
        $this->getJson('/api/v1/products/lookup?ids=1,1')->assertUnprocessable();
        $this->getJson('/api/v1/products/lookup?ids=0')->assertUnprocessable();
        $this->getJson("/api/v1/products/lookup?ids={$tooMany}")->assertUnprocessable();
        $this->getJson('/api/v1/products/lookup?ids[]=1&ids[]=2')->assertOk(); // the array form works too
    }

    public function test_a_product_called_lookup_is_still_found_by_its_slug(): void
    {
        $product = $this->makeProduct(['slug' => 'lookup-lamp']);

        $this->getJson('/api/v1/products/lookup-lamp')->assertOk()->assertJsonPath('data.id', $product->id);
    }
}
