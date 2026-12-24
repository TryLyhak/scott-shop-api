<?php

namespace Tests\Feature;

use App\Models\Category;
use App\Models\Product;
use App\Models\ProductVariant;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * Part 18: the brand and "in stock" filters on GET /api/v1/products,
 * and the public brands list GET /api/v1/brands.
 */
class ProductBrandFilterTest extends TestCase
{
    // A product option (variant); active with stock unless the test says otherwise
    private function variant(Product $product, array $attributes = []): ProductVariant
    {
        static $counter = 0;
        $counter++;

        return ProductVariant::create(array_merge([
            'product_id' => $product->id,
            'sku' => "BRAND-SKU-{$counter}",
            'price' => null,
            'stock_quantity' => 10,
            'is_active' => true,
        ], $attributes));
    }

    /**
     * The slugs of the products in a list response.
     *
     * @return array<int, string>
     */
    private function slugs(string $url): array
    {
        return collect($this->getJson($url)->assertOk()->json('data'))->pluck('slug')->sort()->values()->all();
    }

    public function test_one_brand_filters_the_list(): void
    {
        $nova = $this->makeProduct(['brand' => 'Nova', 'slug' => 'nova-phone']);
        $this->makeProduct(['brand' => 'Lite', 'slug' => 'lite-phone']);
        $this->makeProduct(['brand' => null, 'slug' => 'no-brand']);

        $this->assertSame([$nova->slug], $this->slugs('/api/v1/products?brand[]=Nova'));
    }

    public function test_several_brands_filter_the_list(): void
    {
        $this->makeProduct(['brand' => 'Nova', 'slug' => 'nova-phone']);
        $this->makeProduct(['brand' => 'Lite', 'slug' => 'lite-phone']);
        $this->makeProduct(['brand' => 'Bloom', 'slug' => 'bloom-dress']);

        $this->assertSame(['lite-phone', 'nova-phone'], $this->slugs('/api/v1/products?brand[]=Nova&brand[]=Lite'));
    }

    public function test_the_old_single_brand_form_still_works(): void
    {
        $this->makeProduct(['brand' => 'Nova', 'slug' => 'nova-phone']);
        $this->makeProduct(['brand' => 'Lite', 'slug' => 'lite-phone']);

        $this->assertSame(['nova-phone'], $this->slugs('/api/v1/products?brand=Nova'));
    }

    public function test_letter_case_does_not_matter_and_an_empty_brand_means_no_filter(): void
    {
        $this->makeProduct(['brand' => 'Nova', 'slug' => 'nova-phone']);
        $this->makeProduct(['brand' => 'Lite', 'slug' => 'lite-phone']);

        $this->assertSame(['nova-phone'], $this->slugs('/api/v1/products?brand[]=nova'));
        $this->assertCount(2, $this->slugs('/api/v1/products?brand='));
    }

    public function test_in_stock_true_and_false_are_read_like_1_and_0(): void
    {
        $this->makeProduct(['slug' => 'in-stock']);
        $this->makeProduct(['slug' => 'empty', 'stock_quantity' => 0]);

        $this->assertSame(['in-stock'], $this->slugs('/api/v1/products?in_stock=true'));
        $this->assertCount(2, $this->slugs('/api/v1/products?in_stock=false'));
    }

    public function test_in_stock_leaves_out_empty_products_and_products_with_stock_only_on_a_switched_off_option(): void
    {
        $this->makeProduct(['slug' => 'simple-in-stock', 'stock_quantity' => 5]);
        $this->makeProduct(['slug' => 'simple-empty', 'stock_quantity' => 0]);

        $shirt = $this->makeProduct(['slug' => 'shirt-in-stock', 'has_variants' => true, 'stock_quantity' => 0]);
        $this->variant($shirt, ['stock_quantity' => 0]);
        $this->variant($shirt, ['stock_quantity' => 3]);

        // Its only stock is on an option that is switched off: not in stock
        $dress = $this->makeProduct(['slug' => 'dress-hidden-stock', 'has_variants' => true, 'stock_quantity' => 0]);
        $this->variant($dress, ['stock_quantity' => 0]);
        $this->variant($dress, ['stock_quantity' => 8, 'is_active' => false]);

        // A product with options but no options at all: nothing to buy
        $this->makeProduct(['slug' => 'no-options-yet', 'has_variants' => true, 'stock_quantity' => 5]);

        $this->assertSame(['shirt-in-stock', 'simple-in-stock'], $this->slugs('/api/v1/products?in_stock=1'));

        // in_stock=0 (or no in_stock) shows everything
        $this->assertCount(5, $this->slugs('/api/v1/products?in_stock=0'));
        $this->assertCount(5, $this->slugs('/api/v1/products'));
    }

