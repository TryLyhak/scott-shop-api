<?php

namespace App\Services;

use App\Models\Order;
use App\Models\Payment;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class PaymentConfirmationService
{
    // Marks an online payment as paid after a verified confirmation.
    // Returns [payment, alreadyProcessed].
    public function confirm(string $merchantReference, string $providerReference, float $amount): array
    {
        $orderId = Payment::where('merchant_reference', $merchantReference)->value('order_id');

        if (! $orderId) {
            abort(404, 'Payment not found.');
        }

        return DB::transaction(function () use ($orderId, $merchantReference, $providerReference, $amount) {
            // Lock the order first, then the payment (the same order as the cancel code, which avoids deadlocks)
            $order = Order::lockForUpdate()->findOrFail($orderId);
            $payment = Payment::where('merchant_reference', $merchantReference)->lockForUpdate()->firstOrFail();

            // The same confirmation arriving twice must not change anything
            if ($payment->status === 'paid') {
                if ($payment->provider_reference === $providerReference) {
                    return [$payment, true];
                }

                throw ValidationException::withMessages([
                    'payment' => ['This payment was already completed with a different transaction.'],
                ]);
            }

            if ($payment->status !== 'pending') {
                throw ValidationException::withMessages([
                    'payment' => ["A {$payment->status} payment can no longer be completed."],
                ]);
            }

            // Money arriving for a cancelled order needs a refund by staff, so we do not mark it as paid
            if (in_array($order->status, ['cancelled', 'returned'], true)) {
                throw ValidationException::withMessages([
                    'order' => ['This order was cancelled, so the payment cannot be applied to it.'],
                ]);
            }

            // The amount must match exactly, compared in whole cents
            if ((int) round($amount * 100) !== (int) round((float) $payment->amount * 100)) {
                throw ValidationException::withMessages([
                    'amount' => ['The amount does not match the payment.'],
                ]);
            }

            // A transaction number can only ever pay one payment
            $used = Payment::where('method', $payment->method)
                ->where('provider_reference', $providerReference)
                ->where('id', '!=', $payment->id)
                ->exists();

            if ($used) {
                throw ValidationException::withMessages([
                    'provider_reference' => ['This transaction number was already used.'],
                ]);
            }

            $payment->update([
                'status'             => 'paid',
                'paid_at'            => now(),
                'provider_reference' => $providerReference,
            ]);

            // The order no longer expires, because it is paid
            $order->update([
                'payment_status'     => 'paid',
                'payment_expires_at' => null,
            ]);

            return [$payment, false];
        });
    }
}
