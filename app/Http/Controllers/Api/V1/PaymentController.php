<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\Payment;
use App\Payments\PaymentManager;
use App\Services\PaymentConfirmationService;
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
        // This route only exists in sandbox mode
        if (! $payments->isSandbox()) {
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
            'amount'             => ['required', 'numeric', 'min:0'],
            'status'             => ['required', 'in:paid'],
        ]);

        [$payment, $alreadyProcessed] = $confirmations->confirm(
            $data['merchant_reference'],
            $data['provider_reference'],
            (float) $data['amount'],
        );

        return response()->json([
            'message' => $alreadyProcessed ? 'Payment was already processed' : 'Payment confirmed',
            'data'    => [
                'order_number'   => $payment->order->order_number,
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
        if (! $payments->isSandbox() || ! app()->environment('local')) {
            abort(404);
        }

        // Only a sandbox payment of one of the customer's own orders
        $payment = Payment::where('merchant_reference', $reference)
            ->where('is_sandbox', true)
            ->whereHas('order', fn($query) => $query->where('user_id', $request->user()->id))
            ->firstOrFail();

        if ($payment->status === 'paid') {
            return response()->json(['message' => 'Payment was already processed']);
        }

        $confirmations->confirm(
            $payment->merchant_reference,
            'SBX-' . Str::upper(Str::random(12)),
            (float) $payment->amount,
        );

        return response()->json(['message' => 'Sandbox payment completed']);
    }
}