    public function test_brand_in_stock_search_and_category_work_together(): void
    {
        $phones = Category::create(['name' => 'Phones', 'slug' => 'phones']);
        $other = Category::create(['name' => 'Other', 'slug' => 'other']);

        $this->makeProduct(['category_id' => $phones->id, 'brand' => 'Nova', 'name' => 'Nova Max', 'slug' => 'match']);
        $this->makeProduct(['category_id' => $phones->id, 'brand' => 'Nova', 'name' => 'Nova Max Empty', 'slug' => 'empty', 'stock_quantity' => 0]);
        $this->makeProduct(['category_id' => $phones->id, 'brand' => 'Nova', 'name' => 'Nova Mini', 'slug' => 'wrong-search']);
        $this->makeProduct(['category_id' => $other->id, 'brand' => 'Nova', 'name' => 'Nova Max Case', 'slug' => 'wrong-category']);
        $this->makeProduct(['category_id' => $phones->id, 'brand' => 'Lite', 'name' => 'Lite Max', 'slug' => 'wrong-brand']);

        $this->assertSame(['match'], $this->slugs('/api/v1/products?brand[]=Nova&in_stock=1&search=Max&category=phones'));
    }

    public function test_the_total_and_pages_count_only_the_filtered_products(): void
    {
        for ($i = 0; $i < 5; $i++) {
            $this->makeProduct(['brand' => 'Nova']);
        }
        $this->makeProduct(['brand' => 'Nova', 'stock_quantity' => 0]);
        for ($i = 0; $i < 4; $i++) {
            $this->makeProduct(['brand' => 'Lite']);
        }

        $this->getJson('/api/v1/products?brand[]=Nova&in_stock=1&per_page=2&page=3')
            ->assertOk()
            ->assertJsonPath('meta.total', 5)
            ->assertJsonPath('meta.last_page', 3)
            ->assertJsonPath('meta.current_page', 3)
            ->assertJsonCount(1, 'data');
    }

    public function test_bad_filters_are_refused_with_422(): void
    {
        $tooMany = collect(range(1, 21))->map(fn (int $i) => 'brand[]=B'.$i)->implode('&');

        $this->getJson('/api/v1/products?'.$tooMany)->assertStatus(422)->assertJsonValidationErrors('brand');
        $this->getJson('/api/v1/products?brand[]=Nova&brand[]=Nova')->assertStatus(422)->assertJsonValidationErrors('brand.1');
        $this->getJson('/api/v1/products?brand[]=Nova&brand[]=nova')->assertStatus(422)->assertJsonValidationErrors('brand.1');
        $this->getJson('/api/v1/products?brand[]=')->assertStatus(422)->assertJsonValidationErrors('brand.0');
        $this->getJson('/api/v1/products?brand[]='.str_repeat('a', 256))->assertStatus(422)->assertJsonValidationErrors('brand.0');
        $this->getJson('/api/v1/products?brand[x][]=Nova')->assertStatus(422)->assertJsonValidationErrors('brand.x');
        $this->getJson('/api/v1/products?in_stock=yes')->assertStatus(422)->assertJsonValidationErrors('in_stock');

        // 20 different brands is the most, and fine
        $twenty = collect(range(1, 20))->map(fn (int $i) => 'brand[]=B'.$i)->implode('&');
        $this->getJson('/api/v1/products?'.$twenty)->assertOk();
    }

