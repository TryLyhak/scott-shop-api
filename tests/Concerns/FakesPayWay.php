<?php

namespace Tests\Concerns;

use App\Models\Order;
use App\Models\Payment;
use App\Models\User;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Laravel\Sanctum\Sanctum;

/**
 * A pretend PayWay for the tests (nothing leaves the computer), shared by the ABA and KHQR tests.
 * The answers use the field names PayWay really returned (php artisan payway:probe).
 * Tests change $purchaseAnswer / $checkAnswer / $closeAnswer to make PayWay say something else.
 */
trait FakesPayWay
{
    protected const MERCHANT = 'ec000999';

    protected const API_KEY = 'test-api-key-0123456789abcdef';

    /** @var array{0: array<string, mixed>, 1: int} the JSON body and the HTTP status */
    protected array $purchaseAnswer;

    protected array $checkAnswer;

    protected array $closeAnswer;

    // Call from setUp(): sandbox mode with test keys, and PayWay faked
    protected function fakePayWay(): void
    {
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

    // An online order of one $10 product (plus delivery) paid with this method
    protected function onlineOrder(string $method, ?User $customer = null): Order
    {
        return $this->placeOrder($customer ?? $this->makeCustomer(), $this->makeProduct(['price' => 10]), 1, ['payment_method' => $method]);
    }

    /**
     * What check-transaction-2 answers (paid = the KHQR guideline's APPROVED with code 0).
     * $tranId: null = PayWay sends no tran_id field (as in the probe); a string = it sends this one.
     */
    protected function payWaySays(
        string $status,
        float $total,
        ?float $paid = null,
        int $statusCode = 0,
        string $currency = 'USD',
        ?string $tranId = null,
    ): void {
        $answerStatus = ['code' => '00', 'message' => 'Success!'];
        if ($tranId !== null) {
            $answerStatus['tran_id'] = $tranId;
        }

        $this->checkAnswer = [[
            'data' => [
                'payment_status_code' => $statusCode,
                'total_amount' => $total,
                'original_amount' => $total,
                'refund_amount' => 0,
                'discount_amount' => 0,
                'payment_amount' => $paid ?? $total,
                'payment_currency' => $currency,
                'apv' => '123456',
                'payment_status' => $status,
                'transaction_date' => '2026-12-11 21:49:19',
            ],
            'status' => $answerStatus,
        ], 200];
    }

    // The order page's "check now" (the server asks PayWay). Returns the answer's data.
    protected function checkNow(Order $order): array
    {
        Sanctum::actingAs($order->user);
        $data = $this->postJson("/api/v1/orders/{$order->id}/payment/check")->assertOk()->json('data');
        $this->app['auth']->forgetGuards();

        return $data;
    }

    // PayWay's callback, signed as its docs' sample does: fields sorted by name, values joined, HMAC-SHA512, base64
    protected function sendCallback(array $fields, ?string $signature = null)
    {
        ksort($fields);
        $signature ??= base64_encode(hash_hmac('sha512', implode('', array_map('strval', $fields)), self::API_KEY, true));

        return $this->postJson('/api/v1/payments/payway/callback', $fields, ['X-PayWay-HMAC-SHA512' => $signature]);
    }

    protected function callbackFor(Payment $payment): array
    {
        return [
            'tran_id' => $payment->merchant_reference,
            'apv' => '123456',
            'status' => 0,
            'total_amount' => (float) $payment->amount,
            'payment_currency' => 'USD',
        ];
    }

    protected function checkCalls(): int
    {
        return Http::recorded(fn (Request $request) => str_ends_with($request->url(), '/check-transaction-2'))->count();
    }

    // The fields of the purchase request PayWay received (multipart: name => value)
    protected function sentPurchaseFields(): array
    {
        $request = Http::recorded(fn (Request $request) => str_ends_with($request->url(), '/purchase'))->last()[0];

        return collect($request->data())->mapWithKeys(fn ($part) => [$part['name'] => $part['contents']])->all();
    }
}
