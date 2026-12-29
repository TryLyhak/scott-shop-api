<?php

namespace Tests\Feature;

use App\Models\Category;
use App\Models\FlashSale;
use App\Models\Product;
use App\Models\ProductComparison;
use App\Models\RecentlyViewedProduct;
use App\Models\Review;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * THE SHOP RULE: a product shows in the shop only when it, its category and its parent
 * category are all active. Every test runs twice: once with the product's own category
 * switched off, once with only the PARENT switched off (the product's category stays on).
 * Saved rows are never deleted: switching the category on again brings the product back.
 */
class HiddenCategoryTest extends TestCase
{
    private Category $parent;

    private Category $child;

    /** @return array<string, array{string}> */
    public static function hiddenBy(): array
    {
        return [
            'its own category is off' => ['child'],
            'its parent category is off' => ['parent'],
        ];
    }

    protected function setUp(): void
    {
        parent::setUp();

        // Fashion > Shirts, both switched on
        $this->parent = Category::create(['name' => 'Fashion', 'slug' => 'fashion', 'is_active' => true]);
        $this->child = Category::create(['name' => 'Shirts', 'slug' => 'shirts', 'parent_id' => $this->parent->id, 'is_active' => true]);
    }

    // A product in Fashion > Shirts (active and in stock)
    private function shirt(array $attributes = []): Product
    {
        return $this->makeProduct(array_merge(['category_id' => $this->child->id], $attributes));
    }

    private function switchOff(string $which): void
    {
        ($which === 'child' ? $this->child : $this->parent)->update(['is_active' => false]);
    }

    private function switchOn(string $which): void
    {
        ($which === 'child' ? $this->child : $this->parent)->update(['is_active' => true]);
    }

    // ---- Product list, product page, related products ----

    #[DataProvider('hiddenBy')]
    public function test_the_product_list_and_product_page_hide_it(string $which): void
    {
        $shirt = $this->shirt();
        $other = $this->makeProduct(); // in another, active category

        $this->getJson("/api/v1/products/{$shirt->slug}")->assertOk();

        $this->switchOff($which);

        $this->getJson('/api/v1/products')->assertOk()
            ->assertJsonMissing(['slug' => $shirt->slug])
            ->assertJsonFragment(['slug' => $other->slug]);
        $this->getJson('/api/v1/products?search='.urlencode($shirt->name))->assertOk()->assertJsonCount(0, 'data');
        $this->getJson("/api/v1/products/{$shirt->slug}")->assertNotFound();

        $this->switchOn($which);
        $this->getJson("/api/v1/products/{$shirt->slug}")->assertOk();
    }

    // ---- The category menu ----

    #[DataProvider('hiddenBy')]
    public function test_the_category_menu_hides_the_category_and_the_children_of_a_hidden_parent(string $which): void
    {
        $this->switchOff($which);

        $menu = collect($this->getJson('/api/v1/categories')->assertOk()->json('data'));

        if ($which === 'parent') {
            // The parent is gone, and its (still active) child with it
            $this->assertNull($menu->firstWhere('slug', 'fashion'));
            $this->assertStringNotContainsString('shirts', json_encode($menu->all()));
        } else {
            $this->assertSame([], $menu->firstWhere('slug', 'fashion')['children'] ?? []);
        }
    }

    // ---- Home page sections and category counts ----

    #[DataProvider('hiddenBy')]
    public function test_the_home_page_leaves_it_out_of_every_section_and_count(string $which): void
    {
        $shirt = $this->shirt(['is_featured' => true]);
        $this->placeOrder($this->makeCustomer(), $shirt); // so it is a best seller

        $home = $this->getJson('/api/v1/home')->assertOk()->json('data');
        $this->assertContains($shirt->id, array_column($home['featured'], 'id'));
        $this->assertSame(1, collect($home['categories'])->firstWhere('slug', 'fashion')['product_count']);

        $this->switchOff($which);

        $home = $this->getJson('/api/v1/home')->assertOk()->json('data');
        foreach (['featured', 'new_arrivals', 'best_sellers'] as $section) {
            $this->assertNotContains($shirt->id, array_column($home[$section], 'id'), $section);
        }
        // Fashion now holds no product the shop shows, so it leaves the category row
        $this->assertNull(collect($home['categories'])->firstWhere('slug', 'fashion'));
    }

    // ---- Lookup (guest lists) and compare ----

    #[DataProvider('hiddenBy')]
    public function test_lookup_reports_it_missing(string $which): void
    {
        $shirt = $this->shirt();
        $this->switchOff($which);

        $this->getJson("/api/v1/products/lookup?ids={$shirt->id}")
            ->assertOk()
            ->assertJsonCount(0, 'data')
            ->assertJsonPath('missing', [$shirt->id]);
    }

    #[DataProvider('hiddenBy')]
    public function test_compare_hides_it_but_keeps_the_saved_row(string $which): void
    {
        $shirt = $this->shirt();
        $customer = $this->makeCustomer();
        Sanctum::actingAs($customer);
        $this->postJson("/api/v1/compare/{$shirt->id}")->assertOk();

        $this->switchOff($which);

        $this->getJson('/api/v1/compare')->assertOk()->assertJsonPath('data', []);
        $this->getJson("/api/v1/products/compare?ids={$shirt->id}")->assertOk()->assertJsonCount(0, 'data');
        $this->postJson("/api/v1/compare/{$shirt->id}")->assertNotFound();

        // Adding another product does not delete the hidden row
        $this->postJson('/api/v1/compare/'.$this->makeProduct()->id)->assertOk();
        $this->assertDatabaseHas('product_comparisons', ['user_id' => $customer->id, 'product_id' => $shirt->id]);

        $this->switchOn($which);
        $this->assertContains($shirt->id, $this->getJson('/api/v1/compare')->assertOk()->json('data'));
    }

    public function test_compare_shows_at_most_4_when_hidden_rows_come_back(): void
    {
        $shirt = $this->shirt();
        $customer = $this->makeCustomer();
        ProductComparison::create(['user_id' => $customer->id, 'product_id' => $shirt->id]);
        $this->switchOff('child');

        Sanctum::actingAs($customer);
        for ($i = 0; $i < 4; $i++) {
            $this->postJson('/api/v1/compare/'.$this->makeProduct()->id)->assertOk();
        }

        $this->switchOn('child');

        // 5 rows are saved, the list shows the oldest 4 (the compare page asks for at most 4)
        $this->assertSame(5, ProductComparison::where('user_id', $customer->id)->count());
        $this->assertCount(4, $this->getJson('/api/v1/compare')->assertOk()->json('data'));
    }

    // ---- Recently viewed ----

    #[DataProvider('hiddenBy')]
    public function test_recently_viewed_hides_it_but_keeps_the_saved_row(string $which): void
    {
        $shirt = $this->shirt();
        $customer = $this->makeCustomer();
        Sanctum::actingAs($customer);
        $this->postJson("/api/v1/recently-viewed/{$shirt->id}")->assertNoContent();

        $this->switchOff($which);

        $this->getJson('/api/v1/recently-viewed')->assertOk()->assertJsonCount(0, 'data');
        $this->postJson("/api/v1/recently-viewed/{$shirt->id}")->assertNotFound();
        $this->assertSame(1, RecentlyViewedProduct::where('user_id', $customer->id)->count());

        $this->switchOn($which);
        $this->getJson('/api/v1/recently-viewed')->assertOk()->assertJsonPath('data.0.id', $shirt->id);
    }

    // ---- Wishlist ----

    #[DataProvider('hiddenBy')]
    public function test_the_wishlist_hides_it_but_keeps_the_saved_row(string $which): void
    {
        $shirt = $this->shirt();
        $customer = $this->makeCustomer();
        Sanctum::actingAs($customer);
        $this->postJson("/api/v1/wishlist/{$shirt->id}")->assertSuccessful();

        $this->switchOff($which);

        $this->getJson('/api/v1/wishlist')->assertOk()->assertJsonCount(0, 'data');
        $this->getJson('/api/v1/wishlist/ids')->assertOk()->assertJsonPath('data', []);
        $this->postJson("/api/v1/wishlist/{$shirt->id}")->assertNotFound();
        $this->assertDatabaseHas('wishlist_items', ['product_id' => $shirt->id]);

        $this->switchOn($which);
        $this->getJson('/api/v1/wishlist')->assertOk()->assertJsonPath('data.0.id', $shirt->id);
    }

    // ---- Reviews ----

    #[DataProvider('hiddenBy')]
    public function test_public_reviews_are_hidden_but_the_customer_still_sees_their_own(string $which): void
    {
        $shirt = $this->shirt();
        $customer = $this->makeCustomer();
        $order = $this->placeOrder($customer, $shirt);
        $order->update(['status' => 'delivered']);
        Review::create(['product_id' => $shirt->id, 'user_id' => $customer->id, 'rating' => 5, 'title' => 'Nice', 'comment' => 'Good shirt', 'status' => 'approved']);

        $this->switchOff($which);

        $this->getJson("/api/v1/products/{$shirt->slug}/reviews")->assertNotFound();

        // On their order page the customer still sees their own review
        Sanctum::actingAs($customer);
        $this->getJson("/api/v1/products/{$shirt->id}/my-review")->assertOk()->assertJsonPath('data.title', 'Nice');
    }

    #[DataProvider('hiddenBy')]
    public function test_a_new_review_of_a_hidden_product_is_refused(string $which): void
    {
        $shirt = $this->shirt();
        $customer = $this->makeCustomer();
        $this->placeOrder($customer, $shirt)->update(['status' => 'delivered']);
        $this->switchOff($which);

        Sanctum::actingAs($customer);
        $this->postJson("/api/v1/products/{$shirt->id}/reviews", ['rating' => 4, 'title' => 'Ok', 'comment' => 'Fine shirt'])
            ->assertNotFound();
    }

    // ---- Flash sales in the shop ----

    #[DataProvider('hiddenBy')]
    public function test_a_running_flash_sale_leaves_it_out(string $which): void
    {
        $shirt = $this->shirt();
        $other = $this->makeProduct();
        $sale = FlashSale::create(['name' => 'Now', 'starts_at' => Carbon::now()->subHour(), 'ends_at' => Carbon::now()->addHour(), 'is_active' => true]);
        foreach ([$shirt, $other] as $product) {
            $sale->items()->create(['product_id' => $product->id, 'discount_type' => 'percent', 'discount_value' => 10]);
        }

        $this->switchOff($which);

        $products = $this->getJson('/api/v1/flash-sales/active')->assertOk()->json('data.0.products');
        $this->assertSame([$other->id], array_column($products, 'id'));
    }

    // ---- Cart and checkout ----

    #[DataProvider('hiddenBy')]
    public function test_the_cart_keeps_the_line_as_unavailable_without_blocking_the_rest(string $which): void
    {
        $shirt = $this->shirt(['price' => 20]);
        $mug = $this->makeProduct(['price' => 5]);
        $customer = $this->makeCustomer();
        $this->putInCart($customer, $shirt, 1);
        $this->putInCart($customer, $mug, 1);

        $this->switchOff($which);
        Sanctum::actingAs($customer);

        $cart = $this->getJson('/api/v1/cart')->assertOk()->json('data');
        $lines = collect($cart['items'])->keyBy(fn (array $line) => $line['product']['id']);

        $this->assertSame('unavailable', $lines[$shirt->id]['issue']);
        $this->assertNull($lines[$mug->id]['issue']);
        $this->assertEquals(5, $cart['subtotal']); // only the line that can be bought
        $this->assertTrue($cart['has_issues']);

        // The rest of the cart still works: the other line can be changed, the hidden one removed
        $this->patchJson("/api/v1/cart/items/{$lines[$mug->id]['id']}", ['quantity' => 2])->assertOk();
        $this->deleteJson("/api/v1/cart/items/{$lines[$shirt->id]['id']}")->assertSuccessful();
        $this->assertEquals(10, $this->getJson('/api/v1/cart')->json('data.subtotal'));
        $this->assertFalse($this->getJson('/api/v1/cart')->json('data.has_issues'));
    }

    #[DataProvider('hiddenBy')]
    public function test_it_cannot_be_added_to_the_cart_or_merged_into_it(string $which): void
    {
        $shirt = $this->shirt();
        $this->switchOff($which);
        Sanctum::actingAs($this->makeCustomer());

        $this->postJson('/api/v1/cart/items', ['product_id' => $shirt->id, 'quantity' => 1])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('product_id');

        $this->postJson('/api/v1/cart/merge', ['items' => [['product_id' => $shirt->id, 'quantity' => 1]]])
            ->assertOk()
            ->assertJsonPath('skipped.0.reason', 'unavailable');
    }

    #[DataProvider('hiddenBy')]
    public function test_checkout_refuses_to_sell_it_with_a_clear_message(string $which): void
    {
        $shirt = $this->shirt(['name' => 'Linen Shirt', 'stock_quantity' => 10]);
        $customer = $this->makeCustomer();
        $address = $this->makeAddress($customer);
        $this->putInCart($customer, $shirt, 1);
        $this->switchOff($which);

        Sanctum::actingAs($customer);
        $this->postJson('/api/v1/checkout', ['address_id' => $address->id, 'payment_method' => 'cod', 'expected_total' => 11.5, 'idempotency_key' => Str::random(24)])
            ->assertUnprocessable()
            ->assertJsonPath('errors.cart.0', 'Linen Shirt is no longer available.');

        $this->assertDatabaseCount('orders', 0);
        $this->assertSame(10, $shirt->fresh()->stock_quantity);
    }

    // ---- Admin pages and past orders are not affected ----

    #[DataProvider('hiddenBy')]
    public function test_staff_still_see_the_product_in_the_admin(string $which): void
    {
        $shirt = $this->shirt();
        $this->switchOff($which);

        Sanctum::actingAs($this->makeStaff('product_manager'));
        $this->getJson('/api/v1/admin/products?search='.urlencode($shirt->name))->assertOk()->assertJsonPath('data.0.id', $shirt->id);
        $this->getJson("/api/v1/admin/products/{$shirt->id}")->assertOk()->assertJsonPath('data.id', $shirt->id);
    }

    #[DataProvider('hiddenBy')]
    public function test_a_past_order_still_shows_the_product(string $which): void
    {
        $shirt = $this->shirt(['name' => 'Linen Shirt']);
        $customer = $this->makeCustomer();
        $order = $this->placeOrder($customer, $shirt);
        $this->switchOff($which);

        Sanctum::actingAs($customer);
        $this->getJson("/api/v1/orders/{$order->id}")->assertOk()
            ->assertJsonPath('data.items.0.product_id', $shirt->id)
            ->assertJsonPath('data.items.0.product_name', 'Linen Shirt');

        Sanctum::actingAs($this->makeStaff('order_staff'));
        $this->getJson("/api/v1/admin/orders/{$order->id}")->assertOk()->assertJsonPath('data.items.0.product_name', 'Linen Shirt');
    }

    // The PHP check (one loaded product) and the query scope (lists) must always agree
    public function test_the_php_rule_and_the_query_rule_agree(): void
    {
        $shirt = $this->shirt();
        $archived = $this->shirt(['status' => 'archived']);

        foreach ([[], ['child'], ['parent']] as $off) {
            $this->child->update(['is_active' => ! in_array('child', $off, true)]);
            $this->parent->update(['is_active' => ! in_array('parent', $off, true)]);

            $visibleIds = Product::query()->visibleInShop()->pluck('id')->all();
            foreach ([$shirt, $archived] as $product) {
                $this->assertSame(
                    in_array($product->id, $visibleIds, true),
                    Product::find($product->id)->isVisibleInShop(),
                    'product '.$product->id.' with off: '.implode(',', $off),
                );
            }
        }
    }
}
