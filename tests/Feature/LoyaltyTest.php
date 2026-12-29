<?php

namespace Tests\Feature;

use App\Models\AuditLog;
use App\Models\Coupon;
use App\Models\FlashSale;
use App\Models\LoyaltyAccount;
use App\Models\LoyaltyTransaction;
use App\Models\Order;
use App\Models\User;
use App\Services\LoyaltyService;
use App\Services\OrderService;
use Illuminate\Database\QueryException;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

// The default rules: 1 point per $1, 100 points = $1, at least 100 points, at most 50% of the goods.
// Delivery in Phnom Penh: $1.50, free from $50.
class LoyaltyTest extends TestCase
{
    // Gives a customer points through a manual adjustment (the only way besides orders)
    private function giveBalance(User $customer, int $points): void
    {
        app(LoyaltyService::class)->adjust($this->makeStaff('super_admin'), $customer, $points, 'Test points');
    }

    private function balance(User $customer): int
    {
        return app(LoyaltyService::class)->balanceOf($customer);
    }

    // Moves an order through the statuses as staff would, one step at a time
    private function moveTo(Order $order, string ...$statuses): Order
    {
        $staff = $this->makeStaff('store_manager');

        foreach ($statuses as $status) {
            $order = app(OrderService::class)->changeStatus($staff, $order->id, $status, null);
        }

        return $order->fresh();
    }

    private function deliver(Order $order): Order
    {
        return $this->moveTo($order, 'confirmed', 'processing', 'ready_to_ship', 'shipped', 'delivered');
    }

    // A checkout request that is expected to FAIL (placeOrder() expects success)
    private function tryCheckout(User $customer, array $extra): TestResponse
    {
        $address = $customer->addresses()->first() ?? $this->makeAddress($customer);
        Sanctum::actingAs($customer);

        return $this->postJson('/api/v1/checkout', $this->withExpectedTotal($customer, array_merge([
            'address_id' => $address->id,
            'payment_method' => 'cod',
            'idempotency_key' => Str::random(24),
        ], $extra)));
    }

    private function quote(User $customer, array $query = []): TestResponse
    {
        $address = $customer->addresses()->first() ?? $this->makeAddress($customer);
        Sanctum::actingAs($customer);

        return $this->getJson('/api/v1/delivery/quote?'.http_build_query(['address_id' => $address->id] + $query));
    }

    // ---- Earning ----

    public function test_a_delivered_order_earns_points_once(): void
    {
        $customer = $this->makeCustomer();
        $order = $this->placeOrder($customer, $this->makeProduct(['price' => 45.80]));

        // Not yet: points are earned only when the order is delivered
        $order = $this->moveTo($order, 'confirmed', 'processing', 'ready_to_ship', 'shipped');
        $this->assertSame(0, $this->balance($customer));

        $this->moveTo($order, 'delivered');

        // $45.80 of goods = 45 points (the $1.50 delivery fee does not count)
        $this->assertSame(45, $this->balance($customer));
        $this->assertDatabaseHas('loyalty_transactions', [
            'order_id' => $order->id, 'type' => 'earned', 'points' => 45, 'balance_after' => 45,
        ]);

        // Asking again gives nothing more
        $this->assertSame(0, app(LoyaltyService::class)->earn($order->fresh()));
        $this->assertSame(45, $this->balance($customer));

        // And the database itself refuses a second "earned" row for the same order
        $this->expectException(QueryException::class);
        LoyaltyTransaction::create([
            'account_id' => LoyaltyAccount::where('user_id', $customer->id)->value('id'),
            'type' => 'earned', 'points' => 45, 'balance_after' => 90, 'order_id' => $order->id,
        ]);
    }

    public function test_points_are_earned_on_what_was_paid_after_coupon_and_points(): void
    {
        Coupon::create(['code' => 'TEN', 'type' => 'percent', 'value' => 10, 'is_active' => true]);
        $customer = $this->makeCustomer();
        $this->giveBalance($customer, 1000);

        // $100 - $10 coupon - $10 points (1000 points) = $80 spent on goods
        $order = $this->placeOrder($customer, $this->makeProduct(['price' => 100]), 1, [
            'coupon_code' => 'TEN',
            'redeem_points' => 1000,
        ]);
        $this->deliver($order);

        $this->assertSame(80, $this->balance($customer));
    }

