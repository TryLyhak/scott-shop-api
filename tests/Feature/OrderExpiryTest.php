<?php

namespace Tests\Feature;

use App\Models\AttributeValue;
use App\Models\Coupon;
use App\Models\CouponUsage;
use App\Models\LoyaltyAccount;
use App\Models\Order;
use App\Models\OrderStatusHistory;
use App\Models\Payment;
use App\Models\Product;
use App\Models\ProductAttribute;
use App\Models\ProductVariant;
use App\Models\StockMovement;
use App\Services\LoyaltyService;
use App\Services\PaymentVerificationService;
use Illuminate\Database\QueryException;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Testing\PendingCommand;
use Laravel\Sanctum\Sanctum;
use PDOException;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\Concerns\FakesPayWay;
use Tests\TestCase;
use Throwable;

class OrderExpiryTest extends TestCase
{
    use FakesPayWay; // only active in the tests that call fakePayWay()

    // Set this to an error: cancelling $brokenOrderId then fails at its LAST step (the timeline row),
    // after the stock, coupon, points and payment were already changed. Null = everything works.
    private ?Throwable $failure = null;

    private ?int $brokenOrderId = null;

    // An online order whose payment time ran out a minute ago
    private function expiredOnlineOrder(int $quantity = 2, ?int $stock = 100): Order
    {
        $order = $this->placeOrder(
            $this->makeCustomer(),
            $this->makeProduct(['stock_quantity' => $stock]),
            $quantity,
            ['payment_method' => 'khqr']
        );
        $order->update(['payment_expires_at' => now()->subMinute()]);

        return $order;
    }

    public function test_an_unpaid_online_order_is_cancelled_and_its_stock_comes_back(): void
    {
        $order = $this->expiredOnlineOrder(2);
        $product = $order->items()->firstOrFail()->product;
        $this->assertEquals(98, $product->fresh()->stock_quantity);

        $this->artisan('orders:expire-unpaid')
            ->expectsOutputToContain('Cancelled 1 unpaid order(s).')
            ->assertSuccessful();

        $this->assertSame('cancelled', $order->fresh()->status);
        $this->assertSame('cancelled', $order->fresh()->payment_status);
        $this->assertSame('cancelled', $order->payments()->firstOrFail()->status);
        $this->assertEquals(100, $product->fresh()->stock_quantity);

        // The history says why, and no staff member is named
        $entry = $order->statusHistories()->where('to_status', 'cancelled')->firstOrFail();
        $this->assertSame('Payment window expired', $entry->note);
        $this->assertNull($entry->changed_by);
    }

    public function test_running_the_job_again_does_not_restore_the_stock_twice(): void
    {
        $order = $this->expiredOnlineOrder(2);
        $product = $order->items()->firstOrFail()->product;

        $this->artisan('orders:expire-unpaid')->assertSuccessful();
        $this->artisan('orders:expire-unpaid')
            ->expectsOutputToContain('Cancelled 0 unpaid order(s).')
            ->assertSuccessful();

        $this->assertEquals(100, $product->fresh()->stock_quantity);
    }

    public function test_an_order_that_is_not_due_yet_is_left_alone(): void
    {
        $order = $this->expiredOnlineOrder(1);
        $order->update(['payment_expires_at' => now()->addMinutes(5)]);

        $this->artisan('orders:expire-unpaid')
            ->expectsOutputToContain('Cancelled 0 unpaid order(s).')
            ->assertSuccessful();

        $this->assertSame('pending', $order->fresh()->status);
        $this->assertSame('pending', $order->fresh()->payment_status);
    }

    public function test_a_paid_order_is_never_cancelled_by_the_job(): void
    {
        $order = $this->expiredOnlineOrder(1);

        $this->sendConfirmation($this->confirmationPayload($order->payments()->firstOrFail()))->assertOk();

        // Even with a deadline in the past, a paid order stays as it is
        $order->update(['payment_expires_at' => now()->subHour()]);

        $this->artisan('orders:expire-unpaid')
            ->expectsOutputToContain('Cancelled 0 unpaid order(s).')
            ->assertSuccessful();

        $this->assertSame('pending', $order->fresh()->status);
        $this->assertSame('paid', $order->fresh()->payment_status);
    }

