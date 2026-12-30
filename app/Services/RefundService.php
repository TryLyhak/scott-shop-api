<?php

namespace App\Services;

use App\Events\AdminCountsChanged;
use App\Models\Order;
use App\Models\Payment;
use App\Models\Refund;
use App\Models\StockMovement;
use App\Models\User;
use App\Notifications\RefundUpdated;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Full refunds of a paid payment (there are no partial refunds).
 *
 * What happens to the order depends on where it is:
 *  - not shipped yet (pending ... ready_to_ship): the order is CANCELLED and the stock always comes back;
 *  - shipped:   the order is RETURNED; staff choose to restock (default yes);
 *  - delivered: the order is RETURNED; staff choose to restock (default no);
 *  - returned (but still paid): stays returned; staff choose to restock (default no).
 * Always: the coupon use is freed, the points used come back, points earned are taken back.
 *
 * How the money goes back:
 *  - simulated (the pretend bank) and cash (Cash on Delivery): done at once -> "refunded";
 *  - payway_manual: staff must refund it by hand in the PayWay portal. Until they confirm
 *    that with complete(), the payment is "refund_pending". We never claim it happened by itself.
 */
class RefundService
{
    // Order statuses before shipping: a refund cancels the order
    private const BEFORE_SHIPPING = ['pending', 'confirmed', 'processing', 'ready_to_ship'];

    public function __construct(
        private OrderService $orders,
        private AuditLogger $audit,
    ) {}

    /**
     * What a refund would do to this order, for the admin screen (null = no refund possible).
     *
     * @return array{order_becomes: string, restock: string, restock_default: bool}|null
     */
    public static function plan(Order $order): ?array
    {
        if ($order->payment_status !== 'paid') {
            return null;
        }

        return match (true) {
            in_array($order->status, self::BEFORE_SHIPPING, true) => ['order_becomes' => 'cancelled', 'restock' => 'automatic', 'restock_default' => true],
            $order->status === 'shipped' => ['order_becomes' => 'returned', 'restock' => 'choice', 'restock_default' => true],
            $order->status === 'delivered' => ['order_becomes' => 'returned', 'restock' => 'choice', 'restock_default' => false],
            $order->status === 'returned' => ['order_becomes' => 'returned', 'restock' => 'choice', 'restock_default' => false],
            default => null, // cancelled: money that arrived late is handled with the flagged payments
        };
    }

    // How the money goes back for this payment
    public static function channelFor(Payment $payment): string
    {
        return match (true) {
            $payment->method === 'cod' => 'cash',
            $payment->gateway === 'simulated' => 'simulated',
            default => 'payway_manual', // a real provider: refunded by hand in its portal
        };
    }

