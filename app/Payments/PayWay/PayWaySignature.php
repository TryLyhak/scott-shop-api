<?php

namespace App\Payments\PayWay;

use Carbon\CarbonImmutable;

/**
 * PayWay's request hash, exactly as https://developer.payway.com.kh describes it:
 * "Base64 encode of hash hmac sha512 encryption of concatenated values", with the API key:
 *     base64_encode(hash_hmac('sha512', $b4hash, $api_key, true))
 *
 * The values are joined WITHOUT separators, in a fixed order per endpoint. A field we do not
 * send counts as an empty string (it simply adds nothing). The posted values must be exactly
 * the strings that were hashed, so build the request from the same array.
 */
class PayWaySignature
{
    /**
     * Purchase (Ecommerce Checkout): the order from the docs' PHP sample.
     * Source: https://developer.payway.com.kh/ecommerce-checkout/purchase
     * Not in the hash: view_type, payment_gate.
     */
    public const PURCHASE_FIELDS = [
        'req_time', 'merchant_id', 'tran_id', 'amount', 'items', 'shipping',
        'firstname', 'lastname', 'email', 'phone', 'type', 'payment_option',
        'return_url', 'cancel_url', 'continue_success_url', 'return_deeplink',
        'currency', 'custom_fields', 'return_params', 'payout', 'lifetime',
        'additional_params', 'google_pay_token', 'skip_success_page',
        'credit_narration', 'debit_narration',
    ];

    /**
     * Check transaction, Get transaction details and Close transaction: req_time + merchant_id + tran_id.
     * Source: https://developer.payway.com.kh/ecommerce-checkout/check-transaction (and the two other pages)
     */
    public const TRANSACTION_FIELDS = ['req_time', 'merchant_id', 'tran_id'];

    /**
     * The hash for a request: the values of $fields (in that order) taken from $params.
     *
     * @param  array<string, string|int|float|null>  $params
     * @param  list<string>  $fields
     */
    public static function forRequest(array $params, array $fields, string $apiKey): string
    {
        $joined = '';
        foreach ($fields as $field) {
            $joined .= (string) ($params[$field] ?? '');
        }

        return base64_encode(hash_hmac('sha512', $joined, $apiKey, true));
    }

    /**
     * "YYYYMMDDHHmmss" in UTC, the req_time format PayWay asks for.
     */
    public static function requestTime(?\DateTimeInterface $at = null): string
    {
        return ($at ? CarbonImmutable::instance($at) : now())->utc()->format('YmdHis');
    }
}
