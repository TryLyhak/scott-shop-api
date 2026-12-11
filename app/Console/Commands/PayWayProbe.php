<?php

namespace App\Console\Commands;

use App\Payments\PayWay\PayWaySignature;
use Illuminate\Console\Command;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;

/**
 * Talks to the PayWay SANDBOX with the keys in .env and prints PayWay's real answers,
 * so we can see the exact response fields before writing the code that reads them.
 *
 * Nothing secret is printed: the merchant ID, the API key and every hash are replaced by
 * [hidden], and the QR picture is removed. It never touches the database or any order.
 *
 *   php artisan payway:probe               create a $0.10 test payment, check it, close it, check again
 *   php artisan payway:probe --keep        the same, but leave it open (to try paying it)
 *   php artisan payway:probe --check=ID    only check this transaction id
 *   php artisan payway:probe --close=ID    only close this transaction id
 *   php artisan payway:probe --option=abapay_khqr    try another payment_option for the test purchase
 */
class PayWayProbe extends Command
{
    protected $signature = 'payway:probe
        {--keep : Leave the test payment open instead of closing it}
        {--check= : Only check this transaction id}
        {--close= : Only close this transaction id}
        {--option=abapay_khqr_deeplink : The payment_option of the test purchase (abapay_khqr_deeplink or abapay_khqr)}';

    // Only the QR options we may use (no cards: the shop does not take them)
    private const OPTIONS = ['abapay_khqr_deeplink', 'abapay_khqr'];

    protected $description = 'Try the ABA PayWay sandbox with the keys in .env and print its answers (secrets hidden)';

    private string $merchantId = '';

    private string $apiKey = '';

    private bool $wrongDomainSeen = false;

    public function handle(): int
    {
        $this->merchantId = (string) config('payments.payway.merchant_id');
        $this->apiKey = (string) config('payments.payway.api_key');

        if ($this->merchantId === '' || $this->apiKey === '') {
            $this->error('PAYWAY_MERCHANT_ID and PAYWAY_API_KEY must be set in .env (then run: php artisan config:clear).');

            return self::FAILURE;
        }

        $option = (string) $this->option('option');
        if (! in_array($option, self::OPTIONS, true)) {
            $this->error('--option must be one of: '.implode(', ', self::OPTIONS));

            return self::FAILURE;
        }

        $this->line('PayWay SANDBOX: '.config('payments.payway.sandbox_url'));
        $this->line('Secrets are shown as [hidden]. Copy everything below when you report the result.');

        if ($id = $this->option('check')) {
            $this->transactionCall('check-transaction-2', (string) $id);
        } elseif ($id = $this->option('close')) {
            $this->transactionCall('close-transaction', (string) $id);
        } else {
            // Our real references look like PAY-XXXXXXXXXXXXXX (18 characters, PayWay allows 20)
            $tranId = 'PRB-'.Str::upper(Str::random(14));

            $created = $this->purchase($tranId, $option);
            $this->transactionCall('check-transaction-2', $tranId);

            if ($created && ! $this->option('keep')) {
                $this->transactionCall('close-transaction', $tranId);
                $this->transactionCall('check-transaction-2', $tranId);
            } elseif ($created) {
                $this->newLine();
                $this->info("Left open: {$tranId}. Later run: php artisan payway:probe --check={$tranId}");
            }
        }

        if ($this->wrongDomainSeen) {
            $this->newLine();
            $this->error('PayWay answered "wrong domain": this computer\'s public IP address (or your domain) is not whitelisted.');
            $this->error('Ask the PayWay integration team to whitelist it for your SANDBOX merchant, then run the probe again.');

            return self::FAILURE;
        }

        return self::SUCCESS;
    }

    // POST /api/payment-gateway/v1/payments/purchase (multipart/form-data) with a QR option
    private function purchase(string $tranId, string $option): bool
    {
        $params = [
            'req_time' => PayWaySignature::requestTime(),
            'merchant_id' => $this->merchantId,
            'tran_id' => $tranId,
            'amount' => '0.10',
            'payment_option' => $option,
            'currency' => 'USD',
            'lifetime' => '5', // minutes (PayWay's minimum is 3)
        ];
        $params['hash'] = PayWaySignature::forRequest($params, PayWaySignature::PURCHASE_FIELDS, $this->apiKey);

        $response = $this->send('purchase', $params, multipart: true);

        return $response !== null && $response->successful();
    }

    // check-transaction-2 or close-transaction (JSON): req_time + merchant_id + tran_id
    private function transactionCall(string $endpoint, string $tranId): void
    {
        $params = [
            'req_time' => PayWaySignature::requestTime(),
            'merchant_id' => $this->merchantId,
            'tran_id' => $tranId,
        ];
        $params['hash'] = PayWaySignature::forRequest($params, PayWaySignature::TRANSACTION_FIELDS, $this->apiKey);

        $this->send($endpoint, $params, multipart: false);
    }

    private function send(string $endpoint, array $params, bool $multipart): ?Response
    {
        $url = config('payments.payway.sandbox_url').'/api/payment-gateway/v1/payments/'.$endpoint;

        $this->newLine();
        $this->info("=== {$endpoint} ===");
        $this->line('Request ('.($multipart ? 'multipart/form-data' : 'JSON').'): '.$this->show($params));

        try {
            $request = Http::timeout((int) config('payments.payway.timeout_seconds'));
            $response = ($multipart ? $request->asMultipart() : $request->asJson())->post($url, $params);
        } catch (ConnectionException $e) {
            $this->error('Could not reach PayWay: '.$this->hide($e->getMessage()));

            return null;
        }

        $this->line('HTTP status: '.$response->status());
        $this->line('Content-Type: '.$response->header('Content-Type'));

        $body = $response->body();
        if (Str::contains(Str::lower($body), 'wrong domain')) {
            $this->wrongDomainSeen = true;
        }

        $json = $response->json();
        if (is_array($json)) {
            $this->line('Body (JSON):');
            $this->line($this->show($json));
        } else {
            // An HTML page (e.g. the hosted checkout) or plain text: the start of it, without tags
            $text = trim(preg_replace('/\s+/', ' ', strip_tags($body)) ?? '');
            $this->line('Body (not JSON, first 800 characters of the text): '.$this->hide(Str::limit($text, 800)));
        }

        return $response;
    }

    // Pretty JSON with the secrets hidden and long values shortened
    private function show(array $data): string
    {
        return (string) json_encode($this->clean($data), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    }

    private function clean(mixed $value, string $key = ''): mixed
    {
        if (is_array($value)) {
            $cleaned = [];
            foreach ($value as $childKey => $child) {
                $cleaned[$childKey] = $this->clean($child, (string) $childKey);
            }

            return $cleaned;
        }

        if (! is_string($value)) {
            return $value; // numbers, true/false, null are shown as they are
        }

        if (in_array(Str::lower($key), ['hash', 'merchant_id', 'api_key'], true)) {
            return '[hidden]';
        }

        // The QR picture (base64 PNG) is big and not needed to read the answer
        if (Str::lower($key) === 'qrimage') {
            return '[image removed, '.strlen($value).' characters]';
        }

        $value = $this->hide($value);

        // A base64 picture (qrImage) is huge: show only its start and its length
        return strlen($value) > 300 ? substr($value, 0, 60).'... ('.strlen($value).' characters)' : $value;
    }

    // Replaces the merchant ID and API key wherever they appear inside a text (e.g. inside a QR string)
    private function hide(string $text): string
    {
        return str_replace(
            array_filter([$this->apiKey, $this->merchantId]),
            '[hidden]',
            $text,
        );
    }
}
