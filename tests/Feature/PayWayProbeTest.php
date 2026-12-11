<?php

namespace Tests\Feature;

use App\Payments\PayWay\PayWaySignature;
use Carbon\CarbonImmutable;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

// The PayWay request hash and the sandbox probe command (PayWay itself is faked: nothing leaves the computer)
class PayWayProbeTest extends TestCase
{
    private const MERCHANT = 'ec000999';

    private const API_KEY = 'test-api-key-0123456789abcdef';

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'payments.payway.merchant_id' => self::MERCHANT,
            'payments.payway.api_key' => self::API_KEY,
            'payments.payway.sandbox_url' => 'https://checkout-sandbox.payway.com.kh',
        ]);
    }

    public function test_the_purchase_hash_joins_the_values_in_the_documented_order(): void
    {
        $params = [
            // Given in a different order on purpose: the hash must follow the docs, not this array
            'currency' => 'USD',
            'payment_option' => 'abapay_khqr_deeplink',
            'amount' => '0.10',
            'lifetime' => '5',
            'tran_id' => 'PAY-ABC',
            'merchant_id' => self::MERCHANT,
            'req_time' => '20261211083000',
        ];

        // req_time, merchant_id, tran_id, amount, (items, shipping, firstname, lastname, email, phone, type),
        // payment_option, (return_url, cancel_url, continue_success_url, return_deeplink), currency,
        // (custom_fields, return_params, payout), lifetime, ... : the empty ones add nothing
        $expected = base64_encode(hash_hmac(
            'sha512',
            '20261211083000'.self::MERCHANT.'PAY-ABC'.'0.10'.'abapay_khqr_deeplink'.'USD'.'5',
            self::API_KEY,
            true,
        ));

        $this->assertSame($expected, PayWaySignature::forRequest($params, PayWaySignature::PURCHASE_FIELDS, self::API_KEY));
    }

    public function test_the_transaction_hash_is_req_time_merchant_id_tran_id(): void
    {
        $expected = base64_encode(hash_hmac('sha512', '20261211083000'.self::MERCHANT.'PAY-ABC', self::API_KEY, true));

        $hash = PayWaySignature::forRequest(
            ['tran_id' => 'PAY-ABC', 'req_time' => '20261211083000', 'merchant_id' => self::MERCHANT],
            PayWaySignature::TRANSACTION_FIELDS,
            self::API_KEY,
        );

        $this->assertSame($expected, $hash);
    }

    public function test_req_time_is_utc_in_the_payway_format(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-12-11 15:30:05', 'Asia/Phnom_Penh'));

        $this->assertSame('20261211083005', PayWaySignature::requestTime());
    }

    public function test_the_probe_prints_the_answers_without_any_secret(): void
    {
        Http::fake([
            '*/purchase' => Http::response([
                'qr_string' => '00020101021230510016abaakhppxxx@abaa0108'.self::MERCHANT.'5303840540.10',
                'abapay_deeplink' => 'abamobilebank://ababank.com?type=payway&qrcode=xyz',
                'checkout_qr_url' => 'https://checkout-sandbox.payway.com.kh/qr/abc',
                'status' => ['code' => '0', 'message' => 'Success.'],
            ]),
            '*/check-transaction-2' => Http::response(['status' => ['code' => '0', 'message' => 'Success.']]),
            '*/close-transaction' => Http::response(['status' => ['code' => '0', 'message' => 'Success.']]),
        ]);

        $exitCode = Artisan::call('payway:probe');
        $output = Artisan::output();

        $this->assertSame(0, $exitCode);
        $this->assertStringContainsString('=== purchase ===', $output);
        $this->assertStringContainsString('abamobilebank://', $output);
        $this->assertStringNotContainsString(self::MERCHANT, $output);
        $this->assertStringNotContainsString(self::API_KEY, $output);

        // Purchase, check, close, check: and every request carried the documented hash
        Http::assertSentCount(4);
        Http::assertSent(function (Request $request) {
            if (! str_ends_with($request->url(), '/check-transaction-2')) {
                return false;
            }
            $data = $request->data();

            return $data['hash'] === PayWaySignature::forRequest($data, PayWaySignature::TRANSACTION_FIELDS, self::API_KEY);
        });
    }

    public function test_the_probe_can_try_the_khqr_option_and_hides_the_qr_picture(): void
    {
        Http::fake([
            '*/purchase' => Http::response([
                'qrString' => '000201010212',
                'qrImage' => 'data:image/png;base64,'.str_repeat('A', 500),
                'status' => ['code' => '00', 'message' => 'Success!'],
            ]),
            '*' => Http::response(['status' => ['code' => '00', 'message' => 'Success!']]),
        ]);

        $this->assertSame(0, Artisan::call('payway:probe', ['--option' => 'abapay_khqr']));
        $output = Artisan::output();

        $this->assertStringContainsString('[image removed', $output);
        $this->assertStringNotContainsString('AAAAAAAAAA', $output);
        Http::assertSent(fn (Request $request) => str_ends_with($request->url(), '/purchase')
            && collect($request->data())->firstWhere('name', 'payment_option')['contents'] === 'abapay_khqr');
    }

    public function test_the_probe_refuses_options_the_shop_does_not_use(): void
    {
        Http::fake();

        $this->assertSame(1, Artisan::call('payway:probe', ['--option' => 'cards']));
        Http::assertNothingSent();
    }

    public function test_the_probe_says_clearly_when_the_ip_is_not_whitelisted(): void
    {
        Http::fake(['*' => Http::response(['status' => ['code' => '6', 'message' => 'wrong domain']], 403)]);

        $exitCode = Artisan::call('payway:probe', ['--check' => 'PAY-ABC']);

        $this->assertSame(1, $exitCode);
        $this->assertStringContainsString('not whitelisted', Artisan::output());
    }

    public function test_the_probe_refuses_to_run_without_keys(): void
    {
        config(['payments.payway.api_key' => null]);
        Http::fake();

        $this->assertSame(1, Artisan::call('payway:probe'));
        $this->assertStringContainsString('PAYWAY_API_KEY', Artisan::output());
        Http::assertNothingSent();
    }
}
