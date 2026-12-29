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
use PHPUnit\Framework\Attributes\DataProvider;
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

        [$order] = app(CheckoutService::class)->placeOrder($customer, $this->withExpectedTotal($customer, $data));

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
            'expected_total' => 90, // 2 x 50 minus 10%, free delivery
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
            'expected_total' => 90, // 2 x 50 minus 10%, free delivery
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
            'expected_total' => 90, // 2 x 50 minus 10%, free delivery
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

    // ---- Admin: coupon dates are saved in UTC ----

    // PATCH always needs the type and the value
    private function editCoupon(Coupon $coupon, array $dates, array $headers = [])
    {
        return $this->patchJson("/api/v1/admin/coupons/{$coupon->id}", ['type' => 'percent', 'value' => 10] + $dates, $headers);
    }

    private function savedDate(Coupon $coupon, string $field): ?string
    {
        return $coupon->fresh()->{$field}?->format('Y-m-d H:i:s');
    }

    public function test_a_new_coupon_with_phnom_penh_times_is_saved_in_utc(): void
    {
        Sanctum::actingAs($this->makeStaff('store_manager'));

        // 09:00 and 23:00 in Phnom Penh = 02:00 and 16:00 UTC
        $this->postJson('/api/v1/admin/coupons', [
            'code' => 'OFFSET', 'type' => 'fixed', 'value' => 5,
            'starts_at' => '2027-01-01T09:00:00+07:00',
            'expires_at' => '2027-01-31T23:00:00+07:00',
        ])
            ->assertCreated()
            ->assertJsonPath('data.starts_at', '2027-01-01T02:00:00+00:00')
            ->assertJsonPath('data.expires_at', '2027-01-31T16:00:00+00:00');

        $coupon = Coupon::where('code', 'OFFSET')->firstOrFail();
        $this->assertSame('2027-01-01 02:00:00', $this->savedDate($coupon, 'starts_at'));
        $this->assertSame('2027-01-31 16:00:00', $this->savedDate($coupon, 'expires_at'));
    }

    public function test_editing_with_phnom_penh_times_saves_utc_and_logs_the_real_change(): void
    {
        $coupon = $this->makeCoupon(['expires_at' => '2027-01-31 16:00:00']);
        Sanctum::actingAs($this->makeStaff('store_manager'));

        // The same moment, written in Phnom Penh time: nothing changed, so nothing is logged
        $this->editCoupon($coupon, ['expires_at' => '2027-01-31T23:00:00+07:00'])->assertOk();
        $this->assertSame('2027-01-31 16:00:00', $this->savedDate($coupon, 'expires_at'));
        $this->assertFalse(AuditLog::where('action', 'coupon.updated')->exists());

        $this->editCoupon($coupon, ['expires_at' => '2027-02-01T23:00:00+07:00'])->assertOk();
        $this->assertSame('2027-02-01 16:00:00', $this->savedDate($coupon, 'expires_at'));
        $log = AuditLog::where('action', 'coupon.updated')->sole();
        $this->assertEquals(
            ['expires_at' => ['from' => '2027-01-31T16:00:00+00:00', 'to' => '2027-02-01T16:00:00+00:00']],
            $log->metadata['changes'],
        );
    }

    public function test_a_coupon_saved_with_an_offset_ends_at_the_right_minute(): void
    {
        Sanctum::actingAs($this->makeStaff('store_manager'));
        $this->postJson('/api/v1/admin/coupons', [
            'code' => 'OFFSET', 'type' => 'fixed', 'value' => 5, 'expires_at' => '2027-01-31T23:00:00+07:00',
        ])->assertCreated();

        $customer = $this->makeCustomer();
        $this->fillCart($customer);

        $this->travelTo('2027-01-31 16:01:00');
        $this->assertCouponRejected($customer, 'OFFSET');

        $this->travelTo('2027-01-31 15:59:00');
        $this->assertSame('OFFSET', $this->checkout($customer, 'OFFSET')->coupon_code);
    }

    /** @return array<string, array{0: ?string, 1: ?string}> what is sent, what is saved */
    public static function datesThatNeedNoChange(): array
    {
        return [
            'UTC, as the web app sends it' => ['2027-01-31T16:00:00.000Z', '2027-01-31 16:00:00'],
            'no offset counts as UTC' => ['2027-01-31T16:00', '2027-01-31 16:00:00'],
            'empty = no end' => [null, null],
        ];
    }

    #[DataProvider('datesThatNeedNoChange')]
    public function test_utc_and_empty_coupon_dates_are_saved_as_they_are(?string $sent, ?string $saved): void
    {
        $coupon = $this->makeCoupon(['expires_at' => '2027-06-01 00:00:00']);
        Sanctum::actingAs($this->makeStaff('store_manager'));

        $this->editCoupon($coupon, ['expires_at' => $sent])->assertOk();

        $this->assertSame($saved, $this->savedDate($coupon, 'expires_at'));
    }

    // ---- Admin: an edit with only one date is compared with the saved other date ----

    /** @return array<string, array{0: array<string, string>}> the saved coupon runs from 10 to 20 January, 00:00 UTC */
    public static function editsThatEndBeforeTheStart(): array
    {
        return [
            'only the end, before the saved start' => [['expires_at' => '2027-01-09T00:00:00Z']],
            'only the end, equal to the saved start' => [['expires_at' => '2027-01-10T00:00:00Z']],
            'only the start, after the saved end' => [['starts_at' => '2027-01-21T00:00:00Z']],
            // 05:00 in Phnom Penh is 22:00 UTC the day BEFORE the saved start
            'only the end, too early because of its offset' => [['expires_at' => '2027-01-10T05:00:00+07:00']],
        ];
    }

    #[DataProvider('editsThatEndBeforeTheStart')]
    public function test_an_edit_with_one_date_cannot_make_a_coupon_end_before_it_starts(array $dates): void
    {
        $coupon = $this->makeCoupon(['starts_at' => '2027-01-10 00:00:00', 'expires_at' => '2027-01-20 00:00:00']);
        Sanctum::actingAs($this->makeStaff('store_manager'));

        $this->editCoupon($coupon, $dates)
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['expires_at' => 'The end date must be after the start date.']);
        $this->editCoupon($coupon, $dates, ['Accept-Language' => 'km'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['expires_at' => 'កាលបរិច្ឆេទបញ្ចប់ត្រូវតែនៅក្រោយកាលបរិច្ឆេទចាប់ផ្តើម។']);

        // Nothing was saved or logged
        $this->assertSame('2027-01-10 00:00:00', $this->savedDate($coupon, 'starts_at'));
        $this->assertSame('2027-01-20 00:00:00', $this->savedDate($coupon, 'expires_at'));
        $this->assertFalse(AuditLog::where('action', 'coupon.updated')->exists());
    }

    public function test_two_dates_in_the_wrong_order_are_refused_in_the_readers_language(): void
    {
        $coupon = $this->makeCoupon();
        Sanctum::actingAs($this->makeStaff('store_manager'));
        $dates = ['starts_at' => '2027-02-01T00:00:00Z', 'expires_at' => '2027-01-01T00:00:00Z'];
        $new = ['code' => 'BACKWARDS', 'type' => 'fixed', 'value' => 5] + $dates;

        $messages = [
            'en' => 'The end date must be after the start date.',
            'km' => 'កាលបរិច្ឆេទបញ្ចប់ត្រូវតែនៅក្រោយកាលបរិច្ឆេទចាប់ផ្តើម។',
        ];
        foreach ($messages as $language => $message) {
            $this->postJson('/api/v1/admin/coupons', $new, ['Accept-Language' => $language])
                ->assertUnprocessable()->assertJsonValidationErrors(['expires_at' => $message]);
            $this->editCoupon($coupon, $dates, ['Accept-Language' => $language])
                ->assertUnprocessable()->assertJsonValidationErrors(['expires_at' => $message]);
        }

        $this->assertDatabaseMissing('coupons', ['code' => 'BACKWARDS']);
        $this->assertNull($this->savedDate($coupon, 'expires_at'));
    }

    public function test_an_edit_with_one_good_date_or_a_removed_date_is_saved(): void
    {
        $coupon = $this->makeCoupon(['starts_at' => '2027-01-10 00:00:00', 'expires_at' => '2027-01-20 00:00:00']);
        Sanctum::actingAs($this->makeStaff('store_manager'));

        $this->editCoupon($coupon, ['expires_at' => '2027-01-11T00:00:00Z'])->assertOk();
        $this->assertSame('2027-01-11 00:00:00', $this->savedDate($coupon, 'expires_at'));

        // Without a start, any end is fine (and the other way round)
        $this->editCoupon($coupon, ['starts_at' => null])->assertOk();
        $this->editCoupon($coupon, ['expires_at' => '2027-01-05T00:00:00Z'])->assertOk();
        $this->assertNull($this->savedDate($coupon, 'starts_at'));
        $this->assertSame('2027-01-05 00:00:00', $this->savedDate($coupon, 'expires_at'));
    }

    // An old coupon with wrong dates can still be changed (e.g. switched off) when no date is sent
    public function test_an_edit_without_dates_does_not_check_the_saved_dates(): void
    {
        $coupon = $this->makeCoupon(['starts_at' => '2027-01-20 00:00:00', 'expires_at' => '2027-01-10 00:00:00']);
        Sanctum::actingAs($this->makeStaff('store_manager'));

        $this->editCoupon($coupon, ['is_active' => false])->assertOk();

        $this->assertFalse($coupon->fresh()->is_active);
    }
}
