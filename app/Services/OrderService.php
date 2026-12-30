<?php

namespace App\Services;

use App\Events\AdminCountsChanged;
use App\Models\Order;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\StockMovement;
use App\Models\User;
use App\Notifications\OrderCancelledForStaff;
use App\Notifications\OrderStatusChanged;
use App\Notifications\PaymentConfirmed;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class OrderService
{
    // Which status an order may move to from each status
    public const TRANSITIONS = [
        'pending' => ['confirmed', 'cancelled'],
        'confirmed' => ['processing', 'cancelled'],
        'processing' => ['ready_to_ship', 'cancelled'],
        'ready_to_ship' => ['shipped', 'cancelled'],
        'shipped' => ['delivered', 'returned'],  // returned = a failed delivery
        'delivered' => ['returned'],
        'cancelled' => [],
        'returned' => [],
    ];

    // A customer cancels their own order. Only a pending, unpaid order can be cancelled.
    public function cancelByCustomer(User $user, int $orderId): Order
    {
        return DB::transaction(function () use ($user, $orderId) {
            // Lock this order row, so a change by staff at the same moment must wait.
            // Only the customer's own orders are found: anyone else's gives a 404.
            $order = Order::where('user_id', $user->id)->lockForUpdate()->findOrFail($orderId);

            if ($order->status !== 'pending') {
                throw ValidationException::withMessages([
                    'order' => [__('shop.order.cannot_cancel')],
                ]);
            }

            if ($order->payment_status !== 'pending') {
                throw ValidationException::withMessages([
                    'order' => [__('shop.order.has_payment')],
                ]);
            }

            // Money the customer sent is being checked by staff: they decide (confirm or refund)
            if ($order->payments()->withOpenFlag()->exists()) {
                throw ValidationException::withMessages([
                    'order' => [__('shop.order.payment_under_review')],
                ]);
            }

            $this->cancelLocked($order, 'Cancelled by the customer', null, 'order_cancelled');

            // Staff who follow orders see it in their bell (saved with the cancel, or rolled back with it)
            app(NotificationService::class)->toStaffWith('orders.view', new OrderCancelledForStaff($order));

            // LIVE: the admin menu badge. An unpaid online order was never counted
            if ($order->payment_method === 'cod') {
                AdminCountsChanged::dispatch();
            }

            return $order->load(['items', 'statusHistories', 'payments.refund']);
        });
    }

    // Staff move an order to a new status
    public function changeStatus(User $staff, int $orderId, string $newStatus, ?string $note): Order
    {
        return DB::transaction(function () use ($staff, $orderId, $newStatus, $note) {
            $order = Order::lockForUpdate()->findOrFail($orderId);

            $allowed = self::TRANSITIONS[$order->status] ?? [];

            if (! in_array($newStatus, $allowed, true)) {
                throw ValidationException::withMessages([
                    'status' => ["An order that is {$order->status} cannot change to {$newStatus}."],
                ]);
            }

            // An online order must be paid before it can move forward. Cancelling is always allowed.
            if ($newStatus !== 'cancelled' && $order->payment_method !== 'cod' && $order->payment_status !== 'paid') {
                throw ValidationException::withMessages([
                    'status' => ['This order has not been paid yet, so it cannot move forward.'],
                ]);
            }

            // LIVE: only an order that leaves "pending" can change the admin menu badge.
            // Sent after the transaction is saved, so it is safe to ask for it here.
            if ($order->status === 'pending') {
                AdminCountsChanged::dispatch();
            }

            if ($newStatus === 'cancelled') {
                // A paid order needs a refund first (refunds are built in a later step)
                if ($order->payment_status === 'paid') {
                    throw ValidationException::withMessages([
                        'status' => ['This order has been paid. Refund the payment before cancelling it.'],
                    ]);
                }

                $from = $order->status;
                $this->cancelLocked($order, $note ?: 'Cancelled by staff', $staff->id, 'order_cancelled');
                $this->auditStatusChange($staff, $order, $from, 'cancelled', $note);

                // NOTIFY the customer that the store cancelled their order
                $order->user->notify(new OrderStatusChanged($order, 'cancelled'));

                return $this->withDetails($order);
            }

            $from = $order->status;
            $order->update(['status' => $newStatus]);

            $order->statusHistories()->create([
                'from_status' => $from,
                'to_status' => $newStatus,
                'note' => $note,
                'changed_by' => $staff->id,
            ]);
            $this->auditStatusChange($staff, $order, $from, $newStatus, $note);

            // A Cash on Delivery order that comes back unpaid (failed delivery): the goods are back
            // and no money will come. A paid order is handled by a refund instead (RefundService).
            if ($newStatus === 'returned' && $order->payment_status === 'pending') {
                $this->closeUnpaidReturnLocked($order, $staff);
            }

            if ($newStatus === 'returned') {
                ReturnRequestService::closeLocked($order, $staff);
            }

            // NOTIFY the customer: "Your order is now shipped" (also covers the shipping updates)
            $order->user->notify(new OrderStatusChanged($order, $newStatus));

            // LOYALTY: a delivered order earns points (only once).
            // A returned order gives back the points it used and takes back the points it earned.
            $loyalty = app(LoyaltyService::class);
            if ($newStatus === 'delivered') {
                $loyalty->earn($order);
            } elseif ($newStatus === 'returned') {
                $loyalty->refundRedeemed($order);
                $loyalty->reverseEarned($order);
            }

            return $this->withDetails($order);
        });
    }

    /**
     * An unpaid order came back: put its items back in stock, give its coupon use back and cancel
     * the payment that will never come. The order is locked by the caller. "returned" is a final
     * status, so this runs once per order; the stock check below is an extra safety net, so the
     * items can never come back twice. Loyalty points are handled by the caller, as before.
     */
    private function closeUnpaidReturnLocked(Order $order, User $staff): void
    {
        // Coupon row first, then the products (the same lock order as checkout)
        app(CouponService::class)->lockFor($order);

        $alreadyRestocked = StockMovement::where('order_id', $order->id)
            ->where('reason', 'order_returned')
            ->exists();

        if (! $alreadyRestocked) {
            $this->restockLocked($order, 'order_returned', $staff);
        }

        app(CouponService::class)->release($order);

        $order->payments()
            ->whereIn('status', ['pending', 'processing'])
            ->update(['status' => 'cancelled']);

        $order->update(['payment_status' => 'cancelled']);
    }

    // One audit entry for a staff status change (inside the same transaction as the change)
    private function auditStatusChange(User $staff, Order $order, string $from, string $to, ?string $note): void
    {
        app(AuditLogger::class)->record(
            $staff,
            'order.status_changed',
            "Changed order {$order->order_number} from {$from} to {$to}.",
            $order,
            // The note is short text staff typed for the timeline (limited by the request rules)
            ['order_number' => $order->order_number, 'from' => $from, 'to' => $to, 'note' => $note],
        );
    }

    // Staff record the cash collected on delivery
    public function recordCodPayment(User $staff, int $orderId, float $amount, ?string $note): Order
    {
        return DB::transaction(function () use ($staff, $orderId, $amount, $note) {
            $order = Order::lockForUpdate()->findOrFail($orderId);

            if ($order->payment_method !== 'cod') {
                throw ValidationException::withMessages([
                    'order' => ['This order is not a Cash on Delivery order.'],
                ]);
            }

            if ($order->payment_status === 'paid') {
                throw ValidationException::withMessages([
                    'order' => ['The payment for this order was already recorded.'],
                ]);
            }

            if ($order->payment_status !== 'pending') {
                throw ValidationException::withMessages([
                    'order' => ["A {$order->payment_status} payment cannot be recorded."],
                ]);
            }

            // Cash is collected when the order arrives, so the order must be on its way
            if (! in_array($order->status, ['shipped', 'delivered'], true)) {
                throw ValidationException::withMessages([
                    'order' => ['Cash can only be recorded after the order has been shipped.'],
                ]);
            }

            // The amount is compared in whole cents. It must be exactly the order total.
            if ((int) round($amount * 100) !== (int) round((float) $order->total * 100)) {
                throw ValidationException::withMessages([
                    'amount' => ['The amount must be exactly the order total: '.number_format((float) $order->total, 2).'.'],
                ]);
            }

            $payment = $order->payments()
                ->where('method', 'cod')
                ->where('status', 'pending')
                ->lockForUpdate()
                ->first();

            $values = [
                'status' => 'paid',
                'paid_at' => now(),
                'confirmed_by' => $staff->id,
                'note' => $note,
            ];

            if ($payment) {
                $payment->update($values);
            } else {
                $order->payments()->create($values + [
                    'method' => 'cod',
                    'amount' => $order->total,
                ]);
            }

            $order->update(['payment_status' => 'paid']);

            app(AuditLogger::class)->record(
                $staff,
                'order.cod_recorded',
                'Recorded $'.number_format((float) $order->total, 2)." cash for order {$order->order_number}.",
                $order,
                ['order_number' => $order->order_number, 'amount' => (float) $order->total],
            );

            // NOTIFY the customer that the cash was received (staff did this themselves, so no staff alert)
            $order->user->notify(new PaymentConfirmed($order, 'cod'));

            return $this->withDetails($order);
        });
    }

    // Cancels an online order whose payment window has passed. Returns true if it was cancelled.
    // Used by the scheduled job; it is safe to run for the same order more than once.
    public function expireUnpaid(int $orderId): bool
    {
        return DB::transaction(function () use ($orderId) {
            $order = Order::lockForUpdate()->find($orderId);

            // Check again after locking: a payment may have arrived a moment ago
            if (
                ! $order
                || $order->status !== 'pending'
                || $order->payment_status !== 'pending'
                || $order->payment_expires_at === null
                || $order->payment_expires_at->isFuture()
            ) {
                return false;
            }

            $this->cancelLocked($order, 'Payment window expired', null, 'order_expired');

            // NOTIFY the customer: cancelled, because the payment did not arrive in time
            $order->user->notify(new OrderStatusChanged($order, 'cancelled', 'expired'));

            return true;
        });
    }

    // Cancels an order that is already locked: puts the stock back and closes its payments.
    // The callers check the order's status AFTER locking it, so this runs once per order:
    // the stock can never come back twice. $stockReason: order_cancelled or order_expired.
    // Cancels a locked order: stock back, coupon freed, points used given back, payments cancelled.
    // Public for RefundService (refunding a flagged payment of an order that waits for payment).
    public function cancelLocked(Order $order, ?string $note, ?int $changedBy, string $stockReason): void
    {
        $from = $order->status;

        // Coupon row first, then the products (the same lock order as checkout)
        app(CouponService::class)->lockFor($order);

        $this->restockLocked($order, $stockReason, $changedBy ? User::find($changedBy) : null);

        $order->update([
            'status' => 'cancelled',
            'payment_status' => 'cancelled',
        ]);

        // The coupon use is given back, so the customer can use the coupon again
        app(CouponService::class)->release($order);

        // LOYALTY: the points used on this order go back to the customer
        app(LoyaltyService::class)->refundRedeemed($order);

        $order->payments()
            ->whereIn('status', ['pending', 'processing'])
            ->update(['status' => 'cancelled']);

        $order->statusHistories()->create([
            'from_status' => $from,
            'to_status' => 'cancelled',
            'note' => $note,
            'changed_by' => $changedBy,
        ]);
    }

    // Puts every item of an order back in stock. The order must already be locked by the caller,
    // and the caller makes sure this runs only once per order (so stock never comes back twice).
    // $stockReason: order_cancelled, order_expired, order_returned or refund_restock.
    public function restockLocked(Order $order, string $stockReason, ?User $staff): void
    {
        // Lock the product rows, then the variant rows, each in id order (avoids deadlocks).
        // Checkout locks in the same order.
        $items = $order->items()->get();
        $products = Product::whereIn('id', $items->pluck('product_id'))
            ->orderBy('id')
            ->lockForUpdate()
            ->get()
            ->keyBy('id');

        $variants = ProductVariant::whereIn('id', $items->pluck('variant_id')->filter())
            ->orderBy('id')
            ->lockForUpdate()
            ->get()
            ->keyBy('id');

        $stock = app(StockService::class);

        foreach ($items as $item) {
            $product = $products->get($item->product_id);
            // A variant line: the stock goes back to the variant.
            // If the product or variant was deleted since, there is nothing to put it back to.
            $variant = $item->variant_options !== null ? $variants->get($item->variant_id) : null;
            if (! $product || ($item->variant_options !== null && ! $variant)) {
                continue;
            }

            // Also writes the stock history row, linked to this order
            $stock->change($product, $variant, $item->quantity, $stockReason, $order, $staff);
        }
    }

    // Everything the admin order page needs (also used by the order controller and refunds)
    public const ADMIN_DETAILS = [
        'user',
        'items',
        'statusHistories.changedBy',
        'payments.confirmedBy',
        'payments.refund.createdBy',
        'payments.refund.completedBy',
        'loyaltyTransactions',
        'returnRequest.decidedBy',
    ];

    // Everything the admin screens need to show one order
    private function withDetails(Order $order): Order
    {
        return $order->load(self::ADMIN_DETAILS);
    }
}
