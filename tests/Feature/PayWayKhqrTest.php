<?php

namespace Tests\Feature;

use App\Models\Order;
use App\Models\Payment;
use App\Payments\PayWay\PayWaySignature;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\Concerns\FakesPayWay;
use Tests\TestCase;

// KHQR through PayWay (sandbox mode), plus the stricter "paid" rules shared with ABA:
// APPROVED + code 0, the same tran_id (when PayWay names one), our currency, the amount to the cent.
class PayWayKhqrTest extends TestCase
{
    use FakesPayWay;

    protected function setUp(): void
    {
        parent::setUp();
        $this->fakePayWay();
    }

    private function khqrOrder(): Order
    {
        return $this->onlineOrder('khqr');
    }

    // Tries to start a checkout with this method; returns the response
    private function checkoutWith(string $method)
    {
        $customer = $this->makeCustomer();
        $address = $this->makeAddress($customer);
        $this->putInCart($customer, $this->makeProduct(['price' => 10]), 1);
        Sanctum::actingAs($customer);

        return $this->postJson('/api/v1/checkout', ['address_id' => $address->id, 'payment_method' => $method, 'expected_total' => 11.5, 'idempotency_key' => Str::random(24)]);
    }

    // ---- starting a KHQR payment ----

    public function test_a_khqr_order_asks_payway_for_abapay_khqr_with_the_documented_hash(): void
    {
        $order = $this->khqrOrder();
        $payment = $order->payments()->firstOrFail();

        $fields = $this->sentPurchaseFields();
        $this->assertSame('abapay_khqr', $fields['payment_option']);
        $this->assertSame($payment->merchant_reference, $fields['tran_id']);
        $this->assertSame(PayWaySignature::forRequest($fields, PayWaySignature::PURCHASE_FIELDS, self::API_KEY), $fields['hash']);

        $this->assertSame('payway', $payment->gateway);
        $this->assertSame('abapay_khqr', $payment->payment_option);
        $this->assertSame($this->purchaseAnswer[0]['qrString'], $payment->qr_payload);
    }

    public function test_aba_still_asks_for_the_deeplink_option(): void
    {
        $payment = $this->onlineOrder('aba')->payments()->firstOrFail();

        $this->assertSame('abapay_khqr_deeplink', $this->sentPurchaseFields()['payment_option']);
        $this->assertSame('abapay_khqr_deeplink', $payment->payment_option);
    }

    public function test_the_order_page_gets_the_khqr_and_payways_deeplink(): void
    {
        $order = $this->khqrOrder();

        Sanctum::actingAs($order->user);
        $this->getJson("/api/v1/orders/{$order->id}")
            ->assertOk()
            ->assertJsonPath('data.payments.0.method', 'khqr')
            ->assertJsonPath('data.payments.0.gateway', 'payway')
            ->assertJsonPath('data.payments.0.qr_payload', $this->purchaseAnswer[0]['qrString'])
            ->assertJsonPath('data.payments.0.deeplink', $this->purchaseAnswer[0]['abapay_deeplink']);
    }

    public function test_khqr_is_hidden_and_refused_without_keys(): void
    {
        config(['payments.payway.api_key' => '']);

        $this->getJson('/api/v1/payments/methods')->assertJsonPath('data.methods', ['cod']);
        $this->checkoutWith('khqr')->assertUnprocessable()->assertJsonValidationErrors('payment_method');

        $this->assertSame(0, Order::count());
        Http::assertNothingSent();
    }

    public function test_acleda_stays_unavailable_with_payway_keys(): void
    {
        $this->checkoutWith('acleda')->assertUnprocessable()->assertJsonValidationErrors('payment_method');

        $this->assertSame(0, Order::count());
        Http::assertNothingSent();
    }

    // ---- when is a KHQR payment paid? ----

    public function test_approved_without_a_tran_id_field_is_accepted_when_everything_else_matches(): void
    {
        $order = $this->khqrOrder();
        $this->payWaySays('APPROVED', (float) $order->total); // no tran_id in status or data

        $this->assertSame('paid', $this->checkNow($order)['payment_status']);
        $this->assertSame('paid', $order->payments()->first()->status);
    }

    public function test_approved_naming_our_tran_id_is_accepted(): void
    {
        $order = $this->khqrOrder();
        $reference = $order->payments()->first()->merchant_reference;
        $this->payWaySays('APPROVED', (float) $order->total, tranId: $reference);

        $this->assertSame('paid', $this->checkNow($order)['payment_status']);
    }

    public function test_an_answer_about_another_tran_id_keeps_the_order_pending(): void
    {
        $order = $this->khqrOrder();

        // In status
        $this->payWaySays('APPROVED', (float) $order->total, tranId: 'PAY-SOMEONEELSE01');
        $this->assertSame('pending', $this->checkNow($order)['payment_status']);
        $this->assertSame('tran_id mismatch', $order->payments()->first()->provider_status);

        // In data
        $this->travel(10)->seconds();
        $this->payWaySays('APPROVED', (float) $order->total);
        $this->checkAnswer[0]['data']['tran_id'] = 'PAY-SOMEONEELSE01';
        $this->assertSame('pending', $this->checkNow($order)['payment_status']);

        // "Unknown", not a refusal: nothing is flagged for the staff
        $this->assertNull($order->payments()->first()->note);
    }

