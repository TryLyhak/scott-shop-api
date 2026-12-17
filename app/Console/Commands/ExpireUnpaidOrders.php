<?php

namespace App\Console\Commands;

use App\Models\Order;
use App\Models\Payment;
use App\Services\OrderService;
use App\Services\PaymentVerificationService;
use Illuminate\Console\Command;

class ExpireUnpaidOrders extends Command
{
    protected $signature = 'orders:expire-unpaid';

    protected $description = 'Cancel online orders that were not paid in time and put their stock back';

    public function handle(OrderService $orders, PaymentVerificationService $verifier): int
    {
        // Only the ids, at most 200 per run. Each order is then handled in its own transaction.
        $ids = Order::query()
            ->where('status', 'pending')
            ->where('payment_status', 'pending')
            ->whereIn('payment_method', config('payments.methods'))
            ->whereNotNull('payment_expires_at')
            ->where('payment_expires_at', '<=', now())
            // A flagged payment waits for staff: they confirm it by hand, or cancel and refund
            ->whereDoesntHave('payments', fn ($payments) => $payments->withOpenFlag())
            ->orderBy('id')
            ->limit(200)
            ->pluck('id');

        $cancelled = 0;

        foreach ($ids as $id) {
            // First close the payment at the provider and ask one last time: the customer may have
            // paid a moment ago (and the callback got lost). A paid order is never cancelled.
            $payment = Payment::where('order_id', $id)
                ->where('status', 'pending')
                ->whereNotNull('merchant_reference')
                ->latest('id')
                ->first();

            if ($payment && ! $verifier->readyToExpire($payment)) {
                continue;
            }

            if ($orders->expireUnpaid($id)) {
                $cancelled++;
            }
        }

        $this->info("Cancelled {$cancelled} unpaid order(s).");

        return self::SUCCESS;
    }
}
