<?php

namespace Tests\Feature;

use App\Models\Order;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class CashPaymentTest extends TestCase
{
    // A cash order of 2 x $10 plus $1.50 delivery = $21.50, in the given status
    private function cashOrder(string $status = 'shipped'): Order
    {
        $order = $this->placeOrder($this->makeCustomer(), $this->makeProduct(['price' => 10]), 2);
        $order->update(['status' => $status]);

        return $order;
    }

    private function postCash(Order $order, array $data): TestResponse
    {
        return $this->postJson("/api/v1/admin/orders/{$order->id}/payments/cod", $data);
    }

    public function test_staff_can_record_the_exact_cash_amount(): void
    {
        $order = $this->cashOrder();
        $manager = $this->makeStaff('store_manager');

        Sanctum::actingAs($manager);

        $this->postCash($order, ['amount' => 21.5, 'note' => 'Paid in cash to the courier'])
            ->assertOk()
            ->assertJsonPath('data.payment_status', 'paid')
            ->assertJsonPath('data.can_record_cod_payment', false);

        $payment = $order->payments()->firstOrFail();
        $this->assertSame('paid', $payment->status);
        $this->assertNotNull($payment->paid_at);
        $this->assertSame($manager->id, $payment->confirmed_by);
        $this->assertSame('Paid in cash to the courier', $payment->note);
        $this->assertSame('paid', $order->fresh()->payment_status);

        // The existing payment was updated, no extra one was created
        $this->assertDatabaseCount('payments', 1);
    }

    public function test_a_wrong_amount_is_refused_and_nothing_changes(): void
    {
        $order = $this->cashOrder();

        Sanctum::actingAs($this->makeStaff('store_manager'));

        foreach ([20, 0, 21.49, 21.51, 215] as $wrongAmount) {
            $this->postCash($order, ['amount' => $wrongAmount])
                ->assertUnprocessable()
                ->assertJsonValidationErrors('amount');
        }

        $this->assertSame('pending', $order->fresh()->payment_status);
        $this->assertSame('pending', $order->payments()->firstOrFail()->status);
    }

    public function test_cash_can_only_be_recorded_after_the_order_is_shipped(): void
    {
        Sanctum::actingAs($this->makeStaff('store_manager'));

        foreach (['pending', 'confirmed', 'processing', 'ready_to_ship'] as $status) {
            $order = $this->cashOrder($status);
            Sanctum::actingAs($this->makeStaff('store_manager'));

            $this->postCash($order, ['amount' => 21.5])
                ->assertUnprocessable()
                ->assertJsonValidationErrors('order');

            $this->assertSame('pending', $order->fresh()->payment_status);
        }
    }

    public function test_cash_can_be_recorded_only_once(): void
    {
        $order = $this->cashOrder();

        Sanctum::actingAs($this->makeStaff('store_manager'));

        $this->postCash($order, ['amount' => 21.5])->assertOk();
        $paidAt = $order->payments()->firstOrFail()->paid_at;

        $this->postCash($order, ['amount' => 21.5])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('order');

        $this->assertDatabaseCount('payments', 1);
        $this->assertEquals($paidAt, $order->payments()->firstOrFail()->fresh()->paid_at);
    }

    public function test_cash_cannot_be_recorded_for_an_online_order(): void
    {
        $order = $this->placeOrder($this->makeCustomer(), $this->makeProduct(), 1, ['payment_method' => 'khqr']);
        $order->update(['status' => 'shipped']);

        Sanctum::actingAs($this->makeStaff('store_manager'));

        $this->postCash($order, ['amount' => (float) $order->total])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('order');

        $this->assertSame('pending', $order->payments()->firstOrFail()->status);
    }

    public function test_cash_can_still_be_recorded_after_the_order_is_delivered(): void
    {
        $order = $this->cashOrder('delivered');

        Sanctum::actingAs($this->makeStaff('store_manager'));

        $this->postCash($order, ['amount' => 21.5])->assertOk();

        $this->assertSame('paid', $order->fresh()->payment_status);
    }

    public function test_only_roles_with_the_verify_permission_can_record_cash(): void
    {
        $order = $this->cashOrder();

        // Order staff, support and customers may not
        foreach ([$this->makeStaff('order_staff'), $this->makeStaff('customer_support'), $this->makeCustomer()] as $user) {
            Sanctum::actingAs($user);
            $this->postCash($order, ['amount' => 21.5])->assertForbidden();
        }
        $this->assertSame('pending', $order->fresh()->payment_status);

        // A store manager may
        Sanctum::actingAs($this->makeStaff('store_manager'));
        $this->postCash($order, ['amount' => 21.5])->assertOk();
    }

    public function test_cash_cannot_be_recorded_for_a_cancelled_order(): void
    {
        $order = $this->cashOrder();
        $order->update(['status' => 'cancelled', 'payment_status' => 'cancelled']);

        Sanctum::actingAs($this->makeStaff('store_manager'));

        $this->postCash($order, ['amount' => 21.5])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('order');
    }
}