    public function test_cash_orders_are_never_cancelled_by_the_job(): void
    {
        $order = $this->placeOrder($this->makeCustomer(), $this->makeProduct());

        // Cash orders have no deadline, but even if one were set, the job ignores them
        $order->update(['payment_expires_at' => now()->subHour()]);

        $this->artisan('orders:expire-unpaid')
            ->expectsOutputToContain('Cancelled 0 unpaid order(s).')
            ->assertSuccessful();

        $this->assertSame('pending', $order->fresh()->status);
    }

    public function test_orders_that_already_changed_are_left_alone_and_stock_is_not_restored_twice(): void
    {
        $customer = $this->makeCustomer();
        $product = $this->makeProduct(['stock_quantity' => 100]);

        $cancelledByStaff = $this->placeOrder($customer, $product, 1, ['payment_method' => 'khqr']);
        $movedForward = $this->placeOrder($customer, $product, 1, ['payment_method' => 'khqr']);
        $this->assertEquals(98, $product->fresh()->stock_quantity);

        // Staff cancelled the first one, so its stock is already back
        Sanctum::actingAs($this->makeStaff('order_staff'));
        $this->patchJson("/api/v1/admin/orders/{$cancelledByStaff->id}/status", ['status' => 'cancelled'])->assertOk();
        $this->assertEquals(99, $product->fresh()->stock_quantity);

        // The second one is no longer pending (an inconsistent state, but the job must not touch it)
        $movedForward->update(['status' => 'confirmed']);

        // Both deadlines are in the past
        Order::query()->update(['payment_expires_at' => now()->subHour()]);

        $this->artisan('orders:expire-unpaid')
            ->expectsOutputToContain('Cancelled 0 unpaid order(s).')
            ->assertSuccessful();

        $this->assertEquals(99, $product->fresh()->stock_quantity);
        $this->assertSame('confirmed', $movedForward->fresh()->status);
    }

    // ---- one failing order (PAY-01) ----

    private function breakCancellingOf(Order $order, ?Throwable $failure = null): void
    {
        $this->brokenOrderId = $order->id;
        $this->failure = $failure ?? new RuntimeException('injected failure');

        OrderStatusHistory::creating(function (OrderStatusHistory $entry) {
            if ($this->failure && $entry->order_id === $this->brokenOrderId && $entry->to_status === 'cancelled') {
                throw $this->failure;
            }
        });
    }

    private function runJob(): PendingCommand
    {
        return $this->artisan('orders:expire-unpaid');
    }

    private function productOf(Order $order): Product
    {
        return $order->items()->firstOrFail()->product;
    }

    private function assertStillReserved(Order $order, int $stock): void
    {
        $this->assertSame('pending', $order->fresh()->status);
        $this->assertSame('pending', $order->fresh()->payment_status);
        $this->assertSame('pending', $order->payments()->firstOrFail()->status);
        $this->assertSame($stock, $this->productOf($order)->stock_quantity);
        $this->assertSame(0, $this->timesRestocked($order));
    }

    private function assertCancelledAndRestockedOnce(Order $order, int $stock): void
    {
        $this->assertSame('cancelled', $order->fresh()->status);
        $this->assertSame($stock, $this->productOf($order)->stock_quantity);
        $this->assertSame(1, $this->timesRestocked($order));
    }

    private function timesRestocked(Order $order): int
    {
        return StockMovement::where('order_id', $order->id)->where('reason', 'order_expired')->count();
    }

    public function test_one_failing_order_does_not_stop_the_orders_after_it(): void
    {
        $broken = $this->expiredOnlineOrder(2);
        $healthy = $this->expiredOnlineOrder(3);
        $this->breakCancellingOf($broken);

        $this->runJob()
            ->expectsOutputToContain('Cancelled 1 unpaid order(s).')
            ->expectsOutputToContain('1 order(s) failed')
            ->assertFailed()
            ->run();

        $this->assertStillReserved($broken, 98);
        $this->assertCancelledAndRestockedOnce($healthy, 100);

        // The cause is fixed: the next run gives the stock back, and later runs never do it again
        $this->failure = null;
        $this->runJob()->assertSuccessful()->run();
        $this->runJob()->assertSuccessful()->run();
        $this->assertCancelledAndRestockedOnce($broken, 100);
        $this->assertCancelledAndRestockedOnce($healthy, 100);
    }