    /**
     * Refunds a paid payment in full. $restock = null uses the default for the order's status.
     * Safe against doing it twice: the second call is refused and changes nothing.
     */
    public function refund(User $staff, int $paymentId, string $reason, ?bool $restock): Refund
    {
        $orderId = Payment::whereKey($paymentId)->value('order_id');
        if (! $orderId) {
            abort(404);
        }

        return DB::transaction(function () use ($staff, $paymentId, $orderId, $reason, $restock) {
            // Lock the order first, then the payment: the same order as payment confirmation and cancel
            $order = Order::lockForUpdate()->findOrFail($orderId);
            $payment = Payment::lockForUpdate()->findOrFail($paymentId);

            // Checked AFTER locking, so two staff pressing Refund at once cannot both get through
            if (Refund::where('payment_id', $payment->id)->exists()) {
                $this->fail('payment', __('shop.refund.already'));
            }

            // Money the provider received but we did not accept (flagged): cases F and G
            if ($payment->hasOpenFlag()) {
                return $this->refundFlaggedLocked($staff, $order, $payment, $reason);
            }

            // Never refund money we did not receive
            if ($payment->status !== 'paid' || $order->payment_status !== 'paid') {
                $this->fail('payment', __('shop.refund.not_paid'));
            }

            $plan = self::plan($order);
            if ($plan === null) {
                $this->fail('payment', __('shop.refund.not_possible', ['status' => $order->status]));
            }

            // Before shipping the goods never left the shop, so they always go back in stock
            $wantsRestock = $plan['restock'] === 'automatic' ? true : ($restock ?? $plan['restock_default']);

            // Extra safety: an order's items are put back by a refund only once
            $alreadyRestocked = StockMovement::where('order_id', $order->id)->where('reason', 'refund_restock')->exists();
            $restocked = $wantsRestock && ! $alreadyRestocked;

            // Coupon row first, then the products (the same lock order as checkout)
            app(CouponService::class)->lockFor($order);

            if ($restocked) {
                $this->orders->restockLocked($order, 'refund_restock', $staff);
            }

            $channel = self::channelFor($payment);
            $done = $channel !== 'payway_manual';
            $moneyStatus = $done ? 'refunded' : 'refund_pending';

            $refund = Refund::create([
                'payment_id' => $payment->id,
                'order_id' => $order->id,
                'amount' => $payment->amount,
                'currency' => $payment->currency ?? 'USD',
                'channel' => $channel,
                'status' => $done ? 'completed' : 'awaiting_manual',
                'reason' => $reason,
                'restocked' => $restocked,
                'created_by' => $staff->id,
                'completed_by' => $done ? $staff->id : null,
                'completed_at' => $done ? now() : null,
            ]);

            $payment->update(['status' => $moneyStatus]);

            $from = $order->status;
            $order->update(['status' => $plan['order_becomes'], 'payment_status' => $moneyStatus]);

            if ($from !== $order->status) {
                $order->statusHistories()->create([
                    'from_status' => $from,
                    'to_status' => $order->status,
                    // No note: customers see this timeline, and the reason is for staff only
                    // (it stays on the refund and in the audit trail)
                    'note' => null,
                    'changed_by' => $staff->id,
                ]);
            }

            if ($order->status === 'returned') {
                ReturnRequestService::closeLocked($order, $staff);
            }

            // A full refund: the coupon can be used again, the points used come back,
            // and points the order earned are taken back (all three are safe to run twice)
            app(CouponService::class)->release($order);
            $loyalty = app(LoyaltyService::class);
            $loyalty->refundRedeemed($order);
            $loyalty->reverseEarned($order);

            $amount = number_format((float) $payment->amount, 2);
            $this->audit->record(
                $staff,
                'payment.refunded',
                $done
                    ? "Refunded \${$amount} for order {$order->order_number} ({$channel})."
                    : "Approved a refund of \${$amount} for order {$order->order_number}. It must still be sent in the PayWay portal.",
                $payment,
                [
                    'order_number' => $order->order_number,
                    'amount' => (float) $payment->amount,
                    'channel' => $channel,
                    'status' => $refund->status,
                    'order_from' => $from,
                    'order_to' => $order->status,
                    'restocked' => $restocked,
                    'reason' => $reason,
                ],
            );

            // NOTIFY the customer: "approved, we will tell you when it is returned" or "returned"
            $order->user->notify(new RefundUpdated($order, $refund, $done ? 'completed' : 'approved'));

            // LIVE: the admin menu badges. A new order was cancelled, or a refund must still be sent
            if ($from === 'pending' || ! $done) {
                AdminCountsChanged::dispatch();
            }

            return $refund;
        });
    }

