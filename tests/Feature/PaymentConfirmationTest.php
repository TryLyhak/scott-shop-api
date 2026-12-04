<?php

namespace Tests\Feature;

use App\Models\Order;
use App\Models\Payment;
use App\Models\User;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class PaymentConfirmationTest extends TestCase
{
    // A KHQR order waiting for payment (sandbox mode)
    private function onlineOrder(?User $customer = null, int $quantity = 1): Order
    {
        return $this->placeOrder(
            $customer ?? $this->makeCustomer(),
            $this->makeProduct(['price' => 10]),
            $quantity,
            ['payment_method' => 'khqr']
        );
    }

    // Checks that a payment was NOT paid
    private function assertStillUnpaid(Order $order): void
    {
        $this->assertSame('pending', $order->payments()->firstOrFail()->fresh()->status);
        $this->assertSame('pending', $order->fresh()->payment_status);
    }

    public function test_a_correctly_signed_confirmation_pays_the_order(): void
    {
        $order = $this->onlineOrder();
        $payment = $order->payments()->firstOrFail();
        $payload = $this->confirmationPayload($payment, ['provider_reference' => 'SBX-GOOD-0001']);

        $this->sendConfirmation($payload)
            ->assertOk()
            ->assertJson([
                'message' => 'Payment confirmed',
                'data'    => ['order_number' => $order->order_number, 'payment_status' => 'paid'],
            ]);

        $payment = $payment->fresh();
        $this->assertSame('paid', $payment->status);
        $this->assertSame('SBX-GOOD-0001', $payment->provider_reference);
        $this->assertNotNull($payment->paid_at);

        // The order is paid and no longer expires
        $this->assertSame('paid', $order->fresh()->payment_status);
        $this->assertNull($order->fresh()->payment_expires_at);
    }

    public function test_the_same_confirmation_arriving_twice_changes_nothing(): void
    {
        $order = $this->onlineOrder();
        $payment = $order->payments()->firstOrFail();
        $payload = $this->confirmationPayload($payment);

        $this->sendConfirmation($payload)->assertOk()->assertJson(['message' => 'Payment confirmed']);
        $paidAt = $payment->fresh()->paid_at;

        $this->sendConfirmation($payload)
            ->assertOk()
            ->assertJson(['message' => 'Payment was already processed']);

        $this->assertDatabaseCount('payments', 1);
        $this->assertEquals($paidAt, $payment->fresh()->paid_at);
    }

    public function test_a_wrong_signature_is_refused(): void
    {
        $order = $this->onlineOrder();
        $payload = $this->confirmationPayload($order->payments()->firstOrFail());

        $this->sendConfirmation($payload, ['signature' => str_repeat('a', 64)])
            ->assertUnauthorized()
            ->assertJson(['message' => 'Invalid signature.']);

        $this->assertStillUnpaid($order);
    }

    public function test_a_missing_signature_is_refused(): void
    {
        $order = $this->onlineOrder();
        $payload = $this->confirmationPayload($order->payments()->firstOrFail());

        $this->sendConfirmation($payload, ['signature' => null])->assertUnauthorized();

        $this->assertStillUnpaid($order);
    }

    public function test_a_body_changed_after_signing_is_refused(): void
    {
        $order = $this->onlineOrder();
        $payload = $this->confirmationPayload($order->payments()->firstOrFail());

        // The signature is for the real body, but a different amount is sent
        $this->sendConfirmation($payload, ['send' => json_encode(array_merge($payload, ['amount' => 1]))])
            ->assertUnauthorized();

        // Even the same content with different spacing is not the signed body
        $this->sendConfirmation($payload, ['send' => json_encode($payload, JSON_PRETTY_PRINT)])
            ->assertUnauthorized();

        $this->assertStillUnpaid($order);
    }

    public function test_nothing_is_accepted_when_no_secret_is_configured(): void
    {
        $order = $this->onlineOrder();
        $payload = $this->confirmationPayload($order->payments()->firstOrFail());

        config(['payments.sandbox_secret' => '']);

        $this->sendConfirmation($payload, ['signature' => str_repeat('a', 64)])->assertUnauthorized();

        $this->assertStillUnpaid($order);
    }

    public function test_a_wrong_amount_is_refused_even_when_signed(): void
    {
        $order = $this->onlineOrder();
        $payment = $order->payments()->firstOrFail();

        $this->sendConfirmation($this->confirmationPayload($payment, ['amount' => (float) $payment->amount + 1]))
            ->assertUnprocessable()
            ->assertJsonValidationErrors('amount');

        $this->assertStillUnpaid($order);
    }

    public function test_a_transaction_number_can_only_pay_one_payment(): void
    {
        $first = $this->onlineOrder();
        $second = $this->onlineOrder();

        $this->sendConfirmation($this->confirmationPayload($first->payments()->firstOrFail(), [
            'provider_reference' => 'SBX-REUSED-0001',
        ]))->assertOk();

        $this->sendConfirmation($this->confirmationPayload($second->payments()->firstOrFail(), [
            'provider_reference' => 'SBX-REUSED-0001',
        ]))->assertUnprocessable()->assertJsonValidationErrors('provider_reference');

        $this->assertStillUnpaid($second);
    }

    public function test_a_paid_payment_cannot_be_completed_again_with_another_transaction(): void
    {
        $order = $this->onlineOrder();
        $payment = $order->payments()->firstOrFail();

        $this->sendConfirmation($this->confirmationPayload($payment, ['provider_reference' => 'SBX-FIRST-0001']))
            ->assertOk();

        $this->sendConfirmation($this->confirmationPayload($payment, ['provider_reference' => 'SBX-SECOND-0001']))
            ->assertUnprocessable()
            ->assertJsonValidationErrors('payment');

        $this->assertSame('SBX-FIRST-0001', $payment->fresh()->provider_reference);
    }

    public function test_the_payment_of_a_cancelled_order_is_not_applied(): void
    {
        $customer = $this->makeCustomer();
        $order = $this->onlineOrder($customer);
        $payment = $order->payments()->firstOrFail();

        Sanctum::actingAs($customer);
        $this->postJson("/api/v1/orders/{$order->id}/cancel")->assertOk();

        // Money arriving late for a cancelled order needs a refund by staff: it is never marked as paid
        $this->sendConfirmation($this->confirmationPayload($payment))
            ->assertUnprocessable()
            ->assertJsonValidationErrors('payment');

        $this->assertSame('cancelled', $order->fresh()->status);
        $this->assertSame('cancelled', $order->fresh()->payment_status);
        $this->assertSame('cancelled', $payment->fresh()->status);
    }

    public function test_an_unknown_payment_is_not_found(): void
    {
        $this->sendConfirmation([
            'merchant_reference' => 'PAY-DOESNOTEXIST1',
            'provider_reference' => 'SBX-NOPE-0001',
            'amount'             => 10,
            'status'             => 'paid',
        ])->assertNotFound();
    }

    public function test_the_body_of_a_confirmation_is_validated(): void
    {
        $order = $this->onlineOrder();
        $payment = $order->payments()->firstOrFail();

        // Each of these is correctly signed, but the content is not acceptable
        $this->sendConfirmation($this->confirmationPayload($payment, ['status' => 'failed']))
            ->assertUnprocessable()->assertJsonValidationErrors('status');

        $this->sendConfirmation($this->confirmationPayload($payment, ['provider_reference' => 'bad ref!']))
            ->assertUnprocessable()->assertJsonValidationErrors('provider_reference');

        $this->sendConfirmation($this->confirmationPayload($payment, ['amount' => -5]))
            ->assertUnprocessable()->assertJsonValidationErrors('amount');

        $incomplete = $this->confirmationPayload($payment);
        unset($incomplete['provider_reference']);
        $this->sendConfirmation($incomplete)->assertUnprocessable()->assertJsonValidationErrors('provider_reference');

        $this->assertStillUnpaid($order);
    }

    public function test_the_confirmation_route_does_nothing_outside_sandbox_mode(): void
    {
        $order = $this->onlineOrder();
        $payload = $this->confirmationPayload($order->payments()->firstOrFail());

        config(['payments.mode' => 'live']);

        $this->sendConfirmation($payload)->assertNotFound();

        $this->assertStillUnpaid($order);
    }

    public function test_a_customer_cannot_cancel_an_online_order_after_it_is_paid(): void
    {
        $customer = $this->makeCustomer();
        $order = $this->onlineOrder($customer);

        $this->sendConfirmation($this->confirmationPayload($order->payments()->firstOrFail()))->assertOk();

        Sanctum::actingAs($customer);

        $this->postJson("/api/v1/orders/{$order->id}/cancel")
            ->assertUnprocessable()
            ->assertJsonValidationErrors('order');

        $this->assertSame('paid', $order->fresh()->payment_status);
        $this->assertSame('pending', $order->fresh()->status);
    }

    public function test_the_demo_button_does_not_work_outside_a_developer_machine(): void
    {
        $customer = $this->makeCustomer();
        $order = $this->onlineOrder($customer);
        $payment = $order->payments()->firstOrFail();

        Sanctum::actingAs($customer);

        // The tests run in the "testing" environment, not "local"
        $this->postJson("/api/v1/payments/sandbox/{$payment->merchant_reference}/simulate")->assertNotFound();

        $this->assertStillUnpaid($order);
    }

    public function test_the_demo_button_pays_only_the_customers_own_payment(): void
    {
        $customer = $this->makeCustomer();
        $order = $this->onlineOrder($customer);
        $payment = $order->payments()->firstOrFail();

        // Pretend this is a developer machine
        $this->app->detectEnvironment(fn() => 'local');

        // Another customer cannot pay it
        Sanctum::actingAs($this->makeCustomer());
        $this->postJson("/api/v1/payments/sandbox/{$payment->merchant_reference}/simulate")->assertNotFound();
        $this->assertStillUnpaid($order);

        // The owner can, and a second press changes nothing
        Sanctum::actingAs($customer);
        $this->postJson("/api/v1/payments/sandbox/{$payment->merchant_reference}/simulate")
            ->assertOk()
            ->assertJson(['message' => 'Sandbox payment completed']);

        $this->assertSame('paid', $payment->fresh()->status);
        $this->assertStringStartsWith('SBX-', $payment->fresh()->provider_reference);
        $this->assertSame('paid', $order->fresh()->payment_status);

        $this->postJson("/api/v1/payments/sandbox/{$payment->merchant_reference}/simulate")
            ->assertOk()
            ->assertJson(['message' => 'Payment was already processed']);
    }

    public function test_the_demo_button_needs_a_login(): void
    {
        $order = $this->onlineOrder();
        $payment = $order->payments()->firstOrFail();

        $this->app->detectEnvironment(fn() => 'local');

        $this->postJson("/api/v1/payments/sandbox/{$payment->merchant_reference}/simulate")->assertUnauthorized();

        $this->assertStillUnpaid($order);
    }
}
