<?php

namespace Tests\Feature;

use App\Models\Address;
use App\Models\Coupon;
use App\Models\DeliveryZone;
use App\Models\FlashSale;
use App\Models\Product;
use App\Models\User;
use App\Services\LoyaltyService;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\Sanctum;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

// QA BUG-01: the customer must agree when the total is not the one the checkout page showed.
// The page sends the total it shows as "expected_total". The server works out the real total itself
// and refuses the order (422, code "checkout_total_changed") when the two are different.
class CheckoutTotalChangedTest extends TestCase
{
    private User $customer;

    private Address $address;

    private Product $product;

    // One product of $10 in the cart, delivery in Phnom Penh ($1.50): the page shows $11.50
    protected function setUp(): void
    {
        parent::setUp();

        $this->customer = $this->makeCustomer();
        $this->address = $this->makeAddress($this->customer);
        $this->product = $this->makeProduct(['price' => 10, 'stock_quantity' => 5]);
        $this->putInCart($this->customer, $this->product);
        Sanctum::actingAs($this->customer);
    }

    // What the checkout page shows (it asks this same endpoint)
    private function totalOnScreen(array $extra = []): float
    {
        return (float) $this->getJson('/api/v1/delivery/quote?'.http_build_query(['address_id' => $this->address->id] + $extra))
            ->assertOk()
            ->json('data.total');
    }

    private function checkout(mixed $expectedTotal, array $extra = []): TestResponse
    {
        return $this->postJson('/api/v1/checkout', array_merge([
            'address_id' => $this->address->id,
            'payment_method' => 'cod',
            'expected_total' => $expectedTotal,
            'idempotency_key' => Str::random(24),
        ], $extra));
    }

    // The order is refused with the new total, and nothing at all was created, charged or used up
    private function assertMustConfirm(TestResponse $response, float $seen, float $newTotal): void
    {
        $response->assertUnprocessable()
            ->assertJsonPath('code', 'checkout_total_changed')
            ->assertJsonPath('message', 'The total of your order has changed. Please check the new total before you order.')
            ->assertJsonValidationErrors('expected_total');
        $this->assertEquals($seen, $response->json('data.expected_total'));
        $this->assertEquals($newTotal, $response->json('data.total'));

        foreach (['orders', 'order_items', 'payments', 'coupon_usages', 'order_status_histories', 'notifications'] as $table) {
            $this->assertDatabaseCount($table, 0);
        }
        $this->assertSame(5, $this->product->fresh()->stock_quantity);
        $this->assertDatabaseCount('cart_items', 1);
    }

    public function test_an_unchanged_total_places_the_order(): void
    {
        $seen = $this->totalOnScreen();

        $this->assertEquals(11.5, $seen);
        $this->assertEquals(11.5, $this->checkout($seen)->assertCreated()->json('data.total'));
    }

    public function test_a_higher_price_must_be_confirmed_and_then_the_order_is_placed(): void
    {
        $seen = $this->totalOnScreen();
        $this->product->update(['price' => 20]);
        $key = ['idempotency_key' => 'one-key-for-this-page-visit'];

        $refused = $this->checkout($seen, $key);
        $this->assertMustConfirm($refused, 11.5, 21.5);

        // The customer agrees: the same page sends the new total with the same key
        $order = $this->checkout($refused->json('data.total'), $key)->assertCreated();
        $this->assertEquals(21.5, $order->json('data.total'));
        $this->assertSame(4, $this->product->fresh()->stock_quantity);

        // A repeated request (double click) gives the same order back, not a second one
        $this->checkout(21.5, $key)->assertOk()->assertJsonPath('data.id', $order->json('data.id'));
        $this->assertDatabaseCount('orders', 1);
        $this->assertDatabaseCount('payments', 1);
        $this->assertSame(4, $this->product->fresh()->stock_quantity);
    }

    public function test_a_lower_price_must_be_confirmed_too(): void
    {
        $seen = $this->totalOnScreen();
        $this->product->update(['price' => 8]);

        $this->assertMustConfirm($this->checkout($seen), 11.5, 9.5);
    }

    public function test_a_sale_price_that_ended_must_be_confirmed(): void
    {
        $this->product->update(['price' => 20, 'sale_price' => 10]);
        $seen = $this->totalOnScreen();
        $this->product->update(['sale_price' => null]);

        $this->assertMustConfirm($this->checkout($seen), 11.5, 21.5);
    }

    public function test_a_flash_sale_that_ended_must_be_confirmed(): void
    {
        $sale = FlashSale::create(['name' => 'Flash', 'starts_at' => now()->subHour(), 'ends_at' => now()->addMinutes(5), 'is_active' => true]);
        $sale->items()->create(['product_id' => $this->product->id, 'discount_type' => 'percent', 'discount_value' => 50]);
        $seen = $this->totalOnScreen();
        $this->travel(6)->minutes(); // nobody changed anything: the sale ended by itself

        $this->assertMustConfirm($this->checkout($seen), 6.5, 11.5);
    }