    public function test_a_failed_cancel_changes_no_option_stock_coupon_or_points_until_the_retry(): void
    {
        $customer = $this->makeCustomer();
        app(LoyaltyService::class)->adjust($this->makeStaff('super_admin'), $customer, 500, 'Test points');
        Coupon::create(['code' => 'TEN', 'type' => 'percent', 'value' => 10, 'is_active' => true]);

        // A product sold by size: the stock of size M is what counts
        $product = $this->makeProduct(['price' => 20, 'stock_quantity' => 0, 'has_variants' => true]);
        $size = ProductAttribute::create(['name' => 'Size', 'slug' => 'size']);
        $medium = ProductVariant::create(['product_id' => $product->id, 'sku' => 'EXP-M', 'stock_quantity' => 10, 'is_active' => true]);
        $medium->values()->attach(AttributeValue::create(['attribute_id' => $size->id, 'value' => 'M'])->id);

        $address = $this->makeAddress($customer);
        $customer->cart()->firstOrCreate()->items()->create(['product_id' => $product->id, 'variant_id' => $medium->id, 'quantity' => 2]);
        Sanctum::actingAs($customer);
        $id = $this->postJson('/api/v1/checkout', [
            'address_id' => $address->id,
            'payment_method' => 'khqr',
            'idempotency_key' => 'expiry-test-0123456789',
            'coupon_code' => 'TEN',
            'redeem_points' => 200,
            'expected_total' => 35.5, // 2 x 20, minus 10%, minus 2 (200 points), plus 1.50 delivery
        ])->assertCreated()->json('data.id');
        $order = Order::findOrFail($id);
        $order->update(['payment_expires_at' => now()->subMinute()]);

        $points = fn () => LoyaltyAccount::where('user_id', $customer->id)->value('balance');
        $couponReleasedAt = fn () => CouponUsage::where('order_id', $id)->firstOrFail()->released_at;

        // Failed: exactly as it was before the run
        $this->breakCancellingOf($order);
        $this->runJob()->assertFailed()->run();
        $this->assertSame('pending', $order->fresh()->status);
        $this->assertSame(8, $medium->fresh()->stock_quantity);
        $this->assertSame(0, $this->timesRestocked($order));
        $this->assertNull($couponReleasedAt());
        $this->assertEquals(300, $points());

        // Retried (twice): everything comes back once
        $this->failure = null;
        $this->runJob()->assertSuccessful()->run();
        $this->runJob()->assertSuccessful()->run();
        $this->assertSame('cancelled', $order->fresh()->status);
        $this->assertSame(10, $medium->fresh()->stock_quantity);
        $this->assertSame(0, $product->fresh()->stock_quantity);
        $this->assertSame(1, $this->timesRestocked($order));
        $this->assertNotNull($couponReleasedAt());
        $this->assertEquals(500, $points());
    }

    public function test_the_log_names_the_failed_order_and_the_error_but_no_secrets(): void
    {
        config([
            'payments.payway.merchant_id' => 'merchant-ec000999',
            'payments.payway.api_key' => 'short-api-key',
            'payments.payway.callback_key' => 'short-callback-key',
            'payments.sandbox_secret' => 'short-sandbox-secret',
        ]);
        $signature = base64_encode(hash_hmac('sha512', 'body', 'key', true));
        $order = $this->expiredOnlineOrder();
        $this->breakCancellingOf($order, new RuntimeException(
            'Provider broke: merchant-ec000999 short-api-key short-callback-key short-sandbox-secret '
            ."{$signature} token=abc123 \"hash\":\"xyz789\" Authorization: Bearer qwe456"
        ));

        $logged = $this->logOf(fn () => $this->runJob()->assertFailed()->run());

        $this->assertStringContainsString((string) $order->id, $logged[0]->message);
        $this->assertSame($order->id, $logged[0]->context['order_id']);
        $this->assertStringContainsString('Provider broke', $logged[0]->context['error']);
        $all = $logged[0]->message.json_encode($logged[0]->context, JSON_UNESCAPED_SLASHES);
        foreach (['ec000999', 'short-api-key', 'short-callback-key', 'short-sandbox-secret', $signature, 'abc123', 'xyz789', 'qwe456'] as $secret) {
            $this->assertStringNotContainsString($secret, $all);
        }
    }