    public function test_expiry_is_off_by_default_and_only_recorded_when_switched_on(): void
    {
        $customer = $this->makeCustomer();
        $this->deliver($this->placeOrder($customer, $this->makeProduct(['price' => 20])));
        $this->assertNull(LoyaltyTransaction::where('type', 'earned')->first()->expires_at);

        config(['loyalty.expiry_months' => 12]);
        $this->deliver($this->placeOrder($customer, $this->makeProduct(['price' => 20])));

        $latest = LoyaltyTransaction::where('type', 'earned')->latest('id')->first();
        $this->assertTrue($latest->expires_at->isSameDay(now()->addMonths(12)));
    }

    // ---- Redeeming ----

    public function test_checkout_uses_points_after_the_flash_price_and_the_coupon(): void
    {
        $product = $this->makeProduct(['price' => 50]);
        $sale = FlashSale::create(['name' => 'Flash', 'starts_at' => now()->subHour(), 'ends_at' => now()->addHour()]);
        $sale->items()->create(['product_id' => $product->id, 'discount_type' => 'percent', 'discount_value' => 20]);
        Coupon::create(['code' => 'TEN', 'type' => 'percent', 'value' => 10, 'is_active' => true]);

        $customer = $this->makeCustomer();
        $this->giveBalance($customer, 5000);
        $this->putInCart($customer, $product, 2);

        // Goods: 2 x $40 = $80. Coupon 10% = $8. Left: $72. Points can pay 50% = $36 = 3600 points.
        $quote = $this->quote($customer, ['coupon_code' => 'TEN', 'redeem_points' => 3600])->assertOk();
        $this->assertEquals(80, $quote->json('data.subtotal'));
        $this->assertEquals(8, $quote->json('data.discount.amount'));
        $this->assertSame(5000, $quote->json('data.loyalty.balance'));
        $this->assertSame(3600, $quote->json('data.loyalty.max_points'));
        $this->assertSame(3600, $quote->json('data.loyalty.points'));
        $this->assertEquals(36, $quote->json('data.loyalty.amount'));
        $this->assertEquals(36, $quote->json('data.total')); // $72 - $36, free delivery

        $this->app['auth']->forgetGuards();
        $order = $this->placeOrder($customer, $product, 2, ['coupon_code' => 'TEN', 'redeem_points' => 3600]);

        $this->assertEquals(80, $order->subtotal);
        $this->assertEquals(8, $order->discount_total);
        $this->assertSame(3600, $order->loyalty_points_used);
        $this->assertEquals(36, $order->loyalty_discount);
        $this->assertEquals(0, $order->delivery_fee);
        $this->assertEquals(36, $order->total);
        $this->assertEquals(36, $order->payments()->first()->amount);

        $this->assertSame(1400, $this->balance($customer));
        $this->assertDatabaseHas('loyalty_transactions', [
            'order_id' => $order->id, 'type' => 'redeemed', 'points' => -3600, 'balance_after' => 1400,
        ]);
    }

    public function test_points_do_not_change_free_delivery_or_pay_the_delivery_fee(): void
    {
        $customer = $this->makeCustomer();
        $this->giveBalance($customer, 2000);

        // $60 of goods: free delivery (from $50) even though $20 of points leave $40 to pay
        $order = $this->placeOrder($customer, $this->makeProduct(['price' => 60]), 1, ['redeem_points' => 2000]);
        $this->assertEquals(0, $order->delivery_fee);
        $this->assertEquals(40, $order->total);

        // $20 of goods: points pay at most $10, the $1.50 fee is always paid
        $small = $this->placeOrder($this->makeCustomerWithPoints(1000), $this->makeProduct(['price' => 20]), 1, ['redeem_points' => 1000]);
        $this->assertEquals(1.5, $small->delivery_fee);
        $this->assertEquals(20 - 10 + 1.5, (float) $small->total);
    }