    public function test_a_new_delivery_fee_must_be_confirmed(): void
    {
        $seen = $this->totalOnScreen();
        DeliveryZone::where('name', 'Phnom Penh')->update(['fee' => 2.25]);

        $this->assertMustConfirm($this->checkout($seen), 11.5, 12.25);
    }

    public function test_a_changed_coupon_must_be_confirmed_and_is_not_used_up(): void
    {
        $coupon = Coupon::create(['code' => 'SAVE', 'type' => 'fixed', 'value' => 5, 'is_active' => true, 'usage_limit' => 1]);
        $seen = $this->totalOnScreen(['coupon_code' => 'SAVE']);
        $coupon->update(['value' => 2]);

        $refused = $this->checkout($seen, ['coupon_code' => 'SAVE']);
        $this->assertMustConfirm($refused, 6.5, 9.5);

        // Its only use is still free, so the order works after the customer agrees
        $this->checkout(9.5, ['coupon_code' => 'SAVE'])->assertCreated();
        $this->assertDatabaseCount('coupon_usages', 1);
    }

    public function test_points_that_are_worth_less_must_be_confirmed_and_are_not_spent(): void
    {
        app(LoyaltyService::class)->adjust($this->makeStaff('super_admin'), $this->customer, 300, 'Test points');
        $this->customer->notifications()->delete();
        $seen = $this->totalOnScreen(['redeem_points' => 200]);
        config(['loyalty.point_value' => 0.005]);
        $newTotal = $this->totalOnScreen(['redeem_points' => 200]);
        $this->assertNotEquals($seen, $newTotal);

        $this->assertMustConfirm($this->checkout($seen, ['redeem_points' => 200]), $seen, $newTotal);
        $this->assertSame(300, app(LoyaltyService::class)->balanceOf($this->customer));
    }

    public function test_an_online_order_starts_no_payment_before_the_customer_agrees(): void
    {
        $seen = $this->totalOnScreen();
        $this->product->update(['price' => 20]);

        $this->assertMustConfirm($this->checkout($seen, ['payment_method' => 'khqr']), 11.5, 21.5);

        $this->checkout(21.5, ['payment_method' => 'khqr'])->assertCreated();
        $this->assertDatabaseCount('payments', 1);
        $this->assertDatabaseHas('payments', ['method' => 'khqr', 'amount' => 21.5]);
    }

    public function test_the_browser_can_never_choose_the_price(): void
    {
        $this->assertMustConfirm($this->checkout(0.01), 0.01, 11.5);
        $this->assertMustConfirm($this->checkout(11.49), 11.49, 11.5); // one cent is a difference

        // The total of the order is always the server's own number
        $this->checkout('11.50', ['total' => 1, 'subtotal' => 1])->assertCreated();
        $this->assertDatabaseHas('orders', ['subtotal' => 10, 'total' => 11.5]);
    }

    public function test_a_repeated_request_returns_the_order_even_when_the_price_changed_afterwards(): void
    {
        $key = ['idempotency_key' => 'the-answer-got-lost-on-the-way'];
        $id = $this->checkout(11.5, $key)->assertCreated()->json('data.id');
        $this->product->update(['price' => 99]);

        $this->checkout(11.5, $key)->assertOk()->assertJsonPath('data.id', $id);
        $this->assertDatabaseCount('orders', 1);
    }

    public function test_cents_are_compared_exactly(): void
    {
        // 3 x 19.99 + 0 delivery and 2 x 0.57 + 1.50: totals that are not exact as floating-point numbers
        foreach ([[19.99, 3], [0.57, 2], [1.15, 1]] as [$price, $quantity]) {
            $this->product->update(['price' => $price, 'stock_quantity' => 50]);
            $this->putInCart($this->customer, $this->product, $quantity);

            $this->checkout($this->totalOnScreen())->assertCreated();
        }
    }

    public function test_the_message_is_in_khmer_for_a_khmer_customer(): void
    {
        $this->withHeader('Accept-Language', 'km');

        $this->checkout(1)
            ->assertUnprocessable()
            ->assertJsonPath('message', __('shop.checkout.total_changed', [], 'km'));
    }

    // An old browser tab that does not send the total must not be charged silently either
    #[DataProvider('badTotals')]
    public function test_a_missing_or_wrong_expected_total_is_refused(mixed $value): void
    {
        $this->checkout($value)->assertUnprocessable()->assertJsonValidationErrors('expected_total');
        $this->assertDatabaseCount('orders', 0);
    }

    public static function badTotals(): array
    {
        return [
            'missing' => [null],
            'text' => ['free'],
            'a list' => [[11.5]],
            'true' => [true],
            'negative' => [-11.5],
            'part of a cent' => [11.501],
            'too large' => [1e30],
        ];
    }
}
