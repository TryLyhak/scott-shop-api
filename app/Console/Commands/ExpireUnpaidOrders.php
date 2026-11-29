<?php

namespace App\Console\Commands;

use App\Models\Order;
use App\Services\OrderService;
use Illuminate\Console\Command;

class ExpireUnpaidOrders extends Command
{
    protected $signature = 'orders:expire-unpaid';

    protected $description = 'Cancel online orders that were not paid in time and put their stock back';

    public function handle(OrderService $orders): int
    {
        // Only the ids, at most 200 per run. Each order is then handled in its own transaction.
        $ids = Order::query()
            ->where('status', 'pending')
            ->where('payment_status', 'pending')
            ->whereIn('payment_method', config('payments.methods'))
            ->whereNotNull('payment_expires_at')
            ->where('payment_expires_at', '<=', now())
            ->orderBy('id')
            ->limit(200)
            ->pluck('id');

        $cancelled = 0;

        foreach ($ids as $id) {
            if ($orders->expireUnpaid($id)) {
                $cancelled++;
            }
        }

        $this->info("Cancelled {$cancelled} unpaid order(s).");

        return self::SUCCESS;
    }
}
