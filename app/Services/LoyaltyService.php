<?php

namespace App\Services;

use App\Models\LoyaltyAccount;
use App\Models\LoyaltyTransaction;
use App\Models\Order;
use App\Models\User;
use App\Notifications\LoyaltyPointsChanged;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

// Everything about loyalty points. The browser never decides a number here.
//
// The rules:
// - Earn: when an order becomes "delivered", 1 point per $1 spent on goods (earn_rate),
//   counted after the coupon and the points discount, rounded down. Once per order.
// - Redeem: at checkout. At least min_redeem points, never more than the balance, and
//   never more than max_redeem_percent of the goods (after flash prices and the coupon).
// - Cancelled order: the redeemed points come back.
// - Returned order: the redeemed points come back AND the earned points are taken back.
//   Only in this case may the balance go below 0 (when the points were already spent).
// - A balance NEVER changes without a LoyaltyTransaction row: see record().
class LoyaltyService
{
    public function enabled(): bool
    {
        return (bool) config('loyalty.enabled');
    }

    // The balance right now (0 when the customer has no account yet). No lock: for display only.
    public function balanceOf(User $user): int
    {
        return (int) (LoyaltyAccount::where('user_id', $user->id)->value('balance') ?? 0);
    }

    // What a number of points is worth, in cents. 150 points x $0.01 = 150 cents.
    public function pointsToCents(int $points): int
    {
        return (int) round($points * (float) config('loyalty.point_value') * 100);
    }

    // The most points the rules allow on goods worth $eligibleCents (ignores the balance)
    public function maxPointsFor(int $eligibleCents): int
    {
        $pointCents = (float) config('loyalty.point_value') * 100;

        if ($pointCents <= 0 || $eligibleCents <= 0) {
            return 0;
        }

        $maxCents = intdiv($eligibleCents * (int) config('loyalty.max_redeem_percent'), 100);

        // The small extra (0.000001) stops 49.999999 from becoming 49 because of float rounding
        return (int) floor($maxCents / $pointCents + 0.000001);
    }

    /**
     * What the checkout page needs to show the "Use points" box.
     *
     * @return array{enabled: bool, balance: int, min_redeem: int, max_points: int, point_value: float}
     */
    public function summaryFor(User $user, int $eligibleCents): array
    {
        $balance = $this->balanceOf($user);

        return [
            'enabled' => $this->enabled(),
            'balance' => $balance,
            'min_redeem' => (int) config('loyalty.min_redeem'),
            // The most this customer can use on this cart right now
            'max_points' => $this->enabled() ? max(0, min($balance, $this->maxPointsFor($eligibleCents))) : 0,
            'point_value' => (float) config('loyalty.point_value'),
        ];
    }

    /**
     * Checks a "use X points" request and works out the discount. Throws a 422 on "redeem_points".
     * $lock = true (at checkout) locks the account row, so two checkouts cannot spend the same points.
     *
     * @return array{points: int, discount_cents: int}
     */
    public function evaluate(User $user, int $points, int $eligibleCents, bool $lock = false): array
    {
        if ($points <= 0) {
            return ['points' => 0, 'discount_cents' => 0];
        }

        if (! $this->enabled()) {
            $this->fail(__('shop.points.paused'));
        }

        $minimum = (int) config('loyalty.min_redeem');
        if ($points < $minimum) {
            $this->fail(__('shop.points.minimum', ['minimum' => $minimum]));
        }

        $balance = $lock ? $this->lockedAccount($user->id)->balance : $this->balanceOf($user);
        if ($points > $balance) {
            $this->fail(__('shop.points.balance', ['balance' => max(0, $balance)]));
        }

        $maximum = $this->maxPointsFor($eligibleCents);
        if ($points > $maximum) {
            $percent = (int) config('loyalty.max_redeem_percent');
            $this->fail(__('shop.points.maximum', ['maximum' => $maximum, 'percent' => $percent]));
        }

        // A discount can never be larger than the goods (the maximum already makes sure, this is a safety net)
        return [
            'points' => $points,
            'discount_cents' => min($this->pointsToCents($points), $eligibleCents),
        ];
    }

    // Takes the points of a new order from the balance. Called inside the checkout transaction.
    public function redeem(Order $order, int $points): void
    {
        if ($points <= 0) {
            return;
        }

        DB::transaction(function () use ($order, $points) {
            $account = $this->lockedAccount($order->user_id);
            $this->record($account, 'redeemed', -$points, $order, "Used on order {$order->order_number}");
        });
    }

