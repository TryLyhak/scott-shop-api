<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\Order;
use App\Models\Payment;
use App\Payments\PaymentManager;
use App\Payments\PayWay\PayWayGateway;
use App\Services\PaymentConfirmationService;
use App\Services\PaymentVerificationService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

class PaymentController extends Controller
{
    // GET /api/v1/payments/methods  (public): which payment methods work right now
    public function methods(PaymentManager $payments): JsonResponse
    {
        $online = [];

        foreach (config('payments.methods') as $method) {
            try {
                $payments->gateway($method);
                $online[] = $method;
            } catch (\Throwable) {
                // This method cannot be used right now (for example, live mode without a live gateway)
            }
        }

        return response()->json([
            'data' => [
                // simulated | sandbox | production: the shop shows a "sandbox" label unless production
                'mode' => $payments->mode(),
                'sandbox' => $payments->isSandbox(),
                'methods' => ['cod', ...$online],
            ],
        ]);
    }

    // POST /api/v1/payments/sandbox/confirm  (public, but protected by a signature).
    // It has the same shape as a real bank callback: the body is signed with a secret.
    public function sandboxConfirm(
        Request $request,
        PaymentManager $payments,
        PaymentConfirmationService $confirmations,
    ): JsonResponse {
        // This route only works with the simulated bank
        if (! $payments->isSimulated()) {
            abort(404);
        }

        // Verify the signature BEFORE reading anything else, so unsigned requests learn nothing
        $secret = (string) config('payments.sandbox_secret');
        $given = (string) $request->header('X-Signature', '');
        $expected = $secret !== '' ? hash_hmac('sha256', $request->getContent(), $secret) : '';

        if ($secret === '' || ! hash_equals($expected, $given)) {
            return response()->json(['message' => 'Invalid signature.'], 401);
        }

        $data = $request->validate([
            'merchant_reference' => ['required', 'string', 'max:64'],
            'provider_reference' => ['required', 'string', 'max:100', 'regex:/^[A-Za-z0-9_\-]+$/'],
            'amount' => ['required', 'numeric', 'min:0'],
            'status' => ['required', 'in:paid'],
        ]);

        [$payment, $alreadyProcessed] = $confirmations->confirm(
            $data['merchant_reference'],
            $data['provider_reference'],
            (float) $data['amount'],
        );

        return response()->json([
            'message' => $alreadyProcessed ? __('shop.payment.already_processed') : __('shop.payment.confirmed'),
            'data' => [
                'order_number' => $payment->order->order_number,
                'payment_status' => $payment->status,
            ],
        ]);
    }

    // POST /api/v1/payments/sandbox/{reference}/simulate  (needs a login).
    // A demo button: the sandbox "bank" confirms the customer's own payment. It accepts no
    // amount or status from the browser, and only works in sandbox mode on a developer machine.
    public function sandboxSimulate(
        Request $request,
        PaymentManager $payments,
        PaymentConfirmationService $confirmations,
        string $reference,
    ): JsonResponse {
        if (! $payments->isSimulated() || ! app()->environment('local')) {
            abort(404);
        }

        // Only a sandbox payment of one of the customer's own orders
        $payment = Payment::where('merchant_reference', $reference)
            ->where('is_sandbox', true)
            ->where(fn ($query) => $query->where('gateway', 'simulated')->orWhereNull('gateway'))
            ->whereHas('order', fn ($query) => $query->where('user_id', $request->user()->id))
            ->firstOrFail();

        if ($payment->status === 'paid') {
            return response()->json(['message' => __('shop.payment.already_processed')]);
        }

        $confirmations->confirm(
            $payment->merchant_reference,
            'SBX-'.Str::upper(Str::random(12)),
            (float) $payment->amount,
        );

        return response()->json(['message' => __('shop.payment.sandbox_completed')]);
    }

    // POST /api/v1/payments/payway/callback  (public, called by PayWay after a payment).
    // The callback only WAKES US UP: the order is paid only if Check transaction says so.
    public function paywayCallback(Request $request, PaymentManager $payments, PaymentVerificationService $verifier): JsonResponse
    {
        if (! $payments->usesPayWay()) {
            abort(404);
        }

        $fields = $request->json()->all();
        $gateway = PayWayGateway::fromConfig($payments->mode() === 'sandbox');

        // Verify the signature BEFORE reading anything else, so unsigned requests learn nothing
        if (! $gateway->isConfigured() || ! $gateway->isValidCallback($fields, (string) $request->header('X-PayWay-HMAC-SHA512', ''))) {
            return response()->json(['message' => 'Invalid signature.'], 401);
        }

        $payment = Payment::where('gateway', 'payway')
            ->where('merchant_reference', (string) ($fields['tran_id'] ?? ''))
            ->first();

        if (! $payment) {
            return response()->json(['message' => __('shop.payment.not_found')], 404);
        }

        $payment->events()->create([
            'type' => 'callback',
            'result' => (string) ($fields['status'] ?? ''),
            'data' => collect($fields)->only(['tran_id', 'apv', 'status', 'payment_amount', 'payment_currency', 'total_amount', 'transaction_date', 'payment_type', 'bank_name'])->all(),
        ]);

        $payment = $verifier->verify($payment, force: true);

        return response()->json(['message' => 'OK', 'data' => ['payment_status' => $payment->status]]);
    }

    // POST /api/v1/orders/{order}/payment/check  (needs a login: the order's owner).
    // The order page calls it while waiting: the server asks the provider (never the browser's word).
    public function check(Request $request, PaymentVerificationService $verifier, int $order): JsonResponse
    {
        $order = Order::where('user_id', $request->user()->id)->findOrFail($order);

        $payment = $order->payments()
            ->whereNotNull('merchant_reference')
            ->where('status', 'pending')
            ->latest('id')
            ->first();

        if ($payment) {
            $verifier->verify($payment);
        }

        return response()->json(['data' => ['payment_status' => $order->fresh()->payment_status]]);
    }
}
