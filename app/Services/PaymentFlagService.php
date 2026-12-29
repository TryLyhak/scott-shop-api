<?php

namespace App\Services;

use App\Events\AdminCountsChanged;
use App\Models\Order;
use App\Models\Payment;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * What staff can do with a FLAGGED payment (the provider said "paid", but we did not accept it):
 *  - review():  "I checked it, nothing else to do" (payments.verify);
 *  - confirm(): accept it as paid by hand, after checking the PayWay portal (payments.confirm_manual,
 *               super_admin only). Never for money that came after the order was cancelled;
 *  - refund:    done by RefundService::refund(), which knows flagged payments (payments.refund).
 * A flag is closed once (reviewed_at): a second decision is refused and changes nothing.
 */
class PaymentFlagService
{
    public function __construct(
        private PaymentConfirmationService $confirmations,
        private AuditLogger $audit,
    ) {}

    /**
     * The decisions possible right now (the screen still hides those the user's role may not do).
     *
     * @return list<string> review, confirm and/or refund
     */
    public static function actionsFor(Payment $payment, ?Order $order): array
    {
        if (! $payment->hasOpenFlag() || ! $order) {
            return [];
        }

        $waitingOrder = $order->status === 'pending' && $order->payment_status === 'pending' && $payment->status === 'pending';
        $cancelledOrder = $order->status === 'cancelled' && $payment->status === 'cancelled';
        $hasRefund = $payment->relationLoaded('refund') ? $payment->refund !== null : $payment->refund()->exists();

        $actions = ['review'];
        if ($waitingOrder && $payment->flag_reason !== 'paid_after_cancel') {
            $actions[] = 'confirm';
        }
        if (! $hasRefund && ($waitingOrder || $cancelledOrder)) {
            $actions[] = 'refund';
        }

        return $actions;
    }

    // "Checked, nothing else to do" (for example it was already handled in the PayWay portal)
    public function review(User $staff, int $paymentId, string $note): Payment
    {
        return $this->locked($paymentId, function (Order $order, Payment $payment) use ($staff, $note) {
            $this->closeFlag($payment, $staff, 'reviewed', $note);
            AdminCountsChanged::dispatch(); // LIVE: the admin menu badge

            $this->audit->record(
                $staff,
                'payment.flag_reviewed',
                "Marked the flagged payment of order {$order->order_number} as reviewed.",
                $payment,
                ['order_number' => $order->order_number, 'flag_reason' => $payment->flag_reason, 'note' => $note],
            );

            return $payment;
        });
    }

    /**
     * Accepts a flagged payment as paid by hand, after the staff member checked the PayWay portal.
     * Only while the order still waits for its payment: never for a cancelled order (refund it instead).
     */
    public function confirm(User $staff, int $paymentId, string $reason): Payment
    {
        return $this->locked($paymentId, function (Order $order, Payment $payment) use ($staff, $reason) {
            if (! in_array('confirm', self::actionsFor($payment, $order), true)) {
                $this->fail(__('shop.flag.cannot_confirm'));
            }

            // The same last step as an automatic confirmation (customer and staff are told, menu badges too)
            $this->confirmations->markPaidLocked($order, $payment, $payment->received_reference);
            $this->closeFlag($payment, $staff, 'confirmed', $reason);

            $this->audit->record(
                $staff,
                'payment.confirmed_manually',
                'Confirmed by hand the flagged payment of $'.number_format((float) $payment->amount, 2)." for order {$order->order_number}.",
                $payment,
                [
                    'order_number' => $order->order_number,
                    'flag_reason' => $payment->flag_reason,
                    'amount' => (float) $payment->amount,
                    'received_amount' => $payment->received_amount === null ? null : (float) $payment->received_amount,
                    'received_currency' => $payment->received_currency,
                    'reason' => $reason,
                ],
            );

            return $payment;
        });
    }

    // Closes the flag with the staff decision. The payment row must be locked.
    public static function closeFlag(Payment $payment, User $staff, string $action, string $note): void
    {
        $payment->update([
            'reviewed_at' => now(),
            'reviewed_by' => $staff->id,
            'review_action' => $action,
            'review_note' => $note,
        ]);
    }

    /**
     * Locks the order, then the payment (the same order as every payment change), and checks
     * the flag is still open AFTER locking: two staff deciding at once cannot both get through.
     *
     * @param  callable(Order, Payment): Payment  $work
     */
    private function locked(int $paymentId, callable $work): Payment
    {
        $orderId = Payment::whereKey($paymentId)->value('order_id');
        if (! $orderId) {
            abort(404);
        }

        return DB::transaction(function () use ($orderId, $paymentId, $work) {
            $order = Order::lockForUpdate()->findOrFail($orderId);
            $payment = Payment::lockForUpdate()->findOrFail($paymentId);

            if (! $payment->hasOpenFlag()) {
                $this->fail(__('shop.flag.not_open'));
            }

            return $work($order, $payment);
        });
    }

    private function fail(string $message): never
    {
        throw ValidationException::withMessages(['payment' => [$message]]);
    }
}
