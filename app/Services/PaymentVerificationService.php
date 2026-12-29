<?php

namespace App\Services;

use App\Events\AdminCountsChanged;
use App\Models\Payment;
use App\Notifications\PaymentFlaggedForStaff;
use App\Payments\PaymentGateway;
use App\Payments\PaymentManager;
use App\Payments\ProviderStatus;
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

        $this->askProvider($payment, $gateway);

        return $payment->fresh();
    }

    // Asks the provider, saves what it said and confirms or flags the payment. Returns the provider's answer.
    private function askProvider(Payment $payment, PaymentGateway $gateway): ProviderStatus
    {
        $result = $gateway->checkStatus($payment);
        $payment->update([
            'checked_at' => now(),
            'provider_status' => $result->providerStatus ?? $payment->provider_status,
        ]);

        if (! $result->isPaid()) {
            return $result;
        }

        if ($payment->status === 'cancelled') {
            $this->flag($payment, $result, 'paid_after_cancel', 'Paid at the provider AFTER the order was cancelled. Check it and refund the customer.');

            return $result;
        }

        // The money must arrive in our currency: a different or missing one is not accepted automatically
        $expectedCurrency = strtoupper($payment->currency ?? 'USD');
        if (strtoupper((string) $result->currency) !== $expectedCurrency) {
            $this->flag($payment, $result, 'wrong_currency', 'Paid at the provider in "'.($result->currency ?: 'no currency').'" instead of '.$expectedCurrency.'. Not accepted: check it and refund the customer.');

            return $result;
        }

        if ($result->amountCents === null) {
            $this->flag($payment, $result, 'no_amount', 'Paid at the provider, but without an amount. Not accepted: check it by hand.');

            return $result;
        }

        // Flagged before: a staff member decides, even if this answer looks right now
        if ($payment->flagged_at !== null) {
            return $result;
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
            $errors = $e->errors();
            $reason = match (true) {
                isset($errors['amount']) => 'amount_mismatch',
                isset($errors['order']) => 'paid_after_cancel',
                default => 'not_accepted',
            };
            $this->flag($payment, $result, $reason, 'Paid at the provider but not accepted: '.collect($errors)->flatten()->first().' Check it and refund the customer.');
        }

        return $result;
    }

    /**
     * Before the expiry job cancels an unpaid order: close the payment at the provider FIRST (so nothing
     * can be paid any more), then ask one last time (a payment made just before the close still counts).
     * Returns true when the order may be cancelled now: closed AND a clear "not paid". If the last question
     * gets no clear answer, the customer may have paid just before the close: the order waits for the next run.
     */
    public function readyToExpire(Payment $payment): bool
    {
        $gateway = $this->payments->gatewayFor($payment);
        $closed = $gateway->cancel($payment) || $this->wasClosedBefore($payment);

        // The simulated bank cannot be asked: there, closing is enough
        $answer = $gateway->canCheckStatus() ? $this->askProvider($payment, $gateway) : null;
        $payment = $payment->fresh();
        if ($payment->status === 'paid') {
            return false;
        }

        // Money arrived but was not accepted: the order waits for a staff decision
        // (confirm by hand, or cancel and refund). The expiry job must not decide for them.
        if ($payment->hasOpenFlag()) {
            return false;
        }

        if ($closed && ($answer === null || $this->allowsExpiry($answer))) {
            return true;
        }

        // The provider could not be reached or gave no clear answer: try again on the next run,
        // but do not hold the stock forever
        $expiresAt = $payment->order->payment_expires_at;

        return $expiresAt === null || $expiresAt->lt(now()->subHour());
    }

    // An earlier run closed it (the payment's diary says "00 Success!"), but got no clear answer after that.
    // The provider may refuse to close it a second time.
    private function wasClosedBefore(Payment $payment): bool
    {
        return $payment->events()
            ->where('type', 'close')
            ->where('http_status', 200)
            ->where('result', 'like', '00%')
            ->exists();
    }

    // Is this a clear answer that lets a CLOSED payment expire? No answer, an error or a half answer is not.
    // readyToExpire() has already kept every payment that is paid or waits for staff.
    private function allowsExpiry(ProviderStatus $answer): bool
    {
        $word = (string) $answer->providerStatus;

        return match ($answer->state) {
            ProviderStatus::CANCELLED => true,
            // Paid, but not accepted, and no open flag any more: staff already reviewed it, so expiry goes on
            ProviderStatus::PAID => true,
            // No status at all, or "APPROVED" with an error code, contradicts itself: not clear
            ProviderStatus::PENDING => $word !== '' && $word !== 'APPROVED',
            // PayWay's code 6 "tran_id not found": nobody ever started to pay it
            ProviderStatus::UNKNOWN => preg_match('/^6\b/', $word) === 1,
            default => false,
        };
    }

    /**
     * Money we could not accept automatically. The payment stays UNPAID (never marked paid here):
     * it is flagged for the staff, who decide on the admin Payments page.
     * The first flag notifies the staff with payments.verify, exactly once.
     */
    private function flag(Payment $payment, ProviderStatus $result, string $reason, string $message): void
    {
        if ($payment->note === $message) {
            return; // already flagged (the order page asks again every few seconds)
        }

        $received = [
            'flag_reason' => $reason,
            'received_amount' => $result->amountCents === null ? null : $result->amountCents / 100,
            'received_currency' => $result->currency ? mb_substr(strtoupper($result->currency), 0, 3) : null,
            'received_reference' => $result->providerReference ? mb_substr($result->providerReference, 0, 100) : null,
        ];

        // Only one request can set flagged_at (two polls at the same moment cannot both notify)
        $isFirstFlag = Payment::whereKey($payment->id)
            ->whereNull('flagged_at')
            ->update([...$received, 'flagged_at' => now(), 'note' => $message, 'updated_at' => now()]) === 1;

        if (! $isFirstFlag) {
            // Flagged before: keep the newest details while staff have not decided yet
            $payment->update($payment->hasOpenFlag() ? [...$received, 'note' => $message] : ['note' => $message]);
        }

        $payment->events()->create(['type' => 'refused', 'result' => 'needs staff', 'data' => ['message' => $message]]);
        Log::warning("Payment {$payment->merchant_reference}: {$message}");

        if ($isFirstFlag) {
            app(NotificationService::class)->toStaffWith('payments.verify', new PaymentFlaggedForStaff($payment->fresh('order')));
            AdminCountsChanged::dispatch(); // LIVE: the admin menu badge
        }
    }
}