    public function test_a_database_error_is_logged_without_the_values_of_the_query(): void
    {
        $order = $this->expiredOnlineOrder();
        $this->breakCancellingOf($order, new QueryException(
            'mysql', 'update payments set qr_payload = ?', ['private-qr'], new PDOException('Deadlock found')
        ));

        $logged = $this->logOf(fn () => $this->runJob()->assertFailed()->run());

        $this->assertStringContainsString('Deadlock found', $logged[0]->context['error']);
        $this->assertStringNotContainsString('private-qr', json_encode($logged[0]->context));
    }

    /** @return array<int, MessageLogged> the error entries written while $run ran (exactly one is expected) */
    private function logOf(callable $run): array
    {
        $entries = [];
        Event::listen(MessageLogged::class, function (MessageLogged $entry) use (&$entries) {
            if ($entry->level === 'error') {
                $entries[] = $entry;
            }
        });
        $run();
        $this->assertCount(1, $entries);

        return $entries;
    }

    // ---- the PayWay check fails ----

    public function test_a_crash_in_the_payment_check_never_cancels_the_order(): void
    {
        $broken = $this->expiredOnlineOrder(2);
        $healthy = $this->expiredOnlineOrder(3);
        $this->mock(PaymentVerificationService::class)
            ->shouldReceive('readyToExpire')
            ->andReturnUsing(fn (Payment $payment) => $payment->order_id === $broken->id
                ? throw new RuntimeException('check crashed')
                : true);

        $this->runJob()->assertFailed()->run();
        $this->assertStillReserved($broken, 98);
        $this->assertCancelledAndRestockedOnce($healthy, 100);

        // Still waiting hours later
        $this->travel(5)->hours();
        $this->runJob()->assertFailed()->run();
        $this->assertStillReserved($broken, 98);
    }

    /** @return array<string, array{0: string}> */
    public static function brokenPayWayAnswers(): array
    {
        return ['timeout' => ['timeout'], 'server error' => ['HTTP 500']];
    }

    // PayWay gives no clear answer (to "close" and to "check"): the order keeps waiting.
    // This is the first hour after the deadline; for later, see PayWayPaymentTest ("but not forever").
    #[DataProvider('brokenPayWayAnswers')]
    public function test_an_order_waits_while_payway_fails_and_is_cancelled_after_a_clear_not_paid(string $problem): void
    {
        [$order, $payWayWorks] = $this->orderWhilePayWayFails($problem);

        $payWayWorks();
        $this->payWaySays('CANCELLED', (float) $order->total, statusCode: 7);
        $this->runJob()->assertSuccessful()->run();
        $this->runJob()->assertSuccessful()->run();
        $this->assertCancelledAndRestockedOnce($order, 100);
    }

    #[DataProvider('brokenPayWayAnswers')]
    public function test_an_order_paid_while_payway_was_failing_is_kept(string $problem): void
    {
        [$order, $payWayWorks] = $this->orderWhilePayWayFails($problem);

        $payWayWorks();
        $this->payWaySays('APPROVED', (float) $order->total);
        $this->runJob()->assertSuccessful()->run();
        $this->assertSame('pending', $order->fresh()->status);
        $this->assertSame('paid', $order->fresh()->payment_status);
        $this->assertSame(99, $this->productOf($order)->stock_quantity);
        $this->assertSame(0, $this->timesRestocked($order));
    }