    /**
     * Refunds a FLAGGED payment (paid at the provider, never accepted by us). The order must be locked.
     *  - F: the order was already cancelled (money came after the cancel): only the refund is recorded,
     *       the stock, coupon and points were already given back by the cancel.
     *  - G: the order still waits for its payment (wrong amount or currency): the order is cancelled
     *       first (stock back, coupon freed, points used given back), then the refund is recorded.
     * The money that ARRIVED is refunded (the provider's amount and currency when it told us).
     */
    private function refundFlaggedLocked(User $staff, Order $order, Payment $payment, string $reason): Refund
    {
        if (! in_array('refund', PaymentFlagService::actionsFor($payment, $order), true)) {
            $this->fail('payment', __('shop.refund.not_possible', ['status' => $order->status]));
        }

        $from = $order->status;
        $cancelsOrder = $from === 'pending';
        if ($cancelsOrder) {
            // No note on the timeline: the reason is for staff only (kept on the refund and in the audit)
            $this->orders->cancelLocked($order, null, $staff->id, 'order_cancelled');
        }

        $channel = self::channelFor($payment);
        $done = $channel !== 'payway_manual';
        $moneyStatus = $done ? 'refunded' : 'refund_pending';
        // The provider's own figures when it gave both; otherwise what we asked for
        $knowsReceived = $payment->received_amount !== null && $payment->received_currency !== null;
        $amount = $knowsReceived ? $payment->received_amount : $payment->amount;
        $currency = $knowsReceived ? $payment->received_currency : ($payment->currency ?? 'USD');

        $refund = Refund::create([
            'payment_id' => $payment->id,
            'order_id' => $order->id,
            'amount' => $amount,
            'currency' => $currency,
            'channel' => $channel,
            'status' => $done ? 'completed' : 'awaiting_manual',
            'reason' => $reason,
            'restocked' => $cancelsOrder,
            'created_by' => $staff->id,
            'completed_by' => $done ? $staff->id : null,
            'completed_at' => $done ? now() : null,
        ]);

        $payment->update(['status' => $moneyStatus]);
        PaymentFlagService::closeFlag($payment, $staff, 'refunded', $reason);
        $order->update(['payment_status' => $moneyStatus]);

        $money = number_format((float) $amount, 2).' '.$currency;
        $this->audit->record(
            $staff,
            'payment.refunded',
            $done
                ? "Refunded {$money} of a flagged payment for order {$order->order_number} ({$channel})."
                : "Approved a refund of {$money} of a flagged payment for order {$order->order_number}. It must still be sent in the PayWay portal.",
            $payment,
            [
                'order_number' => $order->order_number,
                'amount' => (float) $amount,
                'currency' => $currency,
                'channel' => $channel,
                'status' => $refund->status,
                'order_from' => $from,
                'order_to' => $order->status,
                'restocked' => $cancelsOrder,
                'flag_reason' => $payment->flag_reason,
                'reason' => $reason,
            ],
        );

        $order->user->notify(new RefundUpdated($order, $refund, $done ? 'completed' : 'approved'));
        AdminCountsChanged::dispatch(); // LIVE: the flag is closed (the admin menu badge)

        return $refund;
    }

    /**
     * Staff confirm that a PayWay refund was sent by hand in the portal. Safe to call twice:
     * the second call is refused and changes nothing.
     */
    public function complete(User $staff, int $paymentId, ?string $portalReference, ?string $note): Refund
    {
        $orderId = Payment::whereKey($paymentId)->value('order_id');
        if (! $orderId) {
            abort(404);
        }

        return DB::transaction(function () use ($staff, $paymentId, $orderId, $portalReference, $note) {
            $order = Order::lockForUpdate()->findOrFail($orderId);
            $payment = Payment::lockForUpdate()->findOrFail($paymentId);
            $refund = Refund::where('payment_id', $payment->id)->lockForUpdate()->first();

            if (! $refund) {
                $this->fail('payment', __('shop.refund.none'));
            }
            if ($refund->status === 'completed') {
                $this->fail('payment', __('shop.refund.already_completed'));
            }

            $refund->update([
                'status' => 'completed',
                'completed_by' => $staff->id,
                'completed_at' => now(),
                'portal_reference' => $portalReference,
                'completion_note' => $note,
            ]);
            $payment->update(['status' => 'refunded']);
            if ($order->payment_status === 'refund_pending') {
                $order->update(['payment_status' => 'refunded']);
            }

            $this->audit->record(
                $staff,
                'payment.refund_completed',
                'Confirmed the refund of $'.number_format((float) $refund->amount, 2)." for order {$order->order_number} was sent in the PayWay portal.",
                $payment,
                [
                    'order_number' => $order->order_number,
                    'amount' => (float) $refund->amount,
                    'portal_reference' => $portalReference,
                    'note' => $note,
                ],
            );

            $order->user->notify(new RefundUpdated($order, $refund, 'completed'));
            AdminCountsChanged::dispatch(); // LIVE: the admin menu badge

            return $refund;
        });
    }

    private function fail(string $field, string $message): never
    {
        throw ValidationException::withMessages([$field => [$message]]);
    }
}
