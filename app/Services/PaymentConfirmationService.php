<?php

namespace App\Services;

use App\Models\Order;
use App\Models\Payment;
use App\Notifications\PaymentConfirmed;
use App\Notifications\PaymentReceivedForStaff;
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
            abort(404, __('shop.payment.not_found'));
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
                    'payment' => [__('shop.payment.other_transaction')],
                ]);
            }

            if ($payment->status !== 'pending') {
                throw ValidationException::withMessages([
                    'payment' => [__('shop.payment.not_pending', ['status' => $payment->status])],
                ]);
            }

            // Money arriving for a cancelled order needs a refund by staff, so we do not mark it as paid
            if (in_array($order->status, ['cancelled', 'returned'], true)) {
                throw ValidationException::withMessages([
                    'order' => [__('shop.payment.order_cancelled')],
                ]);
            }

            // The amount must match exactly, compared in whole cents
            if ((int) round($amount * 100) !== (int) round((float) $payment->amount * 100)) {
                throw ValidationException::withMessages([
                    'amount' => [__('shop.payment.amount_mismatch')],
                ]);
            }

            // A transaction number can only ever pay one payment
            $used = Payment::where('method', $payment->method)
                ->where('provider_reference', $providerReference)
                ->where('id', '!=', $payment->id)
                ->exists();

            if ($used) {
                throw ValidationException::withMessages([
                    'provider_reference' => [__('shop.payment.reference_used')],
                ]);
            }

            $payment->update([
                'status' => 'paid',
                'paid_at' => now(),
                'provider_reference' => $providerReference,
            ]);

            // The order no longer expires, because it is paid
            $order->update([
                'payment_status' => 'paid',
                'payment_expires_at' => null,
            ]);

            // Notifications. This line is only reached the FIRST time a payment is confirmed:
            // a repeated confirmation returned early above, so it never notifies twice.
            $order->user->notify(new PaymentConfirmed($order, $payment->method));
            app(NotificationService::class)->toStaffWith('payments.view', new PaymentReceivedForStaff($order, $payment->method));

            return [$payment, false];
        });
    }
}