    public function test_the_redeem_rules_are_checked_by_the_server(): void
    {
        $customer = $this->makeCustomer();
        $this->giveBalance($customer, 500);
        $this->putInCart($customer, $this->makeProduct(['price' => 4]), 1); // max 50% of $4 = 200 points

        // Below the minimum
        $this->quote($customer, ['redeem_points' => 50])
            ->assertUnprocessable()
            ->assertJsonPath('errors.redeem_points.0', 'Use at least 100 points.');

        // More than the balance
        $this->quote($customer, ['redeem_points' => 600])
            ->assertUnprocessable()
            ->assertJsonPath('errors.redeem_points.0', 'You only have 500 points.');

        // More than 50% of the goods
        $this->quote($customer, ['redeem_points' => 300])
            ->assertUnprocessable()
            ->assertJsonPath('errors.redeem_points.0', 'You can use at most 200 points on this order (50% of the goods).');

        // Without asking for points, the quote still shows the balance and what may be used
        $this->quote($customer)
            ->assertOk()
            ->assertJsonPath('data.loyalty.balance', 500)
            ->assertJsonPath('data.loyalty.max_points', 200)
            ->assertJsonPath('data.loyalty.min_redeem', 100)
            ->assertJsonPath('data.loyalty.points', 0);

        // The checkout refuses too, and nothing changes
        $this->tryCheckout($customer, ['redeem_points' => 300])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['redeem_points']);
        $this->assertSame(500, $this->balance($customer));
        $this->assertDatabaseCount('orders', 0);