    /** @return array{0: Order, 1: callable} the order, and a function that makes PayWay work again */
    private function orderWhilePayWayFails(string $problem): array
    {
        $this->fakePayWay();
        $order = $this->onlineOrder('aba');
        $order->update(['payment_expires_at' => now()->subMinute()]);

        $failing = true;
        Http::fake(function () use (&$failing, $problem) {
            if ($failing && $problem === 'timeout') {
                throw new ConnectionException('timeout');
            }
        });
        $closeAnswer = $this->closeAnswer;
        if ($problem !== 'timeout') {
            $this->checkAnswer = $this->closeAnswer = [['message' => 'Server Error'], 500];
        }

        $this->runJob()->assertSuccessful()->run();
        $this->assertStillReserved($order, 99);
        $this->travel(50)->minutes();
        $this->runJob()->assertSuccessful()->run();
        $this->assertStillReserved($order, 99);

        return [$order, function () use (&$failing, $closeAnswer) {
            $failing = false;
            $this->closeAnswer = $closeAnswer;
        }];
    }

    // ---- a long run (PAY-02) ----

    public function test_a_run_stops_after_five_minutes_and_the_next_run_does_the_rest(): void
    {
        $first = $this->expiredOnlineOrder(2);
        $second = $this->expiredOnlineOrder(3);

        // Handling the first order takes 6 minutes
        OrderStatusHistory::creating(function (OrderStatusHistory $entry) use ($first) {
            if ($entry->order_id === $first->id) {
                $this->travel(6)->minutes();
            }
        });

        $this->runJob()->expectsOutputToContain('Cancelled 1 unpaid order(s).')->assertSuccessful()->run();
        $this->assertCancelledAndRestockedOnce($first, 100);
        $this->assertStillReserved($second, 97);

        $this->runJob()->expectsOutputToContain('Cancelled 1 unpaid order(s).')->assertSuccessful()->run();
        $this->assertCancelledAndRestockedOnce($first, 100);
        $this->assertCancelledAndRestockedOnce($second, 100);
    }

    // ---- "close" works, but "was it paid?" gets no clear answer ----

    /** @return array<string, array{0: array{0: array<string, mixed>, 1: int}|null}> null = timeout */
    public static function unclearCheckAnswers(): array
    {
        $ok = ['code' => '00', 'message' => 'Success!'];

        return [
            'timeout' => [null],
            'HTTP 500' => [[['message' => 'Server Error'], 500]],
            'an empty answer' => [[[], 200]],
            'another error code' => [[['status' => ['code' => 1, 'message' => 'Wrong hash']], 200]],
            'no payment status' => [[['data' => ['total_amount' => 11.5], 'status' => $ok], 200]],
            'approved, but with an error code' => [[['data' => ['payment_status' => 'APPROVED', 'payment_status_code' => 5], 'status' => $ok], 200]],
            'an answer about another payment' => [[['data' => ['payment_status' => 'CANCELLED', 'tran_id' => 'OTHER'], 'status' => $ok], 200]],
        ];
    }

    /** @param  array{0: array<string, mixed>, 1: int}|null  $answer */
    #[DataProvider('unclearCheckAnswers')]
    public function test_a_closed_payment_without_a_clear_check_answer_keeps_the_order_waiting(?array $answer): void
    {
        $order = $this->waitingAbaOrder($answer);

        $this->runJob()->expectsOutputToContain('Cancelled 0 unpaid order(s).')->assertSuccessful()->run();
        $this->assertStillReserved($order, 99);

        // Tried again a minute later. The customer HAD paid just before the close: the order is kept.
        $this->travel(1)->minutes();
        $this->checkFails = [];
        $this->payWaySays('APPROVED', (float) $order->total);
        $this->runJob()->assertSuccessful()->run();
        $this->assertSame('pending', $order->fresh()->status);
        $this->assertSame('paid', $order->fresh()->payment_status);
        $this->assertSame(99, $this->productOf($order)->stock_quantity);
    }

    // PayWay may refuse to close a payment twice: the first close still counts
    public function test_not_found_after_an_earlier_close_cancels_the_order_on_the_retry(): void
    {
        $order = $this->waitingAbaOrder(null);
        $this->runJob()->assertSuccessful()->run();
        $this->assertStillReserved($order, 99);

        $this->travel(1)->minutes();
        $this->checkFails = []; // the pretend PayWay now answers "6 tran_id not found"
        $this->closeAnswer = [['status' => ['code' => 9, 'message' => 'Already closed']], 200];
        $this->runJob()->assertSuccessful()->run();
        $this->runJob()->assertSuccessful()->run();
        $this->assertCancelledAndRestockedOnce($order, 100);
    }

