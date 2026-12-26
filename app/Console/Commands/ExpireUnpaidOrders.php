<?php

namespace App\Console\Commands;

use App\Models\Order;
use App\Models\Payment;
use App\Services\OrderService;
use App\Services\PaymentVerificationService;
use Illuminate\Console\Command;
use Illuminate\Database\QueryException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Throwable;

class ExpireUnpaidOrders extends Command
{
    // A run starts no new order after this many minutes; the next run does the rest. It must stay well
    // below the lock time in routes/console.php (10), so two runs never work at the same moment.
    private const MAX_MINUTES = 5;

    private const MAX_ORDERS = 200;

    // Cache: order id => when a run last tried it (only orders that still wait)
    private const TRIED_KEY = 'orders:expire-unpaid:tried';

    protected $signature = 'orders:expire-unpaid';

    protected $description = 'Cancel online orders that were not paid in time and put their stock back';

    public function handle(OrderService $orders, PaymentVerificationService $verifier): int
    {
        $stopAt = now()->addMinutes(self::MAX_MINUTES);

        // Only the ids. Each order is then handled in its own transaction.
        $ids = Order::query()
            ->where('status', 'pending')
            ->where('payment_status', 'pending')
            ->whereIn('payment_method', config('payments.methods'))
            ->whereNotNull('payment_expires_at')
            ->where('payment_expires_at', '<=', now())
            // A flagged payment waits for staff: they confirm it by hand, or cancel and refund
            ->whereDoesntHave('payments', fn ($payments) => $payments->withOpenFlag())
            ->orderBy('id')
            ->pluck('id');

        // FAIR ORDER: orders never tried before go first, then the ones that waited longest since their
        // last try. So waiting (or failing) orders cannot use up every run while others are never reached.
        $tried = $this->lastTries($ids);
        $ids = $ids->sortBy(fn (int $id) => $tried[$id] ?? 0)->take(self::MAX_ORDERS);

        $cancelled = 0;
        $failed = 0;

        foreach ($ids as $id) {
            if (now()->gte($stopAt)) {
                break;
            }

            // One failing order must not stop the others. Its own changes are rolled back
            // (it stays pending with its stock reserved) and the next run tries it again.
            try {
                // Saved BEFORE the try, so a crash or a killed run counts too
                $tried[$id] = now()->getTimestamp();
                Cache::put(self::TRIED_KEY, $tried, now()->addDay());

                if ($this->expire($id, $orders, $verifier)) {
                    $cancelled++;
                }
            } catch (Throwable $e) {
                $failed++;
                $this->logFailure($id, $e);
            }
        }

        $this->info("Cancelled {$cancelled} unpaid order(s).");

        if ($failed > 0) {
            $this->error("{$failed} order(s) failed, see the log. The next run tries them again.");

            return self::FAILURE;
        }

        return self::SUCCESS;
    }

    /**
     * When each of these orders was last tried. Orders that are done are forgotten.
     * If the cache was cleared, all orders simply count as "not tried yet".
     *
     * @param  Collection<int, int>  $ids
     * @return array<int, int>
     */
    private function lastTries(Collection $ids): array
    {
        return array_intersect_key(Cache::get(self::TRIED_KEY, []), $ids->flip()->all());
    }

    // Returns true if the order was cancelled
    private function expire(int $orderId, OrderService $orders, PaymentVerificationService $verifier): bool
    {
        // First close the payment at the provider and ask one last time: the customer may have
        // paid a moment ago (and the callback got lost). A paid order is never cancelled.
        $payment = Payment::where('order_id', $orderId)
            ->where('status', 'pending')
            ->whereNotNull('merchant_reference')
            ->latest('id')
            ->first();

        if ($payment && ! $verifier->readyToExpire($payment)) {
            return false;
        }

        return $orders->expireUnpaid($orderId);
    }

    // Not report($e): that also writes the stack trace and the values of a failed query,
    // which can hold payment data.
    private function logFailure(int $orderId, Throwable $e): void
    {
        // A query error: only the database's own message, without the SQL and its values
        $message = $e instanceof QueryException && $e->getPrevious()
            ? $e->getPrevious()->getMessage()
            : $e->getMessage();

        Log::error("Could not expire unpaid order {$orderId}.", [
            'order_id' => $orderId,
            'error' => $this->withoutSecrets($message),
            'type' => $e::class,
            'where' => basename($e->getFile()).':'.$e->getLine(),
        ]);
    }

    private function withoutSecrets(string $message): string
    {
        // Our own payment keys, exactly as configured
        $message = str_replace(array_filter([
            config('payments.payway.api_key'),
            config('payments.payway.callback_key'),
            config('payments.payway.merchant_id'),
            config('payments.sandbox_secret'),
        ]), '[hidden]', $message);

        $message = (string) preg_replace([
            '/\bBearer\s+\S+/i',
            // token=..., "hash":"...", signature: ...
            '/\b(\w*(?:token|hash|signature|secret|password|api_?key))["\']?\s*[:=]\s*["\']?[^\s"\',&}]+/i',
            // Any long code: signatures and tokens are 40 characters or more
            '~[A-Za-z0-9+/=]{40,}~',
        ], ['Bearer [hidden]', '$1=[hidden]', '[hidden]'], $message);

        return mb_substr($message, 0, 500);
    }
}
