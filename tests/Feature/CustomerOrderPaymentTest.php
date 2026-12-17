<?php

namespace Tests\Feature;

use App\Models\Order;
use App\Services\RefundService;
use Illuminate\Support\Facades\Artisan;
use Laravel\Sanctum\Sanctum;
use Tests\Concerns\FakesPayWay;
use Tests\TestCase;

// What the CUSTOMER sees of payments and refunds on their own order page
class CustomerOrderPaymentTest extends TestCase
{
    use FakesPayWay;

    protected function setUp(): void
    {
        parent::setUp();
        $this->fakePayWay();
    }

    // A KHQR order paid with the simulated bank (signed sandbox confirmation)
    private function paidSimulatedOrder(): Order
    {
        config(['payments.mode' => 'simulated']);
        $order = $this->placeOrder($this->makeCustomer(), $this->makeProduct(['price' => 10]), 1, ['payment_method' => 'khqr']);
        $this->sendConfirmation($this->confirmationPayload($order->payments()->firstOrFail()))->assertOk();

        return $order->fresh();
    }

    private function asCustomer(Order $order): array
    {
        Sanctum::actingAs($order->user);

        return $this->getJson("/api/v1/orders/{$order->id}")->assertOk()->json('data');
    }

    public function test_a_paid_payment_shows_its_time_and_reference_with_no_refund(): void
    {
        $order = $this->paidSimulatedOrder();
        $data = $this->asCustomer($order);

        $payment = $data['payments'][0];
        $this->assertSame('paid', $payment['status']);
        $this->assertNotNull($payment['paid_at']);
        $this->assertSame($order->payments()->value('merchant_reference'), $payment['merchant_reference']);
        $this->assertNull($payment['refund']);
        $this->assertFalse($payment['under_review']);
        $this->assertNull($payment['qr_payload']);
        // The system note is sent as a key for the app to translate
        $this->assertSame('placed', $data['status_history'][0]['note_key']);
        $this->assertNull($data['status_history'][0]['note']);
    }

    public function test_an_instant_refund_shows_refunded_without_the_staff_reason_or_name(): void
    {
        $order = $this->paidSimulatedOrder();
        $staff = $this->makeStaff('store_manager');
        app(RefundService::class)->refund($staff, $order->payments()->value('id'), 'Secret staff reason', null);

        $data = $this->asCustomer($order);
        $refund = $data['payments'][0]['refund'];

        $this->assertSame('refunded', $refund['status']);
        $this->assertEquals($order->total, $refund['amount']);
        $this->assertSame('USD', $refund['currency']);
        $this->assertNull($refund['approved_at']); // no waiting step for the pretend bank
        $this->assertNotNull($refund['refunded_at']);
        $this->assertSame('refunded', $data['payment_status']);

        // Nothing for staff only reaches the customer
        $json = json_encode($data);
        $this->assertStringNotContainsString('Secret staff reason', $json);
        $this->assertStringNotContainsString($staff->name, $json);
        $this->assertArrayNotHasKey('channel', $refund);
        $this->assertArrayNotHasKey('reason', $refund);
    }

    public function test_a_payway_refund_is_approved_first_and_refunded_only_once_sent(): void
    {
        $order = $this->paidSimulatedOrder();
        $order->payments()->update(['gateway' => 'payway']);
        $staff = $this->makeStaff('store_manager');
        $paymentId = $order->payments()->value('id');
        app(RefundService::class)->refund($staff, $paymentId, 'Damaged', null);

        $refund = $this->asCustomer($order)['payments'][0]['refund'];
        $this->assertSame('approved', $refund['status']);
        $this->assertNotNull($refund['approved_at']);
        $this->assertNull($refund['refunded_at']);

        $this->travel(2)->hours();
        app(RefundService::class)->complete($staff, $paymentId, 'PORTAL-1', 'Sent');

        $data = $this->asCustomer($order);
        $refund = $data['payments'][0]['refund'];
        $this->assertSame('refunded', $refund['status']);
        $this->assertNotNull($refund['refunded_at']);
        $this->assertNotEquals($refund['approved_at'], $refund['refunded_at']);
        $this->assertStringNotContainsString('PORTAL-1', json_encode($data));
    }

    public function test_the_refund_reason_is_never_written_on_the_customer_timeline(): void
    {
        $order = $this->paidSimulatedOrder(); // pending: the refund cancels it
        app(RefundService::class)->refund($this->makeStaff('store_manager'), $order->payments()->value('id'), 'Internal reason', null);

        $history = collect($this->asCustomer($order)['status_history']);
        $cancelled = $history->firstWhere('to_status', 'cancelled');
        $this->assertNotNull($cancelled);
        $this->assertNull($cancelled['note']);

        // An older refund row written as "Refund: <reason>" is hidden too
        $order->statusHistories()->latest('id')->first()->update(['note' => 'Refund: Old internal reason']);
        $this->assertStringNotContainsString('Old internal reason', json_encode($this->asCustomer($order)));
    }

    public function test_staff_notes_stay_as_written_and_system_notes_become_keys(): void
    {
        $order = $this->paidSimulatedOrder();
        Sanctum::actingAs($this->makeStaff('store_manager'));
        $this->patchJson("/api/v1/admin/orders/{$order->id}/status", ['status' => 'confirmed', 'note' => 'Packed with care'])->assertOk();

        $history = collect($this->asCustomer($order)['status_history']);
        $this->assertSame('Packed with care', $history->firstWhere('to_status', 'confirmed')['note']);
        $this->assertNull($history->firstWhere('to_status', 'confirmed')['note_key']);

        $expired = $this->placeOrder($this->makeCustomer(), $this->makeProduct(), 1, ['payment_method' => 'khqr']);
        $expired->update(['payment_expires_at' => now()->subMinute()]);
        Artisan::call('orders:expire-unpaid');
        $this->assertSame('expired', collect($this->asCustomer($expired)['status_history'])->last()['note_key']);
    }

    public function test_money_under_review_hides_the_qr_and_blocks_the_customer_cancel(): void
    {
        $order = $this->placeOrder($this->makeCustomer(), $this->makeProduct(), 1, ['payment_method' => 'khqr']);
        $this->payWaySays('APPROVED', (float) $order->total, currency: 'KHR');
        $this->checkNow($order);

        $data = $this->asCustomer($order);
        $payment = $data['payments'][0];
        $this->assertTrue($payment['under_review']);
        $this->assertSame('pending', $payment['status']);
        $this->assertNull($payment['qr_payload']);
        $this->assertNull($payment['deeplink']);
        $this->assertFalse($data['can_cancel']);
        // The customer sees no flag reason or staff note
        $this->assertArrayNotHasKey('flag', $payment);
        $this->assertStringNotContainsString('instead of', json_encode($data));

        $this->postJson("/api/v1/orders/{$order->id}/cancel")->assertUnprocessable()->assertJsonValidationErrors('order');
        $this->assertSame('pending', $order->fresh()->status);
    }
}
