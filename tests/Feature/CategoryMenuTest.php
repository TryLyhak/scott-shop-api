<?php

namespace Tests\Feature;

use App\Models\Category;
use App\Models\Product;
use App\Models\ProductVariant;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

// GET /categories also tells the shop menu whether "Best sellers" has something to show
class CategoryMenuTest extends TestCase
{
    public function test_it_says_whether_there_are_best_sellers(): void
    {
        $product = $this->makeProduct();
        $this->getJson('/api/v1/categories')->assertOk()->assertJsonPath('meta.has_best_sellers', false);

        $order = $this->placeOrder($this->makeCustomer(), $product);
        $this->getJson('/api/v1/categories')->assertOk()->assertJsonPath('meta.has_best_sellers', true);

        // A cancelled order is not a sale
        $order->update(['status' => 'cancelled']);
        $this->getJson('/api/v1/categories')->assertOk()->assertJsonPath('meta.has_best_sellers', false);
    }

    /** @return array<string, array{callable(Product): mixed, bool}> what happens to a product that was sold, and the answer */
    public static function soldProducts(): array
    {
        return [
            'still on sale' => [fn (Product $product) => null, true],
            'sold long ago (the home page then looks at all time)' => [fn () => DB::table('orders')->update(['created_at' => now()->subDays(400)]), true],
            'returned' => [fn () => DB::table('orders')->update(['status' => 'returned']), false],
            'sold out' => [fn (Product $product) => $product->update(['stock_quantity' => 0]), false],
            'a draft again' => [fn (Product $product) => $product->update(['status' => 'draft']), false],
            'archived' => [fn (Product $product) => $product->update(['status' => 'archived']), false],
            'in a hidden category' => [fn (Product $product) => $product->category->update(['is_active' => false]), false],
            'in a hidden parent category' => [fn (Product $product) => $product->category->update([
                'parent_id' => Category::create(['name' => 'Old', 'slug' => 'old', 'is_active' => false])->id,
            ]), false],
            'an option in stock' => [fn (Product $product) => self::option($product, 3, true), true],
            'only a sold out option' => [fn (Product $product) => self::option($product, 0, true), false],
            'only a switched off option' => [fn (Product $product) => self::option($product, 3, false), false],
        ];
    }

    private static function option(Product $product, int $stock, bool $active): void
    {
        $product->update(['has_variants' => true, 'stock_quantity' => 0]);
        ProductVariant::create(['product_id' => $product->id, 'sku' => 'OPT-1', 'stock_quantity' => $stock, 'is_active' => $active]);
    }

    #[DataProvider('soldProducts')]
    public function test_the_menu_and_the_home_page_always_agree(callable $change, bool $expected): void
    {
        $product = $this->makeProduct();
        $this->placeOrder($this->makeCustomer(), $product);
        $this->makeProduct(); // never sold: it does not count
        $change($product->fresh());

        $this->getJson('/api/v1/categories')->assertOk()->assertJsonPath('meta.has_best_sellers', $expected);
        // The menu link leads to this section of the home page
        $this->assertSame($expected, $this->getJson('/api/v1/home')->json('data.best_sellers') !== []);
    }

    public function test_the_menu_needs_only_three_queries_however_much_was_sold(): void
    {
        $customer = $this->makeCustomer();
        $product = $this->makeProduct();
        Category::create(['name' => 'Child', 'slug' => 'child', 'parent_id' => $product->category_id]);
        $this->placeOrder($customer, $product);
        $this->assertSame(3, $this->menuQueries()); // categories, their children, "are there best sellers?"

        foreach (range(1, 5) as $i) {
            $this->placeOrder($customer, $this->makeProduct());
        }
        $this->assertSame(3, $this->menuQueries());
    }

    private function menuQueries(): int
    {
        DB::flushQueryLog();
        DB::enableQueryLog();
        $this->getJson('/api/v1/categories')->assertOk()->assertJsonPath('meta.has_best_sellers', true);
        DB::disableQueryLog();

        return count(DB::getQueryLog());
    }

    public function test_the_answer_keeps_its_shape(): void
    {
        $product = $this->makeProduct();
        Category::create(['name' => 'Child', 'slug' => 'child', 'parent_id' => $product->category_id]);
        Category::create(['name' => 'Hidden', 'slug' => 'hidden', 'parent_id' => $product->category_id, 'is_active' => false]);

        $answer = $this->getJson('/api/v1/categories')->assertOk()->json();

        $this->assertSame(['data', 'meta'], array_keys($answer));
        $this->assertSame(['has_best_sellers' => false], $answer['meta']);
        $this->assertSame(['id', 'parent_id', 'name', 'name_km', 'slug', 'description', 'image', 'children'], array_keys($answer['data'][0]));
        $this->assertSame(['child'], array_column($answer['data'][0]['children'], 'slug'));
    }
}
