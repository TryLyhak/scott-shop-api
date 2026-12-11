<?php

namespace App\Services;

use App\Models\Payment;
use App\Payments\PaymentManager;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;

/**
 * Asks the provider whether a payment is paid, and confirms it ONLY on the provider's answer.
 * Used by PayWay's callback, by the order page (polling) and by the expiry job, so all three
 * follow exactly the same rules. The real confirmation (locks, once only, amount to the cent,
 * notifications) stays in PaymentConfirmationService.
 */
class PaymentVerificationService
{
    public function __construct(
        private PaymentManager $payments,
        private PaymentConfirmationService $confirmations,
    ) {}

    /**
     * $force = false (the order page): at most one question to the provider every few seconds per payment.
     * Returns the payment as it is now.
     */
    public function verify(Payment $payment, bool $force = false): Payment
    {
        // Pending: may become paid. Cancelled: a late payment must at least be noticed for a refund.
        if (! in_array($payment->status, ['pending', 'cancelled'], true)) {
            return $payment;
        }

        $gateway = $this->payments->gatewayFor($payment);
        if (! $gateway->canCheckStatus()) {
            return $payment; // the simulated bank is confirmed only by its signed route or the demo button
        }

        $interval = (int) config('payments.check_interval_seconds');
        if (! $force && $payment->checked_at && $payment->checked_at->gt(now()->subSeconds($interval))) {
            return $payment;
        }

        $result = $gateway->checkStatus($payment);
        $payment->update([
            'checked_at' => now(),
            'provider_status' => $result->providerStatus ?? $payment->provider_status,
        ]);

        if (! $result->isPaid()) {
            return $payment->fresh();
        }

        if ($payment->status === 'cancelled') {
            $this->flag($payment, 'Paid at the provider AFTER the order was cancelled. Check it and refund the customer.');

            return $payment->fresh();
        }

        // The money must arrive in our currency: a different or missing one is not accepted automatically
        $expectedCurrency = strtoupper($payment->currency ?? 'USD');
        if (strtoupper((string) $result->currency) !== $expectedCurrency) {
            $this->flag($payment, 'Paid at the provider in "'.($result->currency ?: 'no currency').'" instead of '.$expectedCurrency.'. Not accepted: check it and refund the customer.');

            return $payment->fresh();
        }

        if ($result->amountCents === null) {
            $this->flag($payment, 'Paid at the provider, but without an amount. Not accepted: check it by hand.');

            return $payment->fresh();
        }

        try {
            // The provider's amount goes in: confirm() compares it with ours in whole cents
            $this->confirmations->confirm(
                (string) $payment->merchant_reference,
                (string) $result->providerReference,
                $result->amountCents / 100,
            );
        } catch (ValidationException $e) {
            // e.g. a different amount, or the order was cancelled a moment ago
            $this->flag($payment, 'Paid at the provider but not accepted: '.collect($e->errors())->flatten()->first().' Check it and refund the customer.');
        }

        return $payment->fresh();
    }

    /**
     * Before the expiry job cancels an unpaid order: close the payment at the provider FIRST (so nothing
     * can be paid any more), then ask one last time (a payment made just before the close still counts).
     * Returns true when the order may be cancelled now.
     */
    public function readyToExpire(Payment $payment): bool
    {
        $gateway = $this->payments->gatewayFor($payment);
        $closed = $gateway->cancel($payment);

        $payment = $this->verify($payment, force: true);
        if ($payment->status === 'paid') {
            return false;
        }

        if ($closed) {
            return true;
        }

        // The provider could not be reached: try again on the next run, but do not hold the stock forever
        $expiresAt = $payment->order->payment_expires_at;

        return $expiresAt === null || $expiresAt->lt(now()->subHour());
    }

    // Money we could not accept automatically: written on the payment for the staff, and logged
    private function flag(Payment $payment, string $message): void
    {
        if ($payment->note === $message) {
            return; // already flagged (the order page asks again every few seconds)
        }

        $payment->update(['note' => $message]);
        $payment->events()->create(['type' => 'refused', 'result' => 'needs staff', 'data' => ['message' => $message]]);
        Log::warning("Payment {$payment->merchant_reference}: {$message}");
    }
}
