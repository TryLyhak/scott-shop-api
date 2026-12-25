<?php

namespace Tests\Feature;

use App\Models\RecentlyViewedProduct;
use App\Models\User;
use App\Services\RecentlyViewedService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class RecentlyViewedTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo('2026-12-21 03:00:00');
    }

    // Opens the product page as this customer, one second after the previous view
    private function openProduct(User $user, int $productId): void
    {
        $this->travel(1)->seconds();
        Sanctum::actingAs($user);
        $this->postJson("/api/v1/recently-viewed/{$productId}")->assertNoContent();
    }

    /** @return list<string> */
    private function listOf(User $user): array
    {
        Sanctum::actingAs($user);

        return array_column($this->getJson('/api/v1/recently-viewed')->assertOk()->json('data'), 'name');
    }

    public function test_guests_cannot_use_the_server_list(): void
    {
        $product = $this->makeProduct();

        $this->getJson('/api/v1/recently-viewed')->assertUnauthorized();
        $this->postJson("/api/v1/recently-viewed/{$product->id}")->assertUnauthorized();
        $this->postJson('/api/v1/recently-viewed/merge', ['items' => []])->assertUnauthorized();
        $this->deleteJson('/api/v1/recently-viewed')->assertUnauthorized();
    }

    public function test_the_newest_view_comes_first_and_a_second_view_gives_one_row(): void
    {
        $customer = $this->makeCustomer();
        $lamp = $this->makeProduct(['name' => 'Lamp']);
        $mug = $this->makeProduct(['name' => 'Mug']);

        $this->openProduct($customer, $lamp->id);
        $this->openProduct($customer, $mug->id);
        $this->assertSame(['Mug', 'Lamp'], $this->listOf($customer));

        // Viewing the lamp again moves it to the top, without a second row
        $this->openProduct($customer, $lamp->id);
        $this->assertSame(['Lamp', 'Mug'], $this->listOf($customer));
        $this->assertSame(1, RecentlyViewedProduct::where('user_id', $customer->id)->where('product_id', $lamp->id)->count());
    }

    public function test_views_within_the_same_second_keep_their_order(): void
    {
        $customer = $this->makeCustomer();
        $lamp = $this->makeProduct(['name' => 'Lamp']);
        $mug = $this->makeProduct(['name' => 'Mug']);
        $service = app(RecentlyViewedService::class);

        $this->travelTo('2026-12-21 03:00:00.100');
        $service->record($customer, $lamp);
        $this->travelTo('2026-12-21 03:00:00.200');
        $service->record($customer, $mug);
        $this->travelTo('2026-12-21 03:00:00.300');
        $service->record($customer, $lamp);

        $this->assertSame(['Lamp', 'Mug'], $this->listOf($customer));
        $this->assertSame('03:00:00.300', RecentlyViewedProduct::where('product_id', $lamp->id)->first()->viewed_at->format('H:i:s.v'));
    }

    public function test_two_views_at_the_same_moment_do_not_break_it(): void
    {
        $customer = $this->makeCustomer();
        $lamp = $this->makeProduct();

        // Another request saved the row a moment ago, with the very same time:
        // the second "insert" must update it, not fail on the unique key
        $service = app(RecentlyViewedService::class);
        $service->record($customer, $lamp);
        $service->record($customer, $lamp);

        Sanctum::actingAs($customer);
        $this->postJson("/api/v1/recently-viewed/{$lamp->id}")->assertNoContent();
        $this->postJson("/api/v1/recently-viewed/{$lamp->id}")->assertNoContent();

        $this->assertSame(1, RecentlyViewedProduct::count());
    }

    public function test_a_customer_never_sees_or_clears_another_customers_list(): void
    {
        $ann = $this->makeCustomer();
        $bob = $this->makeCustomer();
        $lamp = $this->makeProduct(['name' => 'Lamp']);
        $mug = $this->makeProduct(['name' => 'Mug']);

        $this->openProduct($ann, $lamp->id);
        $this->openProduct($bob, $mug->id);

        $this->assertSame(['Lamp'], $this->listOf($ann));
        $this->assertSame(['Mug'], $this->listOf($bob));

        // Bob's Clear button only clears Bob's list
        Sanctum::actingAs($bob);
        $this->deleteJson('/api/v1/recently-viewed')->assertNoContent();
        $this->assertSame([], $this->listOf($bob));
        $this->assertSame(['Lamp'], $this->listOf($ann));
    }

    public function test_only_20_are_kept_and_8_are_shown(): void
    {
        $customer = $this->makeCustomer();
        $products = collect(range(1, 23))->map(fn (int $n) => $this->makeProduct(['name' => "Product {$n}"]));

        foreach ($products as $product) {
            $this->openProduct($customer, $product->id);
        }

        $kept = RecentlyViewedProduct::where('user_id', $customer->id)->pluck('product_id')->sort()->values()->all();
        $this->assertSame($products->slice(3)->pluck('id')->values()->all(), $kept); // the 3 oldest are gone
        $this->assertSame(['Product 23', 'Product 22', 'Product 21', 'Product 20', 'Product 19', 'Product 18', 'Product 17', 'Product 16'], $this->listOf($customer));
    }

    public function test_hidden_products_are_not_recorded_or_shown_but_out_of_stock_ones_are(): void
    {
        $customer = $this->makeCustomer();
        $draft = $this->makeProduct(['status' => 'draft']);
        $soldOut = $this->makeProduct(['name' => 'Sold out', 'stock_quantity' => 0]);
        $lamp = $this->makeProduct(['name' => 'Lamp']);

        Sanctum::actingAs($customer);
        $this->postJson("/api/v1/recently-viewed/{$draft->id}")->assertNotFound();
        $this->postJson('/api/v1/recently-viewed/999999')->assertNotFound();

        $this->openProduct($customer, $lamp->id);
        $this->openProduct($customer, $soldOut->id);
        $this->assertSame(['Sold out', 'Lamp'], $this->listOf($customer));

        // Archived after being viewed: hidden from the list
        $lamp->update(['status' => 'archived']);
        $list = $this->listOf($customer);
        $this->assertSame(['Sold out'], $list);
        Sanctum::actingAs($customer);
        $this->getJson('/api/v1/recently-viewed')->assertJsonPath('data.0.stock_status', 'out_of_stock');
    }

    public function test_after_sign_in_the_browser_list_is_merged_into_the_account(): void
    {
        $customer = $this->makeCustomer();
        $lamp = $this->makeProduct(['name' => 'Lamp']);
        $mug = $this->makeProduct(['name' => 'Mug']);
        $cup = $this->makeProduct(['name' => 'Cup']);
        $draft = $this->makeProduct(['name' => 'Draft', 'status' => 'draft']);

        // The account already has the mug (viewed at 03:00:01 UTC)
        $this->openProduct($customer, $mug->id);

        Sanctum::actingAs($customer);
        $names = array_column($this->postJson('/api/v1/recently-viewed/merge', ['items' => [
            ['product_id' => $cup->id, 'viewed_at' => '2026-12-22T09:00:00Z'], // in the future: counted as now
            ['product_id' => $draft->id, 'viewed_at' => '2026-12-21T02:59:00Z'], // hidden: skipped
            ['product_id' => $lamp->id, 'viewed_at' => '2026-12-21T02:59:30Z'],
            ['product_id' => $mug->id, 'viewed_at' => '2026-12-20T10:00:00Z'], // older than the account's view
            ['product_id' => 999999, 'viewed_at' => null], // unknown: skipped
        ]])->assertOk()->json('data'), 'name');

        $this->assertSame(['Cup', 'Mug', 'Lamp'], $names);
        $this->assertSame(3, RecentlyViewedProduct::count());
        $this->assertSame('2026-12-21 03:00:01', RecentlyViewedProduct::where('product_id', $mug->id)->first()->viewed_at->format('Y-m-d H:i:s'));
        $this->assertFalse(RecentlyViewedProduct::where('product_id', $cup->id)->first()->viewed_at->isFuture());
    }

    public function test_a_very_old_time_in_the_browser_list_counts_as_one_year_ago(): void
    {
        $lamp = $this->makeProduct(['name' => 'Lamp']);
        $mug = $this->makeProduct(['name' => 'Mug']);
        Sanctum::actingAs($this->makeCustomer());

        // A wrong computer clock (1960 does not fit in the database) must not lose the whole list
        $names = array_column($this->postJson('/api/v1/recently-viewed/merge', ['items' => [
            ['product_id' => $lamp->id, 'viewed_at' => '1960-01-01T00:00:00Z'],
            ['product_id' => $mug->id, 'viewed_at' => '2026-12-20T10:00:00Z'],
        ]])->assertOk()->json('data'), 'name');

        $this->assertSame(['Mug', 'Lamp'], $names);
        $this->assertSame('2025-12-21 03:00:00', RecentlyViewedProduct::where('product_id', $lamp->id)->first()->viewed_at->format('Y-m-d H:i:s'));
    }

    public function test_the_merge_keeps_the_limit_of_20_and_checks_its_input(): void
    {
        $customer = $this->makeCustomer();
        Sanctum::actingAs($customer);

        $tooMany = collect(range(1, 21))->map(fn (int $n) => ['product_id' => $n])->all();
        $this->postJson('/api/v1/recently-viewed/merge', ['items' => $tooMany])->assertUnprocessable()->assertJsonValidationErrors('items');
        $this->postJson('/api/v1/recently-viewed/merge', ['items' => [['product_id' => 1], ['product_id' => 1]]])
            ->assertUnprocessable()->assertJsonValidationErrors('items.0.product_id');
        $this->postJson('/api/v1/recently-viewed/merge', ['items' => [['product_id' => 'x']]])->assertUnprocessable();
        $this->postJson('/api/v1/recently-viewed/merge', ['items' => [['product_id' => 1, 'viewed_at' => 'yesterday-ish']]])->assertUnprocessable();
        $this->postJson('/api/v1/recently-viewed/merge', ['items' => []])->assertOk()->assertJsonPath('data', []);

        // 15 in the account + 10 from the browser: the newest 20 stay
        $old = collect(range(1, 15))->map(fn () => $this->makeProduct());
        foreach ($old as $product) {
            $this->openProduct($customer, $product->id);
        }
        $new = collect(range(1, 10))->map(fn () => $this->makeProduct());
        $this->travel(1)->minutes();
        $items = $new->map(fn ($product, $i) => ['product_id' => $product->id, 'viewed_at' => now()->subSeconds($i)->toIso8601String()])->all();
        Sanctum::actingAs($customer);
        $this->postJson('/api/v1/recently-viewed/merge', ['items' => $items])->assertOk()->assertJsonCount(8, 'data');

        $kept = RecentlyViewedProduct::where('user_id', $customer->id)->pluck('product_id');
        $this->assertCount(20, $kept);
        $this->assertEmpty($new->pluck('id')->diff($kept)); // all 10 new ones stayed
        $this->assertEmpty($old->take(5)->pluck('id')->intersect($kept)); // the 5 oldest left
    }
}
