<?php

namespace Tests\Feature;

use App\Models\AuditLog;
use App\Models\Order;
use App\Models\Payment;
use App\Models\Product;
use App\Models\User;
use App\Services\PaymentFlagService;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Tests\Concerns\FakesPayWay;
use Tests\TestCase;

// Flagged payments: PayWay says "paid", but we did not accept it. Staff decide; nothing becomes paid by itself.
class PaymentFlagTest extends TestCase
{
    use FakesPayWay;

    private Product $product;

    protected function setUp(): void
    {
        parent::setUp();
        $this->fakePayWay();
    }

    // A KHQR order of one $10 product (plus delivery), paid through PayWay (sandbox)
    private function khqrOrder(): Order
    {
        $this->product = $this->makeProduct(['price' => 10, 'stock_quantity' => 20]);

        return $this->placeOrder($this->makeCustomer(), $this->product, 1, ['payment_method' => 'khqr']);
    }

    // PayWay answers "paid" in another currency: the payment is flagged as wrong_currency
    private function flaggedOrder(string $currency = 'KHR'): Order
    {
        $order = $this->khqrOrder();
        $this->payWaySays('APPROVED', (float) $order->total, currency: $currency);
        $this->checkNow($order);

        return $order->fresh();
    }

    // An order cancelled by the expiry job, then paid at PayWay: flagged as paid_after_cancel
    private function paidAfterCancelOrder(): Order
    {
        $order = $this->khqrOrder();
        $order->update(['payment_expires_at' => now()->subMinute()]);
        // Nothing paid yet when the expiry job asks one last time
        $this->checkAnswer = [['status' => ['code' => 6, 'message' => 'tran_id not found']], 200];
        Artisan::call('orders:expire-unpaid');

        $this->payWaySays('APPROVED', (float) $order->total);
        $this->sendCallback($this->callbackFor($order->payments()->firstOrFail()))->assertOk();

        return $order->fresh();
    }

    private function paymentOf(Order $order): Payment
    {
        return $order->payments()->firstOrFail();
    }

    private function staffNotifications(User $user): int
    {
        return DB::table('notifications')->where('notifiable_id', $user->id)->where('type', 'staff.payment.flagged')->count();
    }

    // ---- flagging ----

    public function test_money_in_another_currency_is_flagged_and_never_marks_the_order_paid(): void
    {
        $manager = $this->makeStaff('store_manager');   // payments.verify: told
        $orderStaff = $this->makeStaff('order_staff');  // payments.view only: not told
        $order = $this->flaggedOrder('KHR');
        $payment = $this->paymentOf($order);

        $this->assertSame('pending', $payment->status);
        $this->assertSame('pending', $order->payment_status);
        $this->assertSame('wrong_currency', $payment->flag_reason);
        $this->assertNotNull($payment->flagged_at);
        $this->assertTrue($payment->hasOpenFlag());
        $this->assertEquals($order->total, $payment->received_amount);
        $this->assertSame('KHR', $payment->received_currency);
        $this->assertSame(1, $this->staffNotifications($manager));
        $this->assertSame(0, $this->staffNotifications($orderStaff));

        // Asked again (the order page polls): still one flag, still one notification
        $this->travel(10)->seconds();
        $this->checkNow($order);
        $this->assertSame(1, $this->staffNotifications($manager));
        $this->assertSame('pending', $order->fresh()->payment_status);
    }

    public function test_each_kind_of_refusal_gets_its_reason(): void
    {
        $order = $this->khqrOrder();
        $this->payWaySays('APPROVED', (float) $order->total + 1);
        $this->checkNow($order);
        $this->assertSame('amount_mismatch', $this->paymentOf($order)->flag_reason);

        $this->assertSame('paid_after_cancel', $this->paymentOf($this->paidAfterCancelOrder())->flag_reason);
    }

    public function test_a_flagged_payment_is_not_confirmed_later_even_by_a_correct_answer(): void
    {
        $order = $this->flaggedOrder('KHR');

        // Now PayWay answers in dollars: still not paid, a staff member must decide
        $this->travel(10)->seconds();
        $this->payWaySays('APPROVED', (float) $order->total);
        $this->checkNow($order);
        $this->sendCallback($this->callbackFor($this->paymentOf($order)))->assertOk();

        $this->assertSame('pending', $this->paymentOf($order)->status);
        $this->assertSame('pending', $order->fresh()->payment_status);
    }