        // Switched off: points cannot be used at all
        config(['loyalty.enabled' => false]);
        $this->tryCheckout($customer, ['redeem_points' => 200])
            ->assertUnprocessable()
            ->assertJsonPath('errors.redeem_points.0', 'Loyalty points cannot be used right now.');
    }

    public function test_the_same_points_cannot_be_spent_twice(): void
    {
        $customer = $this->makeCustomer();
        $this->giveBalance($customer, 300);

        $this->placeOrder($customer, $this->makeProduct(['price' => 10]), 1, ['redeem_points' => 200]);

        // Only 100 left (the checkout locks the account row while it works)
        $this->putInCart($customer, $this->makeProduct(['price' => 10]), 1);
        $this->tryCheckout($customer, ['redeem_points' => 200])
            ->assertUnprocessable()
            ->assertJsonPath('errors.redeem_points.0', 'You only have 100 points.');

        $this->assertSame(100, $this->balance($customer));
    }

    // ---- Cancel and return ----

    public function test_a_cancelled_order_gives_the_points_back(): void
    {
        $customer = $this->makeCustomer();
        $this->giveBalance($customer, 300);
        $order = $this->placeOrder($customer, $this->makeProduct(['price' => 10]), 1, ['redeem_points' => 200]);
        $this->assertSame(100, $this->balance($customer));

        Sanctum::actingAs($customer);
        $this->postJson("/api/v1/orders/{$order->id}/cancel")->assertOk();

        $this->assertSame(300, $this->balance($customer));
        $this->assertDatabaseHas('loyalty_transactions', [
            'order_id' => $order->id, 'type' => 'refunded', 'points' => 200, 'balance_after' => 300,
        ]);

        // Calling it again changes nothing
        app(LoyaltyService::class)->refundRedeemed($order->fresh());
        $this->assertSame(300, $this->balance($customer));
    }

    public function test_a_staff_cancel_gives_the_points_back_too(): void
    {
        $customer = $this->makeCustomer();
        $this->giveBalance($customer, 300);
        $order = $this->placeOrder($customer, $this->makeProduct(['price' => 10]), 1, ['redeem_points' => 200]);

        $this->moveTo($order, 'confirmed', 'cancelled');

        $this->assertSame(300, $this->balance($customer));
    }

    public function test_a_returned_order_gives_back_used_points_and_takes_back_earned_points(): void
    {
        $customer = $this->makeCustomer();
        $this->giveBalance($customer, 300);

        // $20 - $1 of points (100) = $19 spent: earns 19 points
        $order = $this->placeOrder($customer, $this->makeProduct(['price' => 20]), 1, ['redeem_points' => 100]);
        $order = $this->deliver($order);
        $this->assertSame(300 - 100 + 19, $this->balance($customer));

        $this->moveTo($order, 'returned');

        $this->assertSame(300, $this->balance($customer));
        $this->assertDatabaseHas('loyalty_transactions', ['order_id' => $order->id, 'type' => 'refunded', 'points' => 100]);
        $this->assertDatabaseHas('loyalty_transactions', ['order_id' => $order->id, 'type' => 'reversed', 'points' => -19]);

        // The customer sees 0 earned points on this order now
        Sanctum::actingAs($customer);
        $this->getJson("/api/v1/orders/{$order->id}")
            ->assertOk()
            ->assertJsonPath('data.loyalty_points_used', 100)
            ->assertJsonPath('data.loyalty_points_earned', 0);
    }

    public function test_a_failed_delivery_has_no_earned_points_to_take_back(): void
    {
        $customer = $this->makeCustomer();
        $order = $this->placeOrder($customer, $this->makeProduct(['price' => 20]));

        $this->moveTo($order, 'confirmed', 'processing', 'ready_to_ship', 'shipped', 'returned');

        $this->assertSame(0, $this->balance($customer));
        $this->assertDatabaseMissing('loyalty_transactions', ['order_id' => $order->id]);
    }

    public function test_a_return_after_the_points_were_spent_can_make_the_balance_negative(): void
    {
        $customer = $this->makeCustomer();

        // Earn 200 points, then spend them on a second order
        $first = $this->deliver($this->placeOrder($customer, $this->makeProduct(['price' => 200])));
        $this->assertSame(200, $this->balance($customer));
        $this->placeOrder($customer, $this->makeProduct(['price' => 10]), 1, ['redeem_points' => 200]);

        // The first order comes back: the 200 earned points are taken back in full
        $this->moveTo($first, 'returned');
        $this->assertSame(-200, $this->balance($customer));

        // A negative balance blocks redeeming until new points bring it back above 0
        $this->putInCart($customer, $this->makeProduct(['price' => 100]), 1);
        $this->quote($customer, ['redeem_points' => 100])
            ->assertUnprocessable()
            ->assertJsonPath('errors.redeem_points.0', 'You only have 0 points.');
        $this->quote($customer)->assertOk()->assertJsonPath('data.loyalty.max_points', 0);
    }

    public function test_the_balance_always_equals_the_sum_of_its_transactions(): void
    {
        $customer = $this->makeCustomer();
        $this->giveBalance($customer, 500);
        $kept = $this->placeOrder($customer, $this->makeProduct(['price' => 30]), 1, ['redeem_points' => 300]);
        $cancelled = $this->placeOrder($customer, $this->makeProduct(['price' => 10]), 1, ['redeem_points' => 100]);
        $this->moveTo($cancelled, 'cancelled');
        $this->deliver($kept);

        $account = LoyaltyAccount::where('user_id', $customer->id)->first();
        $rows = LoyaltyTransaction::where('account_id', $account->id)->orderBy('id')->get();

        $this->assertSame($account->balance, (int) $rows->sum('points'));
        $this->assertSame($account->balance, $rows->last()->balance_after);
        $this->assertSame(500 - 300 + 27, $account->balance); // $30 - $3 of points = 27 points earned
    }

    // ---- Customer API ----

    public function test_a_customer_sees_their_own_balance_rules_and_history(): void
    {
        $customer = $this->makeCustomer();
        $other = $this->makeCustomer();
        $this->giveBalance($customer, 150);
        $this->giveBalance($other, 999);

        Sanctum::actingAs($customer);

        $this->getJson('/api/v1/loyalty')
            ->assertOk()
            ->assertJsonPath('data.balance', 150)
            ->assertJsonPath('data.min_redeem', 100)
            ->assertJsonPath('data.max_redeem_percent', 50)
            ->assertJsonPath('data.expiry_months', null);

        $this->getJson('/api/v1/loyalty/transactions')
            ->assertOk()
            ->assertJsonCount(1, 'data') // not the other customer's row
            ->assertJsonPath('data.0.type', 'adjusted')
            ->assertJsonPath('data.0.points', 150)
            ->assertJsonPath('data.0.balance_after', 150)
            ->assertJsonPath('meta.total', 1);

        // A customer without an account simply has 0 and no history
        Sanctum::actingAs($this->makeCustomer());
        $this->getJson('/api/v1/loyalty')->assertOk()->assertJsonPath('data.balance', 0);
        $this->getJson('/api/v1/loyalty/transactions')->assertOk()->assertJsonCount(0, 'data');
    }

    public function test_guests_cannot_see_loyalty_data(): void
    {
        $this->getJson('/api/v1/loyalty')->assertUnauthorized();
        $this->getJson('/api/v1/loyalty/transactions')->assertUnauthorized();
    }

    // ---- Admin ----

    public function test_a_store_manager_can_adjust_points_with_a_reason_and_it_is_audited(): void
    {
        $customer = $this->makeCustomer();
        $manager = $this->makeStaff('store_manager');
        Sanctum::actingAs($manager);

        $this->postJson("/api/v1/admin/customers/{$customer->id}/loyalty/adjust", [
            'points' => 50,
            'note' => 'Sorry for the late delivery',
        ])->assertCreated()
            ->assertJsonPath('data.balance', 50)
            ->assertJsonPath('data.transaction.type', 'adjusted')
            ->assertJsonPath('data.transaction.created_by', $manager->name);

        $this->assertDatabaseHas('audit_logs', [
            'user_id' => $manager->id, 'action' => 'loyalty.adjusted', 'subject_id' => $customer->id,
        ]);

        // Removing more than the balance, no reason, or 0 points are refused
        $url = "/api/v1/admin/customers/{$customer->id}/loyalty/adjust";
        $this->postJson($url, ['points' => -100, 'note' => 'Too much'])->assertUnprocessable()->assertJsonValidationErrors(['points']);
        $this->postJson($url, ['points' => 10])->assertUnprocessable()->assertJsonValidationErrors(['note']);
        $this->postJson($url, ['points' => 0, 'note' => 'Nothing'])->assertUnprocessable()->assertJsonValidationErrors(['points']);

        // Removing is fine within the balance
        $this->postJson($url, ['points' => -20, 'note' => 'Correction'])->assertCreated()->assertJsonPath('data.balance', 30);

        // The history and the customer detail show it
        $this->getJson("/api/v1/admin/customers/{$customer->id}/loyalty")
            ->assertOk()
            ->assertJsonPath('balance', 30)
            ->assertJsonCount(2, 'data')
            ->assertJsonPath('data.0.points', -20);
        $this->getJson("/api/v1/admin/customers/{$customer->id}")->assertOk()->assertJsonPath('data.loyalty_balance', 30);

        $this->assertSame(1, AuditLog::where('action', 'loyalty.adjusted')->where('description', 'like', '%by -20%')->count());
    }

    public function test_only_loyalty_adjust_can_change_points(): void
    {
        $customer = $this->makeCustomer();
        $adjust = "/api/v1/admin/customers/{$customer->id}/loyalty/adjust";
        $history = "/api/v1/admin/customers/{$customer->id}/loyalty";
        $body = ['points' => 50, 'note' => 'Gift'];

        // Customer support can SEE customers, but not change points
        Sanctum::actingAs($this->makeStaff('customer_support'));
        $this->getJson($history)->assertOk();
        $this->postJson($adjust, $body)->assertForbidden();

        // Order staff and customers can do neither
        foreach ([$this->makeStaff('order_staff'), $this->makeCustomer()] as $user) {
            Sanctum::actingAs($user);
            $this->getJson($history)->assertForbidden();
            $this->postJson($adjust, $body)->assertForbidden();
        }

        // The super admin can
        Sanctum::actingAs($this->makeStaff('super_admin'));
        $this->postJson($adjust, $body)->assertCreated();

        // A staff account is not a customer: 404
        $this->postJson('/api/v1/admin/customers/'.$this->makeStaff('order_staff')->id.'/loyalty/adjust', $body)->assertNotFound();

        $this->assertSame(50, $this->balance($customer));
    }

    // A customer who already has some points
    private function makeCustomerWithPoints(int $points): User
    {
        $customer = $this->makeCustomer();
        $this->giveBalance($customer, $points);

        return $customer;
    }
}
