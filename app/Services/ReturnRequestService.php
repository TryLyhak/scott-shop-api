<?php

namespace App\Services;

use App\Events\AdminCountsChanged;
use App\Models\Order;
use App\Models\User;
use App\Notifications\ReturnRequestAnswered;
use App\Notifications\ReturnRequestedForStaff;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class ReturnRequestService
{
    // The last moment to ask: X days after the delivery (config/shop.php).
    // null = the order is not in the customer's hands (not delivered yet, or already returned).
    public static function deadline(Order $order): ?Carbon
    {
        if ($order->status !== 'delivered') {
            return null;
        }

        $delivered = $order->statusHistories->where('to_status', 'delivered')->last();

        return $delivered?->created_at->copy()->addDays((int) config('shop.return_days'));
    }

    // May the customer ask now? Delivered, still in time, and not asked before.
    public static function canAsk(Order $order): bool
    {
        $deadline = self::deadline($order);

        return $deadline !== null && $deadline->isFuture() && $order->returnRequest === null;
    }

    // A customer asks to send their own order back. No money moves here: staff decide first.
    public function ask(User $user, int $orderId, string $reason, ?string $note): Order
    {
        return DB::transaction(function () use ($user, $orderId, $reason, $note) {
            // Lock the order, so two clicks (or a staff change at the same moment) wait for each other.
            // Only the customer's own orders are found: anyone else's gives a 404.
            $order = Order::where('user_id', $user->id)->lockForUpdate()->findOrFail($orderId);

            if ($order->returnRequest !== null) {
                $this->fail(__('shop.return.already_asked'));
            }

            if ($order->status !== 'delivered') {
                $this->fail(__('shop.return.not_delivered'));
            }

            if (! self::canAsk($order)) {
                $this->fail(__('shop.return.too_late', ['days' => config('shop.return_days')]));
            }

            $order->returnRequest()->create(['reason' => $reason, 'note' => $note, 'status' => 'requested']);

            // Staff who follow orders see it in their bell (saved with the request, or rolled back with it)
            app(NotificationService::class)->toStaffWith('orders.view', new ReturnRequestedForStaff($order));
            AdminCountsChanged::dispatch(); // LIVE: the admin menu badge

            return $order;
        });
    }

    // Staff say yes or no. Still no money moves: after a "yes" the goods come back first,
    // and then staff refund the payment as usual (RefundService).
    public function answer(User $staff, int $orderId, string $decision, string $message): Order
    {
        return DB::transaction(function () use ($staff, $orderId, $decision, $message) {
            $order = Order::lockForUpdate()->findOrFail($orderId);
            $request = $order->returnRequest;

            // Checked AFTER locking: when two staff answer at once, only the first answer counts
            if ($request === null || $request->status !== 'requested' || $order->status !== 'delivered') {
                $this->fail(__('shop.return.nothing_to_answer'));
            }

            $request->update([
                'status' => $decision,
                'staff_message' => $message,
                'decided_by' => $staff->id,
                'decided_at' => now(),
            ]);

            app(AuditLogger::class)->record(
                $staff,
                "order.return_{$decision}", // order.return_approved or order.return_refused
                ucfirst($decision)." the return of order {$order->order_number}.",
                $order,
                ['order_number' => $order->order_number, 'note' => $message],
            );

            // NOTIFY the customer: the answer and the message are on their order page
            $order->user->notify(new ReturnRequestAnswered($order, $decision));
            AdminCountsChanged::dispatch(); // LIVE: the admin menu badge

            return $order->load(OrderService::ADMIN_DETAILS);
        });
    }

    // Staff took the order back without answering the request first: that is a "yes".
    // The order must be locked by the caller. The customer hears about the return or the refund itself.
    public static function closeLocked(Order $order, User $staff): void
    {
        $closed = $order->returnRequest()->where('status', 'requested')
            ->update(['status' => 'approved', 'decided_by' => $staff->id, 'decided_at' => now()]);

        if ($closed > 0) {
            AdminCountsChanged::dispatch(); // LIVE: the admin menu badge
        }
    }

    private function fail(string $message): never
    {
        throw ValidationException::withMessages(['order' => [$message]]);
    }
}
