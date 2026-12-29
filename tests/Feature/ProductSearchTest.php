<?php

namespace Tests\Feature;

use App\Models\Category;
use App\Models\Product;
use App\Models\ProductAttribute;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * The shop search: every word the customer types must fit the product, but each word may fit
 * another part of it (name, brand, category, description, or an option such as a colour).
 */
class ProductSearchTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        $electronics = Category::create(['name' => 'Electronics', 'name_km' => 'អេឡិចត្រូនិច', 'slug' => 'electronics', 'is_active' => true]);
        $laptops = Category::create(['name' => 'Laptops', 'name_km' => 'កុំព្យូទ័រយួរដៃ', 'slug' => 'laptops', 'parent_id' => $electronics->id, 'is_active' => true]);
        $clothing = Category::create(['name' => "Men's Clothing", 'slug' => 'mens-clothing', 'is_active' => true]);

        $this->makeProduct(['name' => 'Sovanna Book 14', 'brand' => 'Sovanna Tech', 'category_id' => $laptops->id, 'description' => 'Light enough for school. 50% faster.']);

        $shirt = $this->makeProduct(['name' => 'Linen Shirt', 'brand' => 'Riverline Wear', 'category_id' => $clothing->id, 'has_variants' => true]);
        $colour = ProductAttribute::create(['name' => 'Color', 'slug' => 'color']);
        foreach (['Blue' => true, 'Green' => false] as $value => $active) {
            $variant = $shirt->variants()->create(['sku' => "LS-{$value}", 'stock_quantity' => 5, 'is_active' => $active]);
            $variant->values()->attach($colour->values()->create(['value' => $value]));
        }
    }

    private function namesFor(string $search, string $more = ''): array
    {
        return $this->getJson('/api/v1/products?search='.urlencode($search).$more)->assertOk()->json('data.*.name');
    }

    /** @return array<string, array{string, list<string>}> */
    public static function searches(): array
    {
        return [
            'its category' => ['laptop', ['Sovanna Book 14']],
            'its parent category' => ['electronics', ['Sovanna Book 14']],
            'its category in Khmer' => ['កុំព្យូទ័រ', ['Sovanna Book 14']],
            'its description' => ['school', ['Sovanna Book 14']],
            'words in another order' => ['riverline linen', ['Linen Shirt']],
            'the plural' => ['shirts', ['Linen Shirt']],
            'a colour and a name' => ['blue shirt', ['Linen Shirt']],
            'a colour that is switched off' => ['green shirt', []],
            'one word that fits nothing' => ['linen spaceship', []],
            'a percent sign is plain text' => ['%', ['Sovanna Book 14']],
        ];
    }

    #[DataProvider('searches')]
    public function test_the_search_looks_at(string $search, array $expected): void
    {
        $this->assertSame($expected, $this->namesFor($search));
    }

    public function test_a_name_that_fits_comes_before_a_description_that_fits(): void
    {
        $this->makeProduct(['name' => 'Desk Lamp']);
        $this->makeProduct(['name' => 'Side Table', 'description' => 'Room for a lamp and a book.']); // newer

        $this->assertSame(['Desk Lamp', 'Side Table'], $this->namesFor('lamp'));
        // A sorting the customer chose still wins
        $this->assertSame(['Side Table', 'Desk Lamp'], $this->namesFor('lamp', '&sort=newest'));
    }

    // ---- Plurals (QA review M2) ----

    /** @return array<string, array{string, string}> */
    public static function plurals(): array
    {
        return [
            '-s' => ['shirts', 'Cotton Shirt'],
            '-s with a hyphen' => ['t-shirts', 'Classic T-Shirt'],
            '-s in capitals' => ['T-SHIRTS', 'Classic T-Shirt'],
            '-es after ss' => ['dresses', 'Summer Dress'],
            '-es after ch' => ['watches', 'Steel Watch'],
            '-es after sh' => ['brushes', 'Paint Brush'],
            '-es after x' => ['boxes', 'Lunch Box'],
            '-es with a hyphen' => ['lunch-boxes', 'Kids Lunch-Box'],
            '-ies becomes -y' => ['batteries', 'AA Battery'],
            '-ies becomes -ie' => ['hoodies', 'Warm Hoodie'],
            '-e and s' => ['shoes', 'Running Shoe'],
            'the product itself has the plural' => ['batteries', 'Pack of Batteries'],
            'a word that ends in ss' => ['dress', 'Summer Dress'],
            'the singular, as before' => ['t-shirt', 'Classic T-Shirt'],
        ];
    }

    #[DataProvider('plurals')]
    public function test_a_plural_finds_the_product(string $search, string $name): void
    {
        $this->makeProduct(['name' => $name]);

        $this->assertContains($name, $this->namesFor($search));
        // Together with another word of the name, too
        $this->assertSame([$name], $this->namesFor(explode(' ', $name)[0].' '.$search));
    }

    /** @return array<string, array{string, list<string>}> */
    public static function wordPatterns(): array
    {
        return [
            'dresses (3 letters before ss)' => ['dresses', ['%dress%']],
            'watches' => ['watches', ['%watch%']],
            'brushes (3 letters before sh)' => ['brushes', ['%brush%']],
            'boxes (2 letters before x)' => ['boxes', ['%box%']],
            'batteries' => ['batteries', ['%batterie%', '%battery%']],
            't-shirts' => ['t-shirts', ['%t-shirt%']],
            'dress stays' => ['dress', ['%dress%']],
            'axes is axe (1 letter before x)' => ['axes', ['%axe%']],
        ];
    }

    #[DataProvider('wordPatterns')]
    public function test_a_plural_becomes_exactly_this_singular(string $word, array $patterns): void
    {
        $this->assertSame([$patterns], Product::searchPatterns($word));
    }

    /** @return array<string, array{string, string}> */
    public static function unrelated(): array
    {
        return [
            'cases is not "cas"' => ['cases', 'Casual Hat'],
            'ties is not "ty"' => ['ties', 'Party Plate'],
            'axes is not "ax"' => ['axes', 'Max Speaker'],
            'dress is not "dres"' => ['dress', 'Dresden Vase'],
            'a hyphen is not "any text"' => ['t-shirts', 'Tall Shirt'],
        ];
    }

    #[DataProvider('unrelated')]
    public function test_a_plural_does_not_find_unrelated_products(string $search, string $name): void
    {
        $this->makeProduct(['name' => $name]);

        $this->assertNotContains($name, $this->namesFor($search));
    }

    public function test_a_plural_that_fits_the_name_still_comes_first(): void
    {
        $this->makeProduct(['name' => 'AA Battery']);
        $this->makeProduct(['name' => 'Desk Lamp', 'description' => 'Works on batteries.']); // newer

        $this->assertSame(['AA Battery', 'Desk Lamp'], $this->namesFor('batteries'));
    }

    public function test_special_characters_are_only_text(): void
    {
        foreach (["' OR 1=1 -- ", "dresses'); DROP TABLE products;--", '_-boxes', '%ies', '\\\\-ies'] as $search) {
            $this->assertSame([], $this->namesFor($search), $search);
        }
        $this->assertSame(2, Product::count());
    }

    public function test_a_plural_never_finds_a_hidden_product(): void
    {
        $this->makeProduct(['name' => 'AA Battery', 'status' => 'draft']);
        $hidden = Category::create(['name' => 'Old', 'slug' => 'old', 'is_active' => false]);
        $this->makeProduct(['name' => 'Car Battery', 'category_id' => $hidden->id]);

        $this->assertSame([], $this->namesFor('batteries'));
    }

    public function test_a_hidden_product_is_never_found(): void
    {
        Product::where('name', 'Sovanna Book 14')->update(['status' => 'draft']);

        $this->assertSame([], $this->namesFor('laptop'));
    }

    // ---- The limit on searching (QA review L10) ----

    public function test_searching_is_limited_to_120_a_minute_and_nothing_else_is(): void
    {
        for ($i = 1; $i <= 120; $i++) {
            $this->getJson('/api/v1/products?search=linen')->assertOk();
        }
        $this->getJson('/api/v1/products?search=linen')->assertTooManyRequests()->assertHeader('Retry-After');

        // Looking around still works: the list without a search, a product, the home page, the menu
        foreach (['products', 'products?search=', 'products?category=laptops', 'products/'.Product::first()->slug, 'home', 'categories', 'brands'] as $url) {
            $this->getJson("/api/v1/{$url}")->assertOk();
        }

        // Another visitor (another IP address) can search
        $this->withServerVariables(['REMOTE_ADDR' => '10.0.0.2'])->getJson('/api/v1/products?search=linen')->assertOk();
        $this->withServerVariables(['REMOTE_ADDR' => '127.0.0.1']);

        // After a minute it works again
        $this->travel(61)->seconds();
        $this->getJson('/api/v1/products?search=linen')->assertOk();
    }

    public function test_only_looking_around_never_uses_up_the_search_limit(): void
    {
        for ($i = 1; $i <= 130; $i++) {
            $this->getJson('/api/v1/products?per_page=1')->assertOk();
        }
        $this->getJson('/api/v1/products?search=linen')->assertOk();
    }
}