    public function test_the_expiry_job_leaves_a_flagged_order_for_the_staff(): void
    {
        $order = $this->flaggedOrder('KHR');
        $order->update(['payment_expires_at' => now()->subMinute()]);

        Artisan::call('orders:expire-unpaid');
        $this->assertSame('pending', $order->fresh()->status);
        $this->assertSame(19, $this->product->fresh()->stock_quantity); // still held

        // Once reviewed, the normal expiry goes on
        app(PaymentFlagService::class)->review($this->makeStaff('store_manager'), $this->paymentOf($order)->id, 'Customer will pay again');
        Artisan::call('orders:expire-unpaid');
        $this->assertSame('cancelled', $order->fresh()->status);
        $this->assertSame(20, $this->product->fresh()->stock_quantity);
    }

    public function test_a_payment_flagged_by_the_last_check_of_the_expiry_job_is_not_cancelled(): void
    {
        $order = $this->khqrOrder();
        $order->update(['payment_expires_at' => now()->subMinute()]);
        $this->payWaySays('APPROVED', (float) $order->total, currency: 'KHR');

        Artisan::call('orders:expire-unpaid');

        $this->assertSame('pending', $order->fresh()->status);
        $this->assertTrue($this->paymentOf($order)->hasOpenFlag());
    }

    // ---- mark as reviewed (payments.verify) ----