    // Adds the points of a delivered order. Safe to call twice: the second call does nothing.
    // Returns the points added.
    public function earn(Order $order): int
    {
        if (! $this->enabled()) {
            return 0;
        }

        return DB::transaction(function () use ($order) {
            $account = $this->lockedAccount($order->user_id);

            if ($this->hasRow($order, 'earned')) {
                return 0;
            }

            // Money spent on goods: after the coupon and the points, without the delivery fee
            $spentCents = $this->toCents($order->subtotal)
                - $this->toCents($order->discount_total)
                - $this->toCents($order->loyalty_discount);

            $points = (int) floor(max(0, $spentCents) * (float) config('loyalty.earn_rate') / 100 + 0.000001);

            if ($points <= 0) {
                return 0;
            }

            $months = config('loyalty.expiry_months');

            $this->record(
                $account,
                'earned',
                $points,
                $order,
                "Earned on order {$order->order_number}",
                expiresAt: $months ? now()->addMonths((int) $months) : null,
            );

            return $points;
        });
    }

    // Gives back the points an order used (cancelled or returned). Safe to call twice.
    public function refundRedeemed(Order $order): void
    {
        if ($order->loyalty_points_used <= 0) {
            return;
        }

        DB::transaction(function () use ($order) {
            $account = $this->lockedAccount($order->user_id);

            if ($this->hasRow($order, 'refunded')) {
                return;
            }

            $this->record($account, 'refunded', $order->loyalty_points_used, $order, "Order {$order->order_number} was {$order->status}");
        });
    }

    // Takes back the points a returned order earned. Safe to call twice.
    // The balance may go below 0 here, when the customer already spent those points.
    public function reverseEarned(Order $order): void
    {
        DB::transaction(function () use ($order) {
            $account = $this->lockedAccount($order->user_id);

            $earned = $order->loyaltyTransactions()->where('type', 'earned')->first();

            if (! $earned || $this->hasRow($order, 'reversed')) {
                return;
            }

            $this->record($account, 'reversed', -$earned->points, $order, "Order {$order->order_number} was returned");
        });
    }

    // A manual change by staff (+ adds, - removes). It can never make the balance negative.
    public function adjust(User $staff, User $customer, int $points, string $note): LoyaltyTransaction
    {
        return DB::transaction(function () use ($staff, $customer, $points, $note) {
            $account = $this->lockedAccount($customer->id);

            if ($account->balance + $points < 0) {
                throw ValidationException::withMessages([
                    'points' => ["The customer has {$account->balance} points. You cannot remove more than that."],
                ]);
            }

            return $this->record($account, 'adjusted', $points, null, $note, $staff->id);
        });
    }

    // ---- Private helpers ----

    // The customer's account, created if needed, and locked until the transaction ends
    private function lockedAccount(int $userId): LoyaltyAccount
    {
        // insertOrIgnore: two requests at the same moment cannot create two accounts (user_id is unique)
        LoyaltyAccount::query()->insertOrIgnore([
            'user_id' => $userId,
            'balance' => 0,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        return LoyaltyAccount::where('user_id', $userId)->lockForUpdate()->firstOrFail();
    }

    // THE ONLY PLACE that changes a balance: the new balance and its transaction row are saved together
    private function record(
        LoyaltyAccount $account,
        string $type,
        int $points,
        ?Order $order,
        ?string $note = null,
        ?int $createdBy = null,
        $expiresAt = null,
    ): LoyaltyTransaction {
        $account->balance += $points;
        $account->save();

        $transaction = LoyaltyTransaction::create([
            'account_id' => $account->id,
            'type' => $type,
            'points' => $points,
            'balance_after' => $account->balance,
            'order_id' => $order?->id,
            'note' => $note,
            'created_by' => $createdBy,
            'expires_at' => $expiresAt,
        ]);

        // NOTIFY the customer about earned, given back, taken back or adjusted points.
        // "redeemed" is skipped: the customer chose it at checkout and got the order confirmation.
        if ($type !== 'redeemed') {
            User::find($account->user_id)?->notify(new LoyaltyPointsChanged($transaction, $order));
        }

        return $transaction;
    }

    private function hasRow(Order $order, string $type): bool
    {
        return LoyaltyTransaction::where('order_id', $order->id)->where('type', $type)->exists();
    }

    private function toCents(float|string|null $amount): int
    {
        return (int) round((float) $amount * 100);
    }

    private function fail(string $message): never
    {
        throw ValidationException::withMessages(['redeem_points' => [$message]]);
    }
}