    public function test_the_brand_filter_never_shows_hidden_products(): void
    {
        $hiddenParent = Category::create(['name' => 'Off parent', 'slug' => 'off-parent', 'is_active' => false]);
        $child = Category::create(['name' => 'Child', 'slug' => 'child', 'parent_id' => $hiddenParent->id]);
        $hiddenCategory = Category::create(['name' => 'Off', 'slug' => 'off', 'is_active' => false]);

        $this->makeProduct(['brand' => 'Nova', 'slug' => 'visible']);
        $this->makeProduct(['brand' => 'Nova', 'slug' => 'draft', 'status' => 'draft']);
        $this->makeProduct(['brand' => 'Nova', 'slug' => 'in-hidden-category', 'category_id' => $hiddenCategory->id]);
        $this->makeProduct(['brand' => 'Nova', 'slug' => 'parent-hidden', 'category_id' => $child->id]);

        $this->assertSame(['visible'], $this->slugs('/api/v1/products?brand[]=Nova&in_stock=1'));
    }

    public function test_brands_lists_shop_brands_with_counts_sorted_by_name(): void
    {
        $this->makeProduct(['brand' => 'Nova']);
        $this->makeProduct(['brand' => 'Nova', 'stock_quantity' => 0]); // out of stock still counts
        $this->makeProduct(['brand' => 'Bloom']);
        $this->makeProduct(['brand' => null]);
        $this->makeProduct(['brand' => '']);

        $this->getJson('/api/v1/brands')
            ->assertOk()
            ->assertExactJson(['data' => [
                ['name' => 'Bloom', 'count' => 1],
                ['name' => 'Nova', 'count' => 2],
            ]]);
    }

    public function test_brands_never_lists_inactive_products_or_hidden_categories(): void
    {
        $hiddenParent = Category::create(['name' => 'Off parent', 'slug' => 'off-parent', 'is_active' => false]);
        $child = Category::create(['name' => 'Child', 'slug' => 'child', 'parent_id' => $hiddenParent->id]);
        $hiddenCategory = Category::create(['name' => 'Off', 'slug' => 'off', 'is_active' => false]);

        $this->makeProduct(['brand' => 'Nova']);
        $this->makeProduct(['brand' => 'Nova', 'status' => 'draft']);
        $this->makeProduct(['brand' => 'Secret', 'status' => 'draft']);
        $this->makeProduct(['brand' => 'Hidden', 'category_id' => $hiddenCategory->id]);
        $this->makeProduct(['brand' => 'Orphan', 'category_id' => $child->id]);

        $this->getJson('/api/v1/brands')
            ->assertOk()
            ->assertExactJson(['data' => [['name' => 'Nova', 'count' => 1]]]);
    }

    public function test_brands_is_one_query(): void
    {
        $this->makeProduct(['brand' => 'Nova']);
        $this->makeProduct(['brand' => 'Lite']);

        DB::enableQueryLog();
        $this->getJson('/api/v1/brands')->assertOk();

        // Only the queries that read products (middleware may add others one day)
        $productQueries = collect(DB::getQueryLog())->filter(fn (array $entry) => str_contains($entry['query'], 'from `products`'));
        $this->assertCount(1, $productQueries);
    }

    public function test_the_number_of_queries_does_not_grow_with_the_number_of_products(): void
    {
        $countQueries = function (): int {
            DB::flushQueryLog();
            DB::enableQueryLog();
            $this->getJson('/api/v1/products?brand[]=Nova&brand[]=Lite&in_stock=1&per_page=50')->assertOk();
            DB::disableQueryLog();

            return count(DB::getQueryLog());
        };

        $addProducts = function (int $how_many): void {
            for ($i = 0; $i < $how_many; $i++) {
                $shirt = $this->makeProduct(['brand' => $i % 2 ? 'Nova' : 'Lite', 'has_variants' => true]);
                $this->variant($shirt);
            }
        };

        $addProducts(3);
        $withThree = $countQueries();
        $addProducts(9);
        $withTwelve = $countQueries();

        $this->assertSame($withThree, $withTwelve);
    }
}
