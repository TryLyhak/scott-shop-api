<?php

namespace Tests\Feature;

use App\Models\AuditLog;
use App\Models\Coupon;
use App\Models\CouponUsage;
use App\Models\Order;
use App\Models\Product;
use App\Models\Refund;
use App\Models\StockMovement;
use App\Models\User;
use App\Services\LoyaltyService;
use App\Services\OrderService;
use App\Services\RefundService;
use Illuminate\Database\QueryException;
use Illuminate\Testing\TestResponse;
use Illuminate\Validation\ValidationException;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class RefundTest extends TestCase
{
    // An online (KHQR) order, paid through the signed sandbox confirmation
    private function paidOnlineOrder(?User $customer = null, ?Product $product = null, int $quantity = 2, array $overrides = []): Order
    {
        $order = $this->placeOrder(
            $customer ?? $this->makeCustomer(),
            $product ?? $this->makeProduct(['price' => 10, 'stock_quantity' => 20]),
            $quantity,
            ['payment_method' => 'khqr'] + $overrides,
        );
        $this->sendConfirmation($this->confirmationPayload($order->payments()->firstOrFail()))->assertOk();

        return $order->fresh();
    }

    // Moves an order through the statuses as staff would
    private function moveTo(Order $order, string ...$statuses): Order
    {
        $staff = $this->makeStaff('store_manager');
        foreach ($statuses as $status) {
            app(OrderService::class)->changeStatus($staff, $order->id, $status, null);
        }

        return $order->fresh();
    }

    private function refund(Order $order, array $body = [], ?User $staff = null): TestResponse
    {
        Sanctum::actingAs($staff ?? $this->makeStaff('store_manager'));
        $payment = $order->payments()->firstOrFail();

        return $this->postJson("/api/v1/admin/payments/{$payment->id}/refund", $body + ['reason' => 'Customer asked']);
    }

    private function complete(Order $order, array $body = []): TestResponse
    {
        Sanctum::actingAs($this->makeStaff('store_manager'));
        $payment = $order->payments()->firstOrFail();

        return $this->postJson("/api/v1/admin/payments/{$payment->id}/refund/complete", $body);
    }

    // How many items came back to stock through a refund for this order
    private function refundRestocked(Order $order): int
    {
        return (int) StockMovement::where('order_id', $order->id)->where('reason', 'refund_restock')->sum('change');
    }

    public function test_a_paid_order_not_yet_shipped_is_cancelled_and_its_stock_comes_back(): void
    {
        $product = $this->makeProduct(['price' => 10, 'stock_quantity' => 20]);
        $order = $this->paidOnlineOrder(product: $product);
        $this->assertSame(18, $product->fresh()->stock_quantity);

        $this->refund($order, ['restock' => false]) // ignored: before shipping the stock always comes back
            ->assertCreated()
            ->assertJsonPath('message', 'Refund done.')
            ->assertJsonPath('data.status', 'cancelled')
            ->assertJsonPath('data.payment_status', 'refunded')
            ->assertJsonPath('data.payments.0.refund.status', 'completed')
            ->assertJsonPath('data.payments.0.refund.channel', 'simulated')
            ->assertJsonPath('data.payments.0.refund.restocked', true)
            ->assertJsonPath('data.payments.0.can_refund', false)
            ->assertJsonPath('data.refund_plan', null);

        $this->assertSame(20, $product->fresh()->stock_quantity);
        $this->assertSame(2, $this->refundRestocked($order));
        $this->assertSame('refunded', $order->payments()->first()->status);
        $this->assertDatabaseHas('order_status_histories', [
            'order_id' => $order->id, 'from_status' => 'pending', 'to_status' => 'cancelled', 'note' => 'Refund: Customer asked',
        ]);

        $refund = Refund::firstOrFail();
        $this->assertEquals($order->total, $refund->amount); // always the full payment, delivery included
        $this->assertSame('Customer asked', $refund->reason);
    }

    public function test_a_shipped_order_is_returned_and_restocked_by_default(): void
    {
        $product = $this->makeProduct(['price' => 10, 'stock_quantity' => 20]);
        $order = $this->moveTo($this->paidOnlineOrder(product: $product), 'confirmed', 'processing', 'ready_to_ship', 'shipped');

        $this->refund($order)
            ->assertCreated()
            ->assertJsonPath('data.status', 'returned')
            ->assertJsonPath('data.payments.0.refund.restocked', true);

        $this->assertSame(20, $product->fresh()->stock_quantity);
    }

    public function test_a_shipped_order_can_be_refunded_without_restocking(): void
    {
        $product = $this->makeProduct(['price' => 10, 'stock_quantity' => 20]);
        $order = $this->moveTo($this->paidOnlineOrder(product: $product), 'confirmed', 'processing', 'ready_to_ship', 'shipped');

        $this->refund($order, ['restock' => false])->assertCreated();

        $this->assertSame(18, $product->fresh()->stock_quantity);
        $this->assertSame(0, $this->refundRestocked($order));
    }

    public function test_a_delivered_order_is_not_restocked_by_default_and_its_points_are_settled(): void
    {
        $customer = $this->makeCustomer();
        app(LoyaltyService::class)->adjust($this->makeStaff('super_admin'), $customer, 1000, 'Test points');
        $product = $this->makeProduct(['price' => 10, 'stock_quantity' => 20]);

        // $20 of goods, 500 points used ($5 off)
        $order = $this->paidOnlineOrder($customer, $product, 2, ['redeem_points' => 500]);
        $order = $this->moveTo($order, 'confirmed', 'processing', 'ready_to_ship', 'shipped', 'delivered');
        $earned = (int) $order->loyaltyTransactions()->where('type', 'earned')->value('points');
        $this->assertGreaterThan(0, $earned);
        $balanceBefore = app(LoyaltyService::class)->balanceOf($customer);

        $this->refund($order)
            ->assertCreated()
            ->assertJsonPath('data.status', 'returned')
            ->assertJsonPath('data.payments.0.refund.restocked', false);

        $this->assertSame(18, $product->fresh()->stock_quantity);
        // The 500 points used come back and the points earned are taken back
        $this->assertSame($balanceBefore + 500 - $earned, app(LoyaltyService::class)->balanceOf($customer));
    }

    public function test_a_delivered_order_can_be_restocked_when_staff_choose_it(): void
    {
        $product = $this->makeProduct(['price' => 10, 'stock_quantity' => 20]);
        $order = $this->moveTo($this->paidOnlineOrder(product: $product), 'confirmed', 'processing', 'ready_to_ship', 'shipped', 'delivered');

        $this->refund($order, ['restock' => true])->assertCreated();

        $this->assertSame(20, $product->fresh()->stock_quantity);
    }

    public function test_a_full_refund_frees_the_coupon_even_after_delivery(): void
    {
        Coupon::create(['code' => 'TEN', 'type' => 'percent', 'value' => 10, 'is_active' => true]);
        $order = $this->paidOnlineOrder(overrides: ['coupon_code' => 'TEN']);
        $order = $this->moveTo($order, 'confirmed', 'processing', 'ready_to_ship', 'shipped', 'delivered');
        $this->assertNull(CouponUsage::where('order_id', $order->id)->value('released_at'));

        $this->refund($order)->assertCreated();

        $this->assertNotNull(CouponUsage::where('order_id', $order->id)->value('released_at'));
    }

    public function test_cash_on_delivery_is_handed_back_in_cash(): void
    {
        $order = $this->placeOrder($this->makeCustomer(), $this->makeProduct(['price' => 10]), 1);
        $order = $this->moveTo($order, 'confirmed', 'processing', 'ready_to_ship', 'shipped', 'delivered');
        app(OrderService::class)->recordCodPayment($this->makeStaff('store_manager'), $order->id, (float) $order->total, null);

        $this->refund($order->fresh())
            ->assertCreated()
            ->assertJsonPath('data.status', 'returned')
            ->assertJsonPath('data.payment_status', 'refunded')
            ->assertJsonPath('data.payments.0.refund.channel', 'cash')
            ->assertJsonPath('data.payments.0.refund.status', 'completed');
    }

    public function test_an_order_returned_without_a_refund_can_still_be_refunded_later(): void
    {
        $product = $this->makeProduct(['price' => 10, 'stock_quantity' => 20]);
        $order = $this->moveTo($this->paidOnlineOrder(product: $product), 'confirmed', 'processing', 'ready_to_ship', 'shipped', 'returned');

        // A plain return keeps working as before: the money is not touched
        $this->assertSame('paid', $order->payment_status);
        $historyRows = $order->statusHistories()->count();

        $this->refund($order, ['restock' => true])
            ->assertCreated()
            ->assertJsonPath('data.status', 'returned')
            ->assertJsonPath('data.payment_status', 'refunded');

        $this->assertSame(20, $product->fresh()->stock_quantity);
        $this->assertSame($historyRows, $order->statusHistories()->count()); // the status did not change
    }

    public function test_a_payway_refund_waits_until_staff_mark_it_as_sent(): void
    {
        $customer = $this->makeCustomer();
        $order = $this->paidOnlineOrder($customer);
        $order->payments()->update(['gateway' => 'payway']); // pretend it was a real PayWay payment

        $this->refund($order)
            ->assertCreated()
            ->assertJsonPath('message', 'Refund approved. Send it in the PayWay portal, then mark it as sent.')
            ->assertJsonPath('data.payment_status', 'refund_pending')
            ->assertJsonPath('data.payments.0.status', 'refund_pending')
            ->assertJsonPath('data.payments.0.refund.status', 'awaiting_manual')
            ->assertJsonPath('data.payments.0.refund.channel', 'payway_manual')
            ->assertJsonPath('data.payments.0.refund.completed_at', null);

        // The customer is told it is approved: not that the money is back
        $this->assertSame(1, $customer->notifications()->where('type', 'refund.approved')->count());
        $this->assertSame(0, $customer->notifications()->where('type', 'refund.completed')->count());

        $this->complete($order, ['portal_reference' => 'PW-REF-123', 'note' => 'Sent from the portal'])
            ->assertOk()
            ->assertJsonPath('data.payment_status', 'refunded')
            ->assertJsonPath('data.payments.0.status', 'refunded')
            ->assertJsonPath('data.payments.0.refund.status', 'completed')
            ->assertJsonPath('data.payments.0.refund.portal_reference', 'PW-REF-123');

        $this->assertSame(1, $customer->notifications()->where('type', 'refund.completed')->count());
        $this->assertSame(1, AuditLog::where('action', 'payment.refund_completed')->count());

        // Marking it as sent a second time changes nothing
        $this->complete($order)->assertUnprocessable()->assertJsonPath('errors.payment.0', 'This refund was already marked as sent.');
        $this->assertSame(1, AuditLog::where('action', 'payment.refund_completed')->count());
    }

    public function test_a_refund_that_is_already_done_cannot_be_marked_as_sent(): void
    {
        $order = $this->paidOnlineOrder();
        $this->refund($order)->assertCreated();

        $this->complete($order)->assertUnprocessable()->assertJsonValidationErrors('payment');
    }

    public function test_the_same_refund_twice_refunds_and_restocks_only_once(): void
    {
        $customer = $this->makeCustomer();
        $product = $this->makeProduct(['price' => 10, 'stock_quantity' => 20]);
        $order = $this->paidOnlineOrder($customer, $product);

        $this->refund($order)->assertCreated();
        $this->refund($order)->assertUnprocessable()->assertJsonPath('errors.payment.0', 'This payment was already refunded.');

        $this->assertSame(1, Refund::count());
        $this->assertSame(20, $product->fresh()->stock_quantity);
        $this->assertSame(2, $this->refundRestocked($order));
        $this->assertSame(1, AuditLog::where('action', 'payment.refunded')->count());
        $this->assertSame(1, $customer->notifications()->where('type', 'refund.completed')->count());
    }

    public function test_the_database_itself_refuses_a_second_refund_of_one_payment(): void
    {
        // The last guard if two requests ever got past the locks at the same moment
        $order = $this->paidOnlineOrder();
        $this->refund($order)->assertCreated();

        $this->expectException(QueryException::class);
        Refund::create(Refund::firstOrFail()->only(['payment_id', 'order_id', 'amount', 'channel', 'status', 'reason']));
    }

    public function test_a_second_request_waiting_on_the_lock_sees_the_first_refund(): void
    {
        // Two staff press Refund at the same moment: the second one waits for the row lock,
        // then reads the state the first one left. We replay that second step here.
        $product = $this->makeProduct(['price' => 10, 'stock_quantity' => 20]);
        $order = $this->paidOnlineOrder(product: $product);
        $payment = $order->payments()->firstOrFail();
        $service = app(RefundService::class);

        $service->refund($this->makeStaff('store_manager'), $payment->id, 'First', null);

        try {
            $service->refund($this->makeStaff('super_admin'), $payment->id, 'Second', null);
            $this->fail('The second refund should be refused.');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('payment', $e->errors());
        }

        $this->assertSame(1, Refund::count());
        $this->assertSame('First', Refund::firstOrFail()->reason);
        $this->assertSame(20, $product->fresh()->stock_quantity);
    }

    public function test_items_already_put_back_by_a_refund_are_never_put_back_again(): void
    {
        $product = $this->makeProduct(['price' => 10, 'stock_quantity' => 20]);
        $order = $this->moveTo($this->paidOnlineOrder(product: $product), 'confirmed', 'processing', 'ready_to_ship', 'shipped');
        // As if an earlier refund had already put the items back
        StockMovement::create([
            'product_id' => $product->id, 'change' => 0, 'quantity_before' => 18, 'quantity_after' => 18,
            'reason' => 'refund_restock', 'order_id' => $order->id,
        ]);

        $this->refund($order, ['restock' => true])
            ->assertCreated()
            ->assertJsonPath('data.payments.0.refund.restocked', false);

        $this->assertSame(18, $product->fresh()->stock_quantity);
    }

    public function test_an_unpaid_order_is_never_refunded(): void
    {
        $order = $this->placeOrder($this->makeCustomer(), $this->makeProduct(), 1, ['payment_method' => 'khqr']);

        $this->refund($order)->assertUnprocessable()->assertJsonPath('errors.payment.0', 'Only a paid payment can be refunded.');

        $this->assertSame(0, Refund::count());
        $this->assertSame('pending', $order->fresh()->status);
    }

    public function test_the_refund_needs_a_reason(): void
    {
        $order = $this->paidOnlineOrder();
        Sanctum::actingAs($this->makeStaff('store_manager'));
        $payment = $order->payments()->firstOrFail();

        $this->postJson("/api/v1/admin/payments/{$payment->id}/refund", ['reason' => ' '])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('reason');
        $this->assertSame(0, Refund::count());
    }

    public function test_only_staff_with_the_refund_permission_can_refund(): void
    {
        $order = $this->paidOnlineOrder();

        $this->refund($order, staff: $this->makeStaff('order_staff'))->assertForbidden();
        $this->refund($order, staff: $this->makeStaff('product_manager'))->assertForbidden();
        $this->refund($order, staff: $this->makeCustomer())->assertForbidden();
        $this->complete($order)->assertUnprocessable(); // nothing to complete yet
        $this->assertSame(0, Refund::count());

        $this->refund($order, staff: $this->makeStaff('super_admin'))->assertCreated();
    }

    public function test_a_missing_payment_gives_404(): void
    {
        Sanctum::actingAs($this->makeStaff('store_manager'));

        $this->postJson('/api/v1/admin/payments/999999/refund', ['reason' => 'Nothing'])->assertNotFound();
    }

    public function test_the_refund_is_written_to_the_audit_log(): void
    {
        $order = $this->paidOnlineOrder();
        $this->refund($order, ['reason' => 'Damaged item'])->assertCreated();

        $entry = AuditLog::where('action', 'payment.refunded')->firstOrFail();
        $this->assertSame('payment', $entry->subject_type);
        $this->assertSame($order->payments()->value('id'), $entry->subject_id);
        $this->assertSame('Damaged item', $entry->metadata['reason']);
        $this->assertSame('simulated', $entry->metadata['channel']);
        $this->assertSame('pending', $entry->metadata['order_from']);
        $this->assertSame('cancelled', $entry->metadata['order_to']);
        $this->assertTrue($entry->metadata['restocked']);
    }

    public function test_the_order_page_says_what_a_refund_would_do(): void
    {
        $order = $this->paidOnlineOrder();
        Sanctum::actingAs($this->makeStaff('store_manager'));

        $this->getJson("/api/v1/admin/orders/{$order->id}")
            ->assertOk()
            ->assertJsonPath('data.refund_plan', ['order_becomes' => 'cancelled', 'restock' => 'automatic', 'restock_default' => true])
            ->assertJsonPath('data.payments.0.can_refund', true)
            ->assertJsonPath('data.payments.0.refund_channel', 'simulated')
            ->assertJsonPath('data.payments.0.refund', null);

        $delivered = $this->moveTo($order, 'confirmed', 'processing', 'ready_to_ship', 'shipped', 'delivered');
        $this->getJson("/api/v1/admin/orders/{$delivered->id}")
            ->assertJsonPath('data.refund_plan', ['order_becomes' => 'returned', 'restock' => 'choice', 'restock_default' => false]);
    }

    public function test_a_payment_that_arrives_after_a_refund_is_not_applied(): void
    {
        $order = $this->paidOnlineOrder();
        $this->refund($order)->assertCreated();

        // A repeated bank confirmation for this payment must not mark it paid again
        $payment = $order->payments()->firstOrFail();
        $this->sendConfirmation($this->confirmationPayload($payment))->assertUnprocessable();
        $this->assertSame('refunded', $payment->fresh()->status);
    }
}