    public function test_marking_as_reviewed_closes_the_flag_once_and_is_audited(): void
    {
        $payment = $this->paymentOf($this->flaggedOrder());
        $manager = $this->makeStaff('store_manager');
        Sanctum::actingAs($manager);

        $this->postJson("/api/v1/admin/payments/{$payment->id}/review", ['note' => 'Checked in the PayWay portal'])
            ->assertOk()
            ->assertJsonPath('data.flag.open', false)
            ->assertJsonPath('data.flag.review_action', 'reviewed')
            ->assertJsonPath('data.flag.reviewed_by', $manager->name)
            ->assertJsonPath('data.flag_actions', []);

        $this->assertSame('pending', $payment->fresh()->status); // still not paid
        $this->assertSame(1, AuditLog::where('action', 'payment.flag_reviewed')->count());

        // Twice: refused, nothing changes
        $this->postJson("/api/v1/admin/payments/{$payment->id}/review", ['note' => 'Again'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('payment');
        $this->assertSame(1, AuditLog::where('action', 'payment.flag_reviewed')->count());
    }

    public function test_a_payment_without_a_flag_cannot_be_reviewed_and_a_note_is_required(): void
    {
        $payment = $this->paymentOf($this->khqrOrder());
        Sanctum::actingAs($this->makeStaff('store_manager'));

        $this->postJson("/api/v1/admin/payments/{$payment->id}/review", ['note' => 'x'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('note');
        $this->postJson("/api/v1/admin/payments/{$payment->id}/review", ['note' => 'Nothing to see'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('payment');
    }

    // ---- confirm by hand (payments.confirm_manual: super_admin only) ----

    public function test_only_super_admin_can_confirm_by_hand(): void
    {
        $payment = $this->paymentOf($this->flaggedOrder());

        foreach (['store_manager', 'order_staff', 'customer_support', 'product_manager'] as $role) {
            Sanctum::actingAs($this->makeStaff($role));
            $this->postJson("/api/v1/admin/payments/{$payment->id}/confirm", ['note' => 'Checked'])->assertForbidden();
        }
        Sanctum::actingAs($this->makeCustomer());
        $this->postJson("/api/v1/admin/payments/{$payment->id}/confirm", ['note' => 'Checked'])->assertForbidden();

        // order_staff may look but not decide
        Sanctum::actingAs($this->makeStaff('order_staff'));
        $this->postJson("/api/v1/admin/payments/{$payment->id}/review", ['note' => 'Checked'])->assertForbidden();
        $this->postJson("/api/v1/admin/payments/{$payment->id}/refund", ['reason' => 'Checked'])->assertForbidden();

        $this->assertTrue($payment->fresh()->hasOpenFlag());
    }

    public function test_super_admin_confirms_a_flagged_payment_and_the_order_becomes_paid(): void
    {
        $order = $this->flaggedOrder();
        $payment = $this->paymentOf($order);
        Sanctum::actingAs($this->makeStaff('super_admin'));

        $this->postJson("/api/v1/admin/payments/{$payment->id}/confirm", ['note' => 'PayWay portal shows $11.50 USD'])
            ->assertOk()
            ->assertJsonPath('data.status', 'paid')
            ->assertJsonPath('data.flag.review_action', 'confirmed');

        $this->assertSame('paid', $order->fresh()->payment_status);
        $this->assertNull($order->fresh()->payment_expires_at);
        $this->assertSame(1, DB::table('notifications')->where('notifiable_id', $order->user_id)->where('type', 'payment.confirmed')->count());

        $audit = AuditLog::where('action', 'payment.confirmed_manually')->sole();
        $this->assertSame('wrong_currency', $audit->metadata['flag_reason']);
        $this->assertSame('KHR', $audit->metadata['received_currency']);

        // Twice: refused, the customer is not told again
        $this->postJson("/api/v1/admin/payments/{$payment->id}/confirm", ['note' => 'Again'])->assertUnprocessable();
        $this->assertSame(1, DB::table('notifications')->where('notifiable_id', $order->user_id)->where('type', 'payment.confirmed')->count());
    }

    public function test_money_that_came_after_the_cancel_cannot_be_confirmed(): void
    {
        $order = $this->paidAfterCancelOrder();
        $payment = $this->paymentOf($order);
        Sanctum::actingAs($this->makeStaff('super_admin'));

        $this->getJson("/api/v1/admin/payments/{$payment->id}")->assertJsonPath('data.flag_actions', ['review', 'refund']);
        $this->postJson("/api/v1/admin/payments/{$payment->id}/confirm", ['note' => 'Try'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('payment');

        $this->assertSame('cancelled', $payment->fresh()->status);
        $this->assertSame('cancelled', $order->fresh()->status);
    }

    public function test_the_customer_cannot_cancel_while_staff_check_the_payment_and_staff_cancel_blocks_confirm(): void
    {
        $order = $this->flaggedOrder();
        Sanctum::actingAs($order->user);
        $this->postJson("/api/v1/orders/{$order->id}/cancel")
            ->assertUnprocessable()
            ->assertJsonValidationErrors('order');
        $this->assertSame('pending', $order->fresh()->status);

        // Staff may still cancel; after that the money can only be refunded, not confirmed
        Sanctum::actingAs($this->makeStaff('super_admin'));
        $this->patchJson("/api/v1/admin/orders/{$order->id}/status", ['status' => 'cancelled'])->assertOk();
        $this->postJson("/api/v1/admin/payments/{$this->paymentOf($order)->id}/confirm", ['note' => 'Try'])->assertUnprocessable();
        $this->assertSame('cancelled', $order->fresh()->status);
        $this->getJson("/api/v1/admin/payments/{$this->paymentOf($order)->id}")->assertJsonPath('data.flag_actions', ['review', 'refund']);
    }

    // ---- refund (payments.refund) ----

    public function test_case_g_refund_cancels_the_waiting_order_and_records_the_money_that_arrived(): void
    {
        $order = $this->flaggedOrder('KHR');
        $payment = $this->paymentOf($order);
        $this->assertSame(19, $this->product->fresh()->stock_quantity);
        Sanctum::actingAs($this->makeStaff('store_manager'));

        $this->postJson("/api/v1/admin/payments/{$payment->id}/refund", ['reason' => 'Paid in riel by mistake'])
            ->assertCreated()
            ->assertJsonPath('data.status', 'cancelled')
            ->assertJsonPath('data.payment_status', 'refund_pending');

        $payment->refresh();
        $this->assertSame('refund_pending', $payment->status);
        $this->assertSame('refunded', $payment->review_action);
        $this->assertFalse($payment->hasOpenFlag());
        $this->assertSame(20, $this->product->fresh()->stock_quantity); // the stock came back once

        $refund = $payment->refund;
        $this->assertSame('awaiting_manual', $refund->status);
        $this->assertSame('payway_manual', $refund->channel);
        $this->assertSame('KHR', $refund->currency); // what arrived, not what we asked for
        $this->assertTrue($refund->restocked);

        // Then sent by hand in the PayWay portal, as for any PayWay refund
        $this->postJson("/api/v1/admin/payments/{$payment->id}/refund/complete", ['portal_reference' => 'RF-1'])->assertOk();
        $this->assertSame('refunded', $payment->fresh()->status);
        $this->assertSame('refunded', $order->fresh()->payment_status);
    }

    public function test_case_f_refund_of_money_after_the_cancel_records_only_the_refund(): void
    {
        $order = $this->paidAfterCancelOrder();
        $payment = $this->paymentOf($order);
        $stockAfterCancel = $this->product->fresh()->stock_quantity;
        $this->assertSame(20, $stockAfterCancel);
        Sanctum::actingAs($this->makeStaff('store_manager'));

        $this->postJson("/api/v1/admin/payments/{$payment->id}/refund", ['reason' => 'Paid after the order expired'])
            ->assertCreated();

        $this->assertSame('cancelled', $order->fresh()->status);
        $this->assertSame('refund_pending', $order->fresh()->payment_status);
        $this->assertSame('refund_pending', $payment->fresh()->status);
        $this->assertSame($stockAfterCancel, $this->product->fresh()->stock_quantity); // no second restock
        $this->assertFalse($payment->fresh()->refund->restocked);
        $this->assertEquals($order->total, $payment->fresh()->refund->amount);

        $audit = AuditLog::where('action', 'payment.refunded')->sole();
        $this->assertSame('paid_after_cancel', $audit->metadata['flag_reason']);

        // Twice: refused, and no other decision is possible any more
        $this->postJson("/api/v1/admin/payments/{$payment->id}/refund", ['reason' => 'Again'])->assertUnprocessable();
        $this->postJson("/api/v1/admin/payments/{$payment->id}/review", ['note' => 'Again'])->assertUnprocessable();
        $this->assertSame(1, $payment->fresh()->refund()->count());
    }

    // ---- the admin list ----

    public function test_the_list_finds_open_flags_and_counts_them(): void
    {
        $open = $this->paymentOf($this->flaggedOrder());
        $resolved = $this->paymentOf($this->flaggedOrder());
        $plain = $this->paymentOf($this->khqrOrder());
        app(PaymentFlagService::class)->review($this->makeStaff('store_manager'), $resolved->id, 'Handled');
        Sanctum::actingAs($this->makeStaff('order_staff'));

        $ids = fn (string $query) => collect($this->getJson('/api/v1/admin/payments'.$query)->assertOk()->json('data'))->pluck('id')->all();
        $this->assertSame([$open->id], $ids('?flag=open'));
        $this->assertSame([$resolved->id], $ids('?flag=resolved'));
        $this->assertEqualsCanonicalizing([$open->id, $resolved->id], $ids('?flag=any'));
        $this->assertNotContains($plain->id, $ids('?flag=any'));

        $this->getJson('/api/v1/admin/payments?flag=open')
            ->assertJsonPath('meta.open_flags', 1)
            ->assertJsonPath('data.0.flag.reason', 'wrong_currency')
            ->assertJsonPath('data.0.flag.open', true)
            ->assertJsonPath('data.0.flag_actions', ['review', 'confirm', 'refund']);

        $this->getJson('/api/v1/admin/payments?flag=maybe')->assertUnprocessable()->assertJsonValidationErrors('flag');
    }

    public function test_the_order_page_shows_the_flag(): void
    {
        $order = $this->flaggedOrder();
        Sanctum::actingAs($this->makeStaff('store_manager'));

        $this->getJson("/api/v1/admin/orders/{$order->id}")
            ->assertOk()
            ->assertJsonPath('data.payments.0.flag.reason', 'wrong_currency')
            ->assertJsonPath('data.payments.0.flag.open', true)
            ->assertJsonPath('data.payments.0.can_refund', false);
    }
}