    public function test_a_different_amount_is_refused_and_flagged(): void
    {
        $order = $this->khqrOrder();
        $this->payWaySays('APPROVED', (float) $order->total + 1);

        $this->assertSame('pending', $this->checkNow($order)['payment_status']);
        $this->assertStringContainsString('not accepted', $order->payments()->first()->note);
    }

    public function test_a_different_or_missing_currency_is_refused_and_flagged(): void
    {
        $order = $this->khqrOrder();

        $this->payWaySays('APPROVED', (float) $order->total, currency: 'KHR');
        $this->assertSame('pending', $this->checkNow($order)['payment_status']);
        $this->assertStringContainsString('"KHR" instead of USD', $order->payments()->first()->note);

        $this->travel(10)->seconds();
        $this->payWaySays('APPROVED', (float) $order->total, currency: '');
        $this->assertSame('pending', $this->checkNow($order)['payment_status']);
        $this->assertStringContainsString('"no currency" instead of USD', $order->payments()->first()->note);

        $this->assertSame('pending', $order->fresh()->payment_status);
    }

    public function test_the_currency_rule_applies_to_aba_too(): void
    {
        $order = $this->onlineOrder('aba');
        $this->payWaySays('APPROVED', (float) $order->total, currency: 'KHR');

        $this->assertSame('pending', $this->checkNow($order)['payment_status']);
    }

    // ---- ABA and KHQR are never mixed up ----

    public function test_a_payment_whose_option_does_not_match_its_method_is_never_checked(): void
    {
        $order = $this->khqrOrder();
        $payment = $order->payments()->firstOrFail();
        $this->payWaySays('APPROVED', (float) $order->total);

        // A KHQR payment that claims the ABA option
        $payment->update(['payment_option' => 'abapay_khqr_deeplink']);
        $this->assertSame('pending', $this->checkNow($order)['payment_status']);
        $this->assertSame(0, $this->checkCalls());
        $this->assertSame('option mismatch', $payment->fresh()->provider_status);

        // An ABA method with the KHQR option
        $this->travel(10)->seconds();
        $payment->update(['method' => 'aba', 'payment_option' => 'abapay_khqr']);
        $this->assertSame('pending', $this->checkNow($order)['payment_status']);
        $this->assertSame(0, $this->checkCalls());
    }

    public function test_a_payment_without_its_stored_option_is_never_checked_or_closed(): void
    {
        $order = $this->khqrOrder();
        $order->payments()->first()->update(['payment_option' => null]);
        $order->update(['payment_expires_at' => now()->subMinute()]);

        $this->checkNow($order);
        Artisan::call('orders:expire-unpaid');

        $this->assertSame(0, $this->checkCalls());
        Http::assertNotSent(fn (Request $request) => str_ends_with($request->url(), '/close-transaction'));
        $this->assertSame('pending', $order->fresh()->status); // PayWay not asked: wait (at most 1 hour)
    }

    // ---- callback, expiry, late money ----

    public function test_a_signed_khqr_callback_is_verified_with_check_transaction(): void
    {
        $order = $this->khqrOrder();
        $payment = $order->payments()->firstOrFail();
        $this->payWaySays('APPROVED', (float) $order->total);

        $this->sendCallback($this->callbackFor($payment))->assertOk()->assertJsonPath('data.payment_status', 'paid');

        $this->assertSame(1, $this->checkCalls());
        $this->assertSame('paid', $order->fresh()->payment_status);
    }

    public function test_an_unpaid_khqr_order_is_closed_at_payway_then_cancelled(): void
    {
        $order = $this->khqrOrder();
        $order->update(['payment_expires_at' => now()->subMinute()]);

        Artisan::call('orders:expire-unpaid');

        Http::assertSent(fn (Request $request) => str_ends_with($request->url(), '/close-transaction'));
        $this->assertSame('cancelled', $order->fresh()->status);
        $this->assertSame(1, Payment::first()->events()->where('type', 'close')->count());
    }

    public function test_khqr_money_after_the_cancel_is_flagged_not_marked_paid(): void
    {
        $order = $this->khqrOrder();
        $order->update(['payment_expires_at' => now()->subMinute()]);
        Artisan::call('orders:expire-unpaid');

        $payment = $order->payments()->firstOrFail();
        $this->payWaySays('APPROVED', (float) $order->total);
        $this->sendCallback($this->callbackFor($payment))->assertOk();

        $this->assertSame('cancelled', $payment->fresh()->status);
        $this->assertStringContainsString('refund', $payment->fresh()->note);
    }

    // ---- simulated mode ----

    public function test_simulated_mode_keeps_the_fake_khqr_and_never_calls_payway(): void
    {
        config(['payments.mode' => 'simulated']);

        $payment = $this->khqrOrder()->payments()->firstOrFail();

        $this->assertSame('simulated', $payment->gateway);
        $this->assertNull($payment->payment_option);
        $this->assertStringStartsWith('SANDBOX-PAYMENT|KHQR|', $payment->qr_payload);
        Http::assertNothingSent();
    }

    public function test_simulated_khqr_is_refused_on_a_production_server(): void
    {
        config(['payments.mode' => 'simulated']);
        $this->app->detectEnvironment(fn () => 'production');

        $this->getJson('/api/v1/payments/methods')->assertJsonPath('data.methods', ['cod']);
        $this->checkoutWith('khqr')->assertUnprocessable()->assertJsonValidationErrors('payment_method');
    }
}