    public function test_not_found_without_any_successful_close_keeps_the_order_waiting(): void
    {
        $this->fakePayWay();
        $order = $this->onlineOrder('aba');
        $order->update(['payment_expires_at' => now()->subMinute()]);
        $this->closeAnswer = [['status' => ['code' => 9, 'message' => 'Not closed']], 200];

        $this->runJob()->assertSuccessful()->run();
        $this->assertStillReserved($order, 99);
    }

    // ---- waiting orders never block the ones behind them ----

    public function test_several_waiting_orders_do_not_block_an_unpaid_order_behind_them(): void
    {
        $waiting = [$this->waitingAbaOrder(null), $this->waitingAbaOrder(null), $this->waitingAbaOrder(null)];
        $unpaid = $this->expiredAbaOrder();

        $this->runJob()->expectsOutputToContain('Cancelled 1 unpaid order(s).')->assertSuccessful()->run();

        $this->assertCancelledAndRestockedOnce($unpaid, 100);
        foreach ($waiting as $order) {
            $this->assertStillReserved($order, 99);
        }
    }

    public function test_slow_waiting_orders_do_not_use_up_the_time_of_every_run(): void
    {
        // Each of these keeps PayWay busy for 2 minutes: three of them fill a whole run
        $slow = [$this->waitingAbaOrder(null), $this->waitingAbaOrder(null), $this->waitingAbaOrder(null)];
        $this->slowMinutes = 2;
        $unpaid = $this->expiredAbaOrder();

        $this->runJob()->expectsOutputToContain('Cancelled 0 unpaid order(s).')->assertSuccessful()->run();
        $this->assertStillReserved($unpaid, 99); // not reached

        // The order page keeps asking PayWay: that must not move the order to the back of the queue
        $this->checkNow($unpaid);

        // Next run: the order that was not tried yet goes first
        $this->runJob()->expectsOutputToContain('Cancelled 1 unpaid order(s).')->assertSuccessful()->run();
        $this->assertCancelledAndRestockedOnce($unpaid, 100);

        // A new order also goes before the ones that were already tried, in the same run
        $new = $this->expiredAbaOrder();
        $this->runJob()->expectsOutputToContain('Cancelled 1 unpaid order(s).')->assertSuccessful()->run();
        $this->assertCancelledAndRestockedOnce($new, 100);

        foreach ($slow as $order) {
            $this->assertStillReserved($order, 99);
        }
    }

    /** @var array<string, array{0: array<string, mixed>, 1: int}|null> merchant reference => its bad answer */
    private array $checkFails = [];

    private int $slowMinutes = 0;

    // An unpaid ABA order whose time ran out. The pretend PayWay does not know its payment ("not found").
    private function expiredAbaOrder(): Order
    {
        if (! isset($this->closeAnswer)) {
            $this->fakePayWayWithBadChecks();
        }
        $order = $this->onlineOrder('aba');
        $order->update(['payment_expires_at' => now()->subMinute()]);

        return $order;
    }

    /**
     * An expired order: PayWay closes its payment, but "was it paid?" gets this bad answer (null = timeout)
     *
     * @param  array{0: array<string, mixed>, 1: int}|null  $answer
     */
    private function waitingAbaOrder(?array $answer): Order
    {
        $order = $this->expiredAbaOrder();
        $this->checkFails[$order->payments()->firstOrFail()->merchant_reference] = $answer;

        return $order;
    }

    // The pretend PayWay, but the payments in $checkFails get their bad answer (after $slowMinutes).
    // Laravel uses the first fake that answers, so the bad answers come first.
    private function fakePayWayWithBadChecks(): void
    {
        Http::fake(function (Request $request) {
            if (! str_ends_with($request->url(), '/check-transaction-2') || ! array_key_exists($request['tran_id'], $this->checkFails)) {
                return null;
            }

            $this->travel($this->slowMinutes)->minutes();
            $answer = $this->checkFails[$request['tran_id']];

            return $answer === null ? throw new ConnectionException('timeout') : Http::response(...$answer);
        });
        $this->fakePayWay();
    }
}
