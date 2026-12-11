<?php

namespace App\Payments\PayWay;

use App\Models\Order;
use App\Models\Payment;
use App\Payments\PaymentGateway;
use App\Payments\PaymentProviderException;
use App\Payments\ProviderStatus;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * ABA PayWay (https://developer.payway.com.kh): the customer scans the QR (KHQR, any banking app)
 * or taps "Open in ABA Mobile". We never trust a callback or the browser on its own: a payment
 * is paid only when Check transaction says APPROVED and the amount matches to the cent.
 *
 * The answers below are read with the field names PayWay really returned in the sandbox
 * (php artisan payway:probe, 2026-12-11):
 *   purchase: { qrString, qrImage, abapay_deeplink, status: { code: "00", message } }
 *   check:    { data: { payment_status: "CANCELLED", payment_status_code: 7, total_amount: 0.1,
 *               payment_amount: 0, payment_currency: "", apv, ... }, status: { code: "00" } }
 *             and right after the purchase: { status: { code: 6, message: "tran_id not found" } }
 */
class PayWayGateway implements PaymentGateway
{
    private const PATH = '/api/payment-gateway/v1/payments/';

    public function __construct(
        private string $baseUrl,
        private string $merchantId,
        private string $apiKey,
        private string $callbackKey,
        private bool $sandbox,
        private int $timeoutSeconds = 20,
        private ?string $callbackUrl = null,
    ) {}

    /** Built from config/payments.php: the sandbox or the production address and the keys from .env. */
    public static function fromConfig(bool $sandbox): self
    {
        $config = config('payments.payway');
        $apiKey = (string) ($config['api_key'] ?? '');

        return new self(
            baseUrl: (string) ($sandbox ? $config['sandbox_url'] : $config['production_url']),
            merchantId: (string) ($config['merchant_id'] ?? ''),
            apiKey: $apiKey,
            callbackKey: (string) ($config['callback_key'] ?: $apiKey),
            sandbox: $sandbox,
            timeoutSeconds: (int) ($config['timeout_seconds'] ?? 20),
            callbackUrl: $config['callback_url'] ?: null,
        );
    }

    public function name(): string
    {
        return 'payway';
    }

    public function isSandbox(): bool
    {
        return $this->sandbox;
    }

    public function isConfigured(): bool
    {
        return $this->merchantId !== '' && $this->apiKey !== '' && $this->baseUrl !== '';
    }

    // Purchase with "abapay_khqr_deeplink": PayWay answers JSON with the QR text and the ABA app link
    public function prepare(Order $order, Payment $payment): array
    {
        $params = [
            'req_time' => PayWaySignature::requestTime(),
            'merchant_id' => $this->merchantId,
            'tran_id' => (string) $payment->merchant_reference,
            'amount' => number_format((float) $payment->amount, 2, '.', ''),
            'payment_option' => 'abapay_khqr_deeplink',
            'currency' => $payment->currency ?? 'USD',
            // Our payment window, in minutes (PayWay's minimum is 3)
            'lifetime' => (string) max(3, (int) config('payments.window_minutes')),
        ];

        if ($this->callbackUrl) {
            $params['return_url'] = base64_encode($this->callbackUrl); // the docs: "encrypted with Base64"
        }

        $params['hash'] = PayWaySignature::forRequest($params, PayWaySignature::PURCHASE_FIELDS, $this->apiKey);

        $response = $this->send($payment, 'purchase', $params, multipart: true);
        $body = $response?->json();
        $qrString = is_array($body) ? ($body['qrString'] ?? null) : null;

        if (! $response?->successful() || $this->statusCode($body) !== '00' || ! is_string($qrString) || $qrString === '') {
            throw new PaymentProviderException('PayWay did not create the payment: '.$this->statusText($response, $body));
        }

        return [
            'qr_payload' => $qrString,
            'deeplink' => is_string($body['abapay_deeplink'] ?? null) ? $body['abapay_deeplink'] : null,
            'provider_status' => 'PENDING',
        ];
    }

    public function canCheckStatus(): bool
    {
        return $this->isConfigured();
    }

    // Check transaction (check-transaction-2). Every unclear answer means "not paid (yet)".
    public function checkStatus(Payment $payment): ProviderStatus
    {
        $response = $this->send($payment, 'check-transaction-2', $this->transactionParams($payment));
        $body = $response?->json();

        // Not reachable, an HTTP error, or a status code other than "00" (e.g. 6 "tran_id not found"
        // right after the purchase): we know nothing, so the payment simply stays pending
        if (! $response?->successful() || $this->statusCode($body) !== '00' || ! is_array($body['data'] ?? null)) {
            return new ProviderStatus(ProviderStatus::UNKNOWN, providerStatus: $this->statusText($response, $body));
        }

        $data = $body['data'];
        $status = strtoupper((string) ($data['payment_status'] ?? ''));

        // APPROVED with code 0 is the only "paid" (PayWay's KHQR guideline: payment_status_code 0 = success)
        if ($status === 'APPROVED' && (string) ($data['payment_status_code'] ?? '') === '0') {
            return new ProviderStatus(
                ProviderStatus::PAID,
                amountCents: $this->paidAmountCents($data, $payment),
                providerReference: (string) $payment->merchant_reference,
                providerStatus: $status,
            );
        }

        return new ProviderStatus(
            $status === 'CANCELLED' ? ProviderStatus::CANCELLED : ProviderStatus::PENDING,
            providerStatus: $status !== '' ? $status : null,
        );
    }

    // Close transaction: after this PayWay refuses (or reverses) any late payment
    public function cancel(Payment $payment): bool
    {
        if (! $this->isConfigured()) {
            return false;
        }

        $response = $this->send($payment, 'close-transaction', $this->transactionParams($payment));

        return $response?->successful() === true && $this->statusCode($response->json()) === '00';
    }

    /**
     * PayWay's callback signature, as the docs' "Verify Callback Signature" sample does it:
     * sort the posted fields by name, join their values (arrays as JSON), HMAC-SHA512 with the
     * secret key, base64, and compare with the X-PayWay-HMAC-SHA512 header.
     *
     * @param  array<string, mixed>  $fields
     */
    public function isValidCallback(array $fields, string $signature): bool
    {
        if ($this->callbackKey === '' || $signature === '' || $fields === []) {
            return false;
        }

        ksort($fields);
        $joined = '';
        foreach ($fields as $value) {
            $joined .= is_array($value) ? (string) json_encode($value) : (string) $value;
        }

        return hash_equals(base64_encode(hash_hmac('sha512', $joined, $this->callbackKey, true)), $signature);
    }

    /**
     * The amount PayWay says was paid, in cents. total_amount is what the transaction was for.
     * When PayWay also reports payment_amount in the same currency, that must agree too:
     * if it does not, we return it, so the cent check refuses the payment.
     *
     * @param  array<string, mixed>  $data
     */
    private function paidAmountCents(array $data, Payment $payment): ?int
    {
        if (! is_numeric($data['total_amount'] ?? null)) {
            return null;
        }

        $total = (int) round((float) $data['total_amount'] * 100);
        $sameCurrency = strtoupper((string) ($data['payment_currency'] ?? '')) === strtoupper($payment->currency ?? 'USD');

        if ($sameCurrency && is_numeric($data['payment_amount'] ?? null)) {
            $paid = (int) round((float) $data['payment_amount'] * 100);

            return $paid === $total ? $total : $paid;
        }

        return $total;
    }

    /** @return array<string, string> req_time, merchant_id, tran_id and their hash */
    private function transactionParams(Payment $payment): array
    {
        $params = [
            'req_time' => PayWaySignature::requestTime(),
            'merchant_id' => $this->merchantId,
            'tran_id' => (string) $payment->merchant_reference,
        ];
        $params['hash'] = PayWaySignature::forRequest($params, PayWaySignature::TRANSACTION_FIELDS, $this->apiKey);

        return $params;
    }

    // Sends one request and writes it (cleaned) into the payment's diary. Null = PayWay not reachable.
    private function send(Payment $payment, string $endpoint, array $params, bool $multipart = false): ?Response
    {
        $type = match ($endpoint) {
            'check-transaction-2' => 'check',
            'close-transaction' => 'close',
            default => $endpoint,
        };

        try {
            $request = Http::timeout($this->timeoutSeconds);
            $response = ($multipart ? $request->asMultipart() : $request->asJson())
                ->post($this->baseUrl.self::PATH.$endpoint, $params);
        } catch (Throwable $e) {
            Log::warning("PayWay {$endpoint} failed for {$payment->merchant_reference}: ".$this->clean($e->getMessage()));
            $payment->events()->create(['type' => $type, 'result' => 'unreachable', 'data' => ['request' => $this->clean($params)]]);

            return null;
        }

        $body = $response->json();
        $payment->events()->create([
            'type' => $type,
            'result' => $this->statusText($response, $body),
            'http_status' => $response->status(),
            'data' => [
                'request' => $this->clean($params),
                'response' => is_array($body) ? $this->clean($body) : $this->clean(mb_substr($response->body(), 0, 500)),
            ],
        ]);

        return $response;
    }

    private function statusCode(mixed $body): ?string
    {
        $code = is_array($body) ? ($body['status']['code'] ?? null) : null;

        return $code === null ? null : (string) $code;
    }

    // "00 Success!" or "6 tran_id not found" or "HTTP 403": short, for the diary and the logs
    private function statusText(?Response $response, mixed $body): string
    {
        if ($response === null) {
            return 'unreachable';
        }

        $code = $this->statusCode($body);
        if ($code === null) {
            return 'HTTP '.$response->status();
        }

        return mb_substr(trim($code.' '.($body['status']['message'] ?? '')), 0, 50);
    }

    // Removes the secrets (merchant ID, API key, hashes) and the big QR picture before saving anything
    private function clean(mixed $value, string $key = ''): mixed
    {
        if (is_array($value)) {
            $cleaned = [];
            foreach ($value as $childKey => $child) {
                if (in_array(strtolower((string) $childKey), ['hash', 'merchant_id', 'qrimage'], true)) {
                    continue;
                }
                $cleaned[$childKey] = $this->clean($child, (string) $childKey);
            }

            return $cleaned;
        }

        if (! is_string($value)) {
            return $value;
        }

        return str_replace(array_filter([$this->apiKey, $this->callbackKey, $this->merchantId]), '[hidden]', $value);
    }
}
