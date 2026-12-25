<?php

namespace Tests\Feature;

use App\Models\AuditLog;
use App\Models\Coupon;
use App\Models\Order;
use App\Models\User;
use App\Services\CartService;
use App\Services\CheckoutService;
use App\Services\OrderService;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class CouponTest extends TestCase
{
    // A cart worth $100 (2 x $50)
    private function fillCart(User $customer, int $price = 50, int $quantity = 2): void
    {
        $product = $this->makeProduct(['price' => $price, 'stock_quantity' => 50]);
        app(CartService::class)->addItem($customer, $product, $quantity);
    }

    private function makeCoupon(array $attributes = []): Coupon
    {
        return Coupon::create(array_merge([
            'code'      => 'WELCOME10',
            'type'      => 'percent',
            'value'     => 10,
            'is_active' => true,
        ], $attributes));
    }

    private function checkout(User $customer, ?string $code = null): Order
    {
        $data = [
            'address_id'      => $this->makeAddress($customer)->id,
            'payment_method'  => 'cod',
            'idempotency_key' => (string) Str::uuid(),
        ];

        if ($code !== null) {
            $data['coupon_code'] = $code;
        }

        [$order] = app(CheckoutService::class)->placeOrder($customer, $data);

        return $order;
    }

    // The checkout must refuse the code with an error on "coupon_code"
    private function assertCouponRejected(User $customer, string $code): void
    {
        try {
            $this->checkout($customer, $code);
            $this->fail("The coupon {$code} should have been refused.");
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('coupon_code', $e->errors());
        }
    }

    public function test_a_percent_coupon_lowers_the_total(): void
    {
        $this->makeCoupon();
        $customer = $this->makeCustomer();
        $this->fillCart($customer);

        $order = $this->checkout($customer, 'WELCOME10');

        $this->assertEquals(100, $order->subtotal);
        $this->assertEquals(10, $order->discount_total);
        $this->assertSame('WELCOME10', $order->coupon_code);
        // goods - discount + delivery
        $this->assertEquals(100 - 10 + (float) $order->delivery_fee, (float) $order->total);
        $this->assertDatabaseHas('coupon_usages', ['order_id' => $order->id, 'user_id' => $customer->id]);
    }

    public function test_the_code_is_not_case_sensitive(): void
    {
        $this->makeCoupon();
        $customer = $this->makeCustomer();
        $this->fillCart($customer);

        $order = $this->checkout($customer, ' welcome10 ');

        $this->assertEquals(10, $order->discount_total);
    }

    public function test_a_fixed_coupon_can_never_be_larger_than_the_goods(): void
    {
        $this->makeCoupon(['code' => 'BIG', 'type' => 'fixed', 'value' => 500]);
        $customer = $this->makeCustomer();
        $this->fillCart($customer, 10, 2); // $20

        $order = $this->checkout($customer, 'BIG');

        $this->assertEquals(20, $order->discount_total);
        $this->assertEquals((float) $order->delivery_fee, (float) $order->total);
    }

    public function test_a_percent_coupon_respects_its_maximum(): void
    {
        $this->makeCoupon(['code' => 'HALF', 'value' => 50, 'max_discount' => 5]);
        $customer = $this->makeCustomer();
        $this->fillCart($customer);

        $order = $this->checkout($customer, 'HALF');

        $this->assertEquals(5, $order->discount_total); // 50% of 100 is 50, but the cap is 5
    }

    public function test_the_minimum_purchase_is_checked_and_nothing_changes_on_failure(): void
    {
        $this->makeCoupon(['code' => 'BIGSPEND', 'min_subtotal' => 500]);
        $customer = $this->makeCustomer();
        $this->fillCart($customer);

        $this->assertCouponRejected($customer, 'BIGSPEND');

        $this->assertSame(0, Order::count());
        $this->assertSame(1, $customer->cart->items()->count()); // the cart is kept
    }

    public function test_invalid_coupons_are_refused(): void
    {
        $this->makeCoupon(['code' => 'OFF', 'is_active' => false]);
        $this->makeCoupon(['code' => 'OLD', 'expires_at' => now()->subDay()]);
        $this->makeCoupon(['code' => 'SOON', 'starts_at' => now()->addDay()]);

        $customer = $this->makeCustomer();
        $this->fillCart($customer);

        foreach (['NOSUCHCODE', 'OFF', 'OLD', 'SOON'] as $code) {
            $this->assertCouponRejected($customer, $code);
        }

        $this->assertSame(0, Order::count());
    }

    public function test_the_total_usage_limit_is_enforced(): void
    {
        $this->makeCoupon(['usage_limit' => 1]);

        $first = $this->makeCustomer();
        $this->fillCart($first);
        $this->checkout($first, 'WELCOME10');

        $second = $this->makeCustomer();
        $this->fillCart($second);
        $this->assertCouponRejected($second, 'WELCOME10');
    }

    // Review finding B1: two customers check out at the same moment with a coupon that has one use left.
    // Customer A's checkout tries to save its use while customer B's checkout is already running
    // (right after B's first normal read). Before the fix A's use went in and B ALSO got the coupon.
    // Now B holds the coupon lock from its first query: A has to wait until B is done
    // (and A would then see B's use and be refused).
    public function test_two_checkouts_at_the_same_moment_cannot_both_take_the_last_coupon_use(): void
    {
        $race = $this->startRaceTest();
        $coupon = $this->makeCoupon(['usage_limit' => 1]);

        $first = $this->makeCustomer();
        $this->fillCart($first);
        $firstOrder = $this->checkout($first); // A's order (A tries to save its coupon use during the race)

        $second = $this->makeCustomer();
        $this->fillCart($second);
        $address = $this->makeAddress($second);

        $blocked = null;
        $this->afterOnce('`idempotency_key`', function () use ($race, $coupon, $first, $firstOrder, &$blocked) {
            $blocked = $this->raceWriteIsBlocked(fn () => $race->table('coupon_usages')->insert([
                'coupon_id' => $coupon->id,
                'user_id' => $first->id,
                'order_id' => $firstOrder->id,
                'discount_amount' => 10,
                'created_at' => now(),
                'updated_at' => now(),
            ]));
        });

        app(CheckoutService::class)->placeOrder($second, [
            'address_id' => $address->id,
            'payment_method' => 'cod',
            'idempotency_key' => (string) Str::uuid(),
            'coupon_code' => 'WELCOME10',
        ]);

        $this->assertTrue($blocked, "A's coupon use was saved while B was checking the coupon.");
        $this->assertSame(1, $coupon->usages()->count());
    }

    // B1, query order: the coupon lock is the FIRST query of the checkout transaction. MySQL
    // fixes what a transaction sees at its first normal read, so every count after the lock sees
    // all uses committed before it, and a new use can only be added by whoever holds the lock.
    public function test_the_checkout_locks_the_coupon_before_anything_else(): void
    {
        $this->makeCoupon(['usage_limit' => 5, 'per_customer_limit' => 2]);
        $customer = $this->makeCustomer();
        $this->fillCart($customer);
        $address = $this->makeAddress($customer);

        $queries = $this->queriesInsideTransaction(fn () => app(CheckoutService::class)->placeOrder($customer, [
            'address_id' => $address->id,
            'payment_method' => 'cod',
            'idempotency_key' => (string) Str::uuid(),
            'coupon_code' => 'welcome10',
        ]));

        $this->assertStringContainsString('from `coupons`', $queries[0]);
        $this->assertStringContainsString('for update', $queries[0]);
        // The usage counts are normal reads (a locking read would also lock index gaps)
        $counts = array_values(array_filter($queries, fn ($sql) => str_contains($sql, 'from `coupon_usages`')));
        $this->assertCount(2, $counts);
        $this->assertStringNotContainsString('for update', $counts[0].$counts[1]);
    }

    // The same check for the per-customer limit: while a checkout is running, no other use of the
    // coupon can be saved, so the per-customer count it reads cannot be out of date either.
    // (For the same customer the cart lock already made a second checkout wait.)
    public function test_a_use_cannot_be_saved_during_the_checkout_for_the_per_customer_limit(): void
    {
        $race = $this->startRaceTest();
        $coupon = $this->makeCoupon(['per_customer_limit' => 1]);
        $customer = $this->makeCustomer();

        $this->fillCart($customer);
        $earlierOrder = $this->checkout($customer); // it tries to save its coupon use during the race
        $this->fillCart($customer);
        $address = $this->makeAddress($customer);

        $blocked = null;
        $this->afterOnce('`idempotency_key`', function () use ($race, $coupon, $customer, $earlierOrder, &$blocked) {
            $blocked = $this->raceWriteIsBlocked(fn () => $race->table('coupon_usages')->insert([
                'coupon_id' => $coupon->id,
                'user_id' => $customer->id,
                'order_id' => $earlierOrder->id,
                'discount_amount' => 10,
                'created_at' => now(),
                'updated_at' => now(),
            ]));
        });

        app(CheckoutService::class)->placeOrder($customer, [
            'address_id' => $address->id,
            'payment_method' => 'cod',
            'idempotency_key' => (string) Str::uuid(),
            'coupon_code' => 'WELCOME10',
        ]);

        $this->assertTrue($blocked, 'Another use was saved while the checkout was checking the coupon.');
        $this->assertSame(1, $coupon->usages()->count());
    }

    public function test_the_per_customer_limit_is_enforced_and_a_cancelled_order_gives_the_use_back(): void
    {
        $this->makeCoupon(['per_customer_limit' => 1]);
        $customer = $this->makeCustomer();

        $this->fillCart($customer);
        $firstOrder = $this->checkout($customer, 'WELCOME10');

        // A second use by the same customer is refused
        $this->fillCart($customer);
        $this->assertCouponRejected($customer, 'WELCOME10');

        // Cancelling the first order releases the use
        app(OrderService::class)->cancelByCustomer($customer, $firstOrder->id);

        $secondOrder = $this->checkout($customer, 'WELCOME10');
        $this->assertEquals(10, $secondOrder->discount_total);
    }

    public function test_the_quote_shows_the_discount(): void
    {
        $this->makeCoupon();
        $customer = $this->makeCustomer();
        $this->fillCart($customer);
        $address = $this->makeAddress($customer);
        Sanctum::actingAs($customer);

        $response = $this->getJson("/api/v1/delivery/quote?address_id={$address->id}&coupon_code=WELCOME10")
            ->assertOk()
            ->assertJsonPath('data.discount.code', 'WELCOME10');

        $this->assertEquals(10, $response->json('data.discount.amount'));
        $this->assertEquals(100 - 10 + $response->json('data.delivery.fee'), $response->json('data.total'));
    }

    public function test_the_quote_refuses_a_bad_coupon(): void
    {
        $customer = $this->makeCustomer();
        $this->fillCart($customer);
        $address = $this->makeAddress($customer);
        Sanctum::actingAs($customer);

        $this->getJson("/api/v1/delivery/quote?address_id={$address->id}&coupon_code=NOPE")
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['coupon_code']);
    }

    // ---- Admin ----

    public function test_a_store_manager_can_create_a_coupon(): void
    {
        Sanctum::actingAs($this->makeStaff('store_manager'));

        $this->postJson('/api/v1/admin/coupons', [
            'code'         => 'summer5',
            'type'         => 'fixed',
            'value'        => 5,
            'min_subtotal' => 20,
        ])
            ->assertCreated()
            ->assertJsonPath('data.code', 'SUMMER5')
            ->assertJsonPath('data.status', 'active');

        $this->assertTrue(AuditLog::where('action', 'coupon.created')->exists());
    }

    public function test_a_customer_cannot_manage_coupons(): void
    {
        Sanctum::actingAs($this->makeCustomer());

        $this->getJson('/api/v1/admin/coupons')->assertForbidden();
        $this->postJson('/api/v1/admin/coupons', ['code' => 'X1X', 'type' => 'fixed', 'value' => 5])->assertForbidden();
    }

    public function test_coupon_validation_works(): void
    {
        $this->makeCoupon();
        Sanctum::actingAs($this->makeStaff('store_manager'));

        // The same code again
        $this->postJson('/api/v1/admin/coupons', ['code' => 'welcome10', 'type' => 'fixed', 'value' => 5])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['code']);

        // A percent above 100
        $this->postJson('/api/v1/admin/coupons', ['code' => 'TOOMUCH', 'type' => 'percent', 'value' => 150])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['value']);

        // The end before the start
        $this->postJson('/api/v1/admin/coupons', [
            'code' => 'BACKWARDS',
            'type' => 'fixed',
            'value' => 5,
            'starts_at' => '2030-02-01',
            'expires_at' => '2030-01-01',
        ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['expires_at']);
    }

    public function test_a_coupon_can_be_edited_but_its_code_stays_the_same(): void
    {
        $coupon = $this->makeCoupon();
        Sanctum::actingAs($this->makeStaff('store_manager'));

        $this->patchJson("/api/v1/admin/coupons/{$coupon->id}", [
            'code'  => 'HACKED',
            'type'  => 'percent',
            'value' => 20,
        ])->assertOk()->assertJsonPath('data.code', 'WELCOME10');

        $this->assertEquals(20, $coupon->fresh()->value);
    }

    public function test_only_an_unused_coupon_can_be_deleted(): void
    {
        $used = $this->makeCoupon();
        $unused = $this->makeCoupon(['code' => 'NEVERUSED']);

        $customer = $this->makeCustomer();
        $this->fillCart($customer);
        $this->checkout($customer, 'WELCOME10');

        Sanctum::actingAs($this->makeStaff('store_manager'));

        $this->deleteJson("/api/v1/admin/coupons/{$used->id}")->assertStatus(409);
        $this->deleteJson("/api/v1/admin/coupons/{$unused->id}")->assertOk();

        $this->assertDatabaseMissing('coupons', ['id' => $unused->id]);
    }
}
