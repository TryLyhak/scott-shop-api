<?php

namespace Tests\Feature;

use App\Models\Order;
use App\Models\Payment;
use App\Models\User;
use App\Notifications\PaymentConfirmed;
use App\Payments\PayWay\PayWaySignature;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

// ABA through PayWay (sandbox mode). PayWay is faked: nothing leaves the computer.
// The fake answers use the field names PayWay really returned (php artisan payway:probe).
class PayWayPaymentTest extends TestCase
{
    private const MERCHANT = 'ec000999';

    private const API_KEY = 'test-api-key-0123456789abcdef';

    /** What the pretend PayWay answers to each call (tests change these) */
    private array $purchaseAnswer;

    private array $checkAnswer;

    private array $closeAnswer;

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'payments.mode' => 'sandbox',
            'payments.payway.merchant_id' => self::MERCHANT,
            'payments.payway.api_key' => self::API_KEY,
            'payments.payway.callback_key' => null,
            'payments.payway.callback_url' => null,
        ]);

        $this->purchaseAnswer = [[
            'qrString' => '00020101021230510016abaakhppxxx@abaa0115'.'5303840'.'6304C746',
            'qrImage' => 'data:image/png;base64,iVBORw0KGgo',
            'abapay_deeplink' => 'abamobilebank://ababank.com?type=payway&qrcode=000201',
            'status' => ['code' => '00', 'message' => 'Success!'],
        ], 200];
        // Right after the purchase PayWay does not know the transaction yet (seen in the probe)
        $this->checkAnswer = [['status' => ['code' => 6, 'message' => 'tran_id not found']], 200];
        $this->closeAnswer = [['status' => ['code' => '00', 'message' => 'Success!']], 200];

        Http::fake(function (Request $request) {
            $answer = match (true) {
                str_ends_with($request->url(), '/purchase') => $this->purchaseAnswer,
                str_ends_with($request->url(), '/check-transaction-2') => $this->checkAnswer,
                str_ends_with($request->url(), '/close-transaction') => $this->closeAnswer,
            };

            return Http::response(...$answer);
        });
    }

    // ---- helpers ----

    private function abaOrder(?User $customer = null): Order
    {
        return $this->placeOrder($customer ?? $this->makeCustomer(), $this->makeProduct(['price' => 10]), 1, ['payment_method' => 'aba']);
    }

    // What check-transaction-2 answers once the customer has paid (the KHQR guideline: APPROVED, code 0)
    private function payWaySays(string $status, float $total, ?float $paid = null, int $statusCode = 0): void
    {
        $this->checkAnswer = [[
            'data' => [
                'payment_status_code' => $statusCode,
                'total_amount' => $total,
                'original_amount' => $total,
                'refund_amount' => 0,
                'discount_amount' => 0,
                'payment_amount' => $paid ?? $total,
                'payment_currency' => 'USD',
                'apv' => '123456',
                'payment_status' => $status,
                'transaction_date' => '2026-12-11 21:49:19',
            ],
            'status' => ['code' => '00', 'message' => 'Success!'],
        ], 200];
    }

    private function checkNow(Order $order): array
    {
        Sanctum::actingAs($order->user);
        $data = $this->postJson("/api/v1/orders/{$order->id}/payment/check")->assertOk()->json('data');
        $this->app['auth']->forgetGuards();

        return $data;
    }

    // PayWay's callback, signed as its docs' sample does: fields sorted by name, values joined, HMAC-SHA512, base64
    private function sendCallback(array $fields, ?string $signature = null)
    {
        ksort($fields);
        $signature ??= base64_encode(hash_hmac('sha512', implode('', array_map('strval', $fields)), self::API_KEY, true));

        return $this->postJson('/api/v1/payments/payway/callback', $fields, ['X-PayWay-HMAC-SHA512' => $signature]);
    }

    private function callbackFor(Payment $payment): array
    {
        return [
            'tran_id' => $payment->merchant_reference,
            'apv' => '123456',
            'status' => 0,
            'total_amount' => (float) $payment->amount,
            'payment_currency' => 'USD',
        ];
    }

    private function checkCalls(): int
    {
        return Http::recorded(fn (Request $request) => str_ends_with($request->url(), '/check-transaction-2'))->count();
    }

    // ---- starting a payment ----

    public function test_an_aba_order_gets_a_real_payway_qr_and_app_link(): void
    {
        $order = $this->abaOrder();
        $payment = $order->payments()->firstOrFail();

        $this->assertSame('payway', $payment->gateway);
        $this->assertTrue($payment->is_sandbox);
        $this->assertSame('pending', $payment->status);
        $this->assertSame($this->purchaseAnswer[0]['qrString'], $payment->qr_payload);
        $this->assertStringStartsWith('abamobilebank://', $payment->deeplink);

        // The purchase carried our reference, the exact amount, the QR + app option and the documented hash
        Http::assertSent(function (Request $request) use ($payment) {
            if (! str_ends_with($request->url(), '/purchase')) {
                return false;
            }
            $fields = collect($request->data())->mapWithKeys(fn ($part) => [$part['name'] => $part['contents']])->all();

            return $fields['tran_id'] === $payment->merchant_reference
                && $fields['amount'] === number_format((float) $payment->amount, 2, '.', '')
                && $fields['payment_option'] === 'abapay_khqr_deeplink'
                && $fields['lifetime'] === '15'
                && $fields['hash'] === PayWaySignature::forRequest($fields, PayWaySignature::PURCHASE_FIELDS, self::API_KEY);
        });

        // The diary has the purchase, without any secret or the big picture
        $event = $payment->events()->where('type', 'purchase')->firstOrFail();
        $saved = json_encode($event->data);
        $this->assertStringNotContainsString(self::MERCHANT, $saved);
        $this->assertStringNotContainsString(self::API_KEY, $saved);
        $this->assertStringNotContainsString('hash', $saved);
        $this->assertStringNotContainsString('iVBORw0KGgo', $saved);
    }

    public function test_the_order_page_receives_the_qr_and_the_app_link(): void
    {
        $order = $this->abaOrder();

        Sanctum::actingAs($order->user);
        $this->getJson("/api/v1/orders/{$order->id}")
            ->assertOk()
            ->assertJsonPath('data.payments.0.gateway', 'payway')
            ->assertJsonPath('data.payments.0.is_sandbox', true)
            ->assertJsonPath('data.payments.0.qr_payload', $this->purchaseAnswer[0]['qrString'])
            ->assertJsonPath('data.payments.0.deeplink', $this->purchaseAnswer[0]['abapay_deeplink']);
    }

    public function test_only_methods_with_a_working_provider_are_offered(): void
    {
        // Sandbox with keys: ABA only (KHQR comes in the next step, ACLEDA has no driver)
        $this->getJson('/api/v1/payments/methods')
            ->assertOk()
            ->assertJsonPath('data.mode', 'sandbox')
            ->assertJsonPath('data.sandbox', true)
            ->assertJsonPath('data.methods', ['cod', 'aba']);

        // Without the keys ABA disappears too: never a fake success
        config(['payments.payway.api_key' => '']);
        $this->getJson('/api/v1/payments/methods')->assertJsonPath('data.methods', ['cod']);

        // Production mode: the label goes away
        config(['payments.mode' => 'production', 'payments.payway.api_key' => self::API_KEY]);
        $this->getJson('/api/v1/payments/methods')->assertJsonPath('data.sandbox', false);
    }

    public function test_aba_cannot_be_chosen_without_keys(): void
    {
        config(['payments.payway.merchant_id' => '']);
        $customer = $this->makeCustomer();
        $address = $this->makeAddress($customer);
        $this->putInCart($customer, $this->makeProduct(['price' => 10]), 1);

        Sanctum::actingAs($customer);
        $this->postJson('/api/v1/checkout', ['address_id' => $address->id, 'payment_method' => 'aba', 'idempotency_key' => Str::random(24)])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('payment_method');

        $this->assertSame(0, Order::count());
        Http::assertNothingSent();
    }

    public function test_a_refused_purchase_creates_no_order_and_keeps_the_stock(): void
    {
        $this->purchaseAnswer = [['status' => ['code' => '1', 'message' => 'Invalid hash']], 200];
        $customer = $this->makeCustomer();
        $address = $this->makeAddress($customer);
        $product = $this->makeProduct(['price' => 10, 'stock_quantity' => 5]);
        $this->putInCart($customer, $product, 2);

        Sanctum::actingAs($customer);
        $this->postJson('/api/v1/checkout', ['address_id' => $address->id, 'payment_method' => 'aba', 'idempotency_key' => Str::random(24)])
            ->assertUnprocessable()
            ->assertJsonPath('errors.payment_method.0', __('shop.checkout.provider_error'));

        $this->assertSame(0, Order::count());
        $this->assertSame(5, $product->fresh()->stock_quantity);
        $this->assertSame(1, $customer->cart->items()->count()); // the cart is still there
    }

    public function test_payway_being_down_at_checkout_is_a_clear_error_not_a_fake_qr(): void
    {
        Http::fake(fn () => throw new ConnectionException('timeout'));
        $customer = $this->makeCustomer();
        $address = $this->makeAddress($customer);
        $this->putInCart($customer, $this->makeProduct(['price' => 10]), 1);

        Sanctum::actingAs($customer);
        $this->postJson('/api/v1/checkout', ['address_id' => $address->id, 'payment_method' => 'aba', 'idempotency_key' => Str::random(24)])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('payment_method');

        $this->assertSame(0, Order::count());
    }

    // ---- the order page asking (polling) ----

    public function test_the_order_is_paid_only_when_check_transaction_says_approved(): void
    {
        Notification::fake();
        $order = $this->abaOrder();

        // "tran_id not found" right after the purchase: still waiting
        $this->assertSame('pending', $this->checkNow($order)['payment_status']);

        // Paid at PayWay with the exact amount
        $this->travel(10)->seconds();
        $this->payWaySays('APPROVED', (float) $order->total);
        $this->assertSame('paid', $this->checkNow($order)['payment_status']);

        $payment = $order->payments()->firstOrFail();
        $this->assertSame('paid', $payment->status);
        $this->assertSame('APPROVED', $payment->provider_status);
        $this->assertSame($payment->merchant_reference, $payment->provider_reference);
        $this->assertNull($order->fresh()->payment_expires_at);
        Notification::assertSentToTimes($order->user, PaymentConfirmed::class, 1);
    }

    public function test_other_payway_statuses_never_pay_the_order(): void
    {
        $order = $this->abaOrder();

        foreach (['PENDING', 'DECLINED', 'CANCELLED', 'REFUNDED'] as $status) {
            $this->travel(10)->seconds();
            $this->payWaySays($status, (float) $order->total, statusCode: 7);
            $this->assertSame('pending', $this->checkNow($order)['payment_status'], $status);
        }

        // APPROVED with a code other than 0 is not trusted either
        $this->travel(10)->seconds();
        $this->payWaySays('APPROVED', (float) $order->total, statusCode: 3);
        $this->assertSame('pending', $this->checkNow($order)['payment_status']);
    }

    public function test_the_order_page_asks_payway_at_most_once_every_few_seconds(): void
    {
        $order = $this->abaOrder();

        $this->checkNow($order);
        $this->checkNow($order);
        $this->checkNow($order);
        $this->assertSame(1, $this->checkCalls());

        $this->travel(6)->seconds();
        $this->checkNow($order);
        $this->assertSame(2, $this->checkCalls());
    }

    public function test_a_different_amount_is_refused_and_flagged_for_the_staff(): void
    {
        $order = $this->abaOrder();
        $this->payWaySays('APPROVED', (float) $order->total - 0.01);

        $this->assertSame('pending', $this->checkNow($order)['payment_status']);

        $payment = $order->payments()->firstOrFail();
        $this->assertSame('pending', $payment->status);
        $this->assertStringContainsString('not accepted', $payment->note);
        $this->assertSame(1, $payment->events()->where('type', 'refused')->count());
    }

    public function test_a_paid_amount_that_differs_from_the_total_is_refused(): void
    {
        $order = $this->abaOrder();
        $this->payWaySays('APPROVED', (float) $order->total, paid: 0.10);

        $this->assertSame('pending', $this->checkNow($order)['payment_status']);
    }

    public function test_a_customer_cannot_check_someone_elses_order(): void
    {
        $order = $this->abaOrder();

        Sanctum::actingAs($this->makeCustomer());
        $this->postJson("/api/v1/orders/{$order->id}/payment/check")->assertNotFound();
        $this->assertSame(0, $this->checkCalls());
    }

    // ---- PayWay's callback ----

    public function test_a_signed_callback_is_verified_with_check_transaction_before_paying(): void
    {
        Notification::fake();
        $order = $this->abaOrder();
        $payment = $order->payments()->firstOrFail();
        $this->payWaySays('APPROVED', (float) $order->total);

        $this->sendCallback($this->callbackFor($payment))->assertOk()->assertJsonPath('data.payment_status', 'paid');

        $this->assertSame(1, $this->checkCalls());
        $this->assertSame('paid', $order->fresh()->payment_status);

        // The same callback again: nothing changes, the customer is told only once
        $this->sendCallback($this->callbackFor($payment))->assertOk();
        Notification::assertSentToTimes($order->user, PaymentConfirmed::class, 1);
        $this->assertSame(2, $payment->events()->where('type', 'callback')->count());
    }

    public function test_a_callback_alone_never_pays_the_order(): void
    {
        $order = $this->abaOrder();
        $payment = $order->payments()->firstOrFail();

        // Correctly signed "paid" callback, but Check transaction still says PENDING
        $this->payWaySays('PENDING', (float) $order->total, statusCode: 2);
        $this->sendCallback($this->callbackFor($payment))->assertOk()->assertJsonPath('data.payment_status', 'pending');

        $this->assertSame('pending', $order->fresh()->payment_status);
    }

    public function test_a_callback_with_a_wrong_or_missing_signature_is_refused(): void
    {
        $order = $this->abaOrder();
        $payment = $order->payments()->firstOrFail();
        $this->payWaySays('APPROVED', (float) $order->total);

        $this->sendCallback($this->callbackFor($payment), 'not-the-signature')->assertUnauthorized();
        $this->sendCallback($this->callbackFor($payment), '')->assertUnauthorized();

        // A changed field breaks the signature
        $fields = $this->callbackFor($payment);
        ksort($fields);
        $signature = base64_encode(hash_hmac('sha512', implode('', array_map('strval', $fields)), self::API_KEY, true));
        $this->sendCallback(['total_amount' => 0.01] + $fields, $signature)->assertUnauthorized();

        $this->assertSame(0, $this->checkCalls());
        $this->assertSame('pending', $order->fresh()->payment_status);
    }

    public function test_a_callback_for_an_unknown_payment_is_not_found(): void
    {
        $this->sendCallback(['tran_id' => 'PAY-NOPE', 'status' => 0])->assertNotFound();
        $this->assertSame(0, $this->checkCalls());
    }

    public function test_the_callback_route_does_nothing_in_simulated_mode(): void
    {
        config(['payments.mode' => 'simulated']);

        $this->sendCallback(['tran_id' => 'PAY-X', 'status' => 0])->assertNotFound();
    }

    // ---- expiry ----

    public function test_an_unpaid_order_is_closed_at_payway_then_cancelled(): void
    {
        $order = $this->abaOrder();
        $order->update(['payment_expires_at' => now()->subMinute()]);
        $this->payWaySays('CANCELLED', (float) $order->total, statusCode: 7);

        Artisan::call('orders:expire-unpaid');

        Http::assertSent(fn (Request $request) => str_ends_with($request->url(), '/close-transaction')
            && $request['tran_id'] === $order->payments()->first()->merchant_reference);
        $this->assertSame('cancelled', $order->fresh()->status);
        $this->assertSame('cancelled', $order->payments()->first()->status);
    }

    public function test_a_payment_made_just_before_the_expiry_still_counts(): void
    {
        $order = $this->abaOrder();
        $order->update(['payment_expires_at' => now()->subMinute()]);
        // The callback got lost, but PayWay has the payment
        $this->payWaySays('APPROVED', (float) $order->total);

        Artisan::call('orders:expire-unpaid');

        $this->assertSame('pending', $order->fresh()->status);
        $this->assertSame('paid', $order->fresh()->payment_status);
    }

    public function test_when_payway_is_down_the_expiry_waits_but_not_forever(): void
    {
        $order = $this->abaOrder();
        $order->update(['payment_expires_at' => now()->subMinute()]);
        Http::fake(fn () => throw new ConnectionException('timeout'));

        Artisan::call('orders:expire-unpaid');
        $this->assertSame('pending', $order->fresh()->status); // maybe paid: wait for the next run

        $this->travel(2)->hours();
        Artisan::call('orders:expire-unpaid');
        $this->assertSame('cancelled', $order->fresh()->status);
    }

    public function test_money_arriving_after_the_cancel_is_flagged_not_marked_paid(): void
    {
        $order = $this->abaOrder();
        $order->update(['payment_expires_at' => now()->subMinute()]);
        Artisan::call('orders:expire-unpaid');
        $this->assertSame('cancelled', $order->fresh()->status);

        // Somehow PayWay reports it paid afterwards
        $payment = $order->payments()->firstOrFail();
        $this->payWaySays('APPROVED', (float) $order->total);
        $this->sendCallback($this->callbackFor($payment))->assertOk();

        $payment->refresh();
        $this->assertSame('cancelled', $payment->status);
        $this->assertSame('cancelled', $order->fresh()->payment_status);
        $this->assertStringContainsString('refund', $payment->note);
    }

    // ---- the simulated bank ----

    public function test_the_simulated_bank_is_refused_on_a_production_server(): void
    {
        config(['payments.mode' => 'simulated']);
        $this->getJson('/api/v1/payments/methods')->assertJsonPath('data.methods', ['cod', 'khqr', 'aba', 'acleda']);

        $this->app->detectEnvironment(fn () => 'production');
        $this->getJson('/api/v1/payments/methods')->assertJsonPath('data.methods', ['cod']);
    }
}
