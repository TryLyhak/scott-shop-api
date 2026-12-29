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

    public function test_a_hidden_product_is_never_found(): void
    {
        Product::where('name', 'Sovanna Book 14')->update(['status' => 'draft']);

        $this->assertSame([], $this->namesFor('laptop'));
    }
}
