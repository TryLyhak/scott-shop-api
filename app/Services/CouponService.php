<?php

namespace App\Services;

use App\Models\Coupon;
use App\Models\CouponUsage;
use App\Models\Order;
use App\Models\User;
use Illuminate\Http\Exceptions\ThrottleRequestsException;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class CouponService
{
    // Coupon guessing: after 10 UNKNOWN codes in 15 minutes (per customer, and per IP address)
    // every coupon check answers 429 until the time is up. Known codes never count.
    public const MAX_UNKNOWN_CODES = 10;

    public const UNKNOWN_CODES_SECONDS = 15 * 60;

    // "welcome10 " and "WELCOME10" are the same code
    public static function normalize(string $code): string
    {
        return Str::upper(trim($code));
    }

    // Checks a code against the cart and works out the discount (in cents).
    // Throws a 422 error with a clear message for every problem.
    // $lock = true is used at checkout. CheckoutService already locked the coupon row as the
    // first query of its transaction (that is what stops two checkouts taking the last use);
    // locking it again here is harmless and keeps this method safe on its own.
    public function evaluate(User $user, string $code, int $subtotalCents, bool $lock = false): array
    {
        // The checkout ($lock) already called guardAgainstGuessing() BEFORE its transaction
        if (! $lock) {
            $this->guardAgainstGuessing($user, $code);
        }

        $query = Coupon::where('code', self::normalize($code));
        if ($lock) {
            $query->lockForUpdate();
        }
        $coupon = $query->first();

        if (! $coupon || ! $coupon->is_active) {
            $this->fail(__('shop.coupon.invalid'));
        }

        if ($coupon->starts_at && $coupon->starts_at->isFuture()) {
            $this->fail(__('shop.coupon.not_started'));
        }

        if ($coupon->expires_at && $coupon->expires_at->isPast()) {
            $this->fail(__('shop.coupon.expired'));
        }

        if ($coupon->min_subtotal !== null) {
            $minCents = (int) round((float) $coupon->min_subtotal * 100);

            if ($subtotalCents < $minCents) {
                $this->fail(__('shop.coupon.min_spend', ['amount' => number_format($minCents / 100, 2)]));
            }
        }

        // Only uses that still stand count (a cancelled order releases its use)
        $usages = $coupon->usages()->whereNull('released_at');

        // At checkout these counts are correct because CheckoutService locks this coupon as the
        // FIRST query of its transaction: what the transaction sees is fixed after the lock, and a
        // new use can only be added by the checkout that holds the lock. (No locking read here:
        // that would also lock index gaps and could deadlock checkouts with different coupons.)
        if ($coupon->usage_limit !== null && (clone $usages)->count() >= $coupon->usage_limit) {
            $this->fail(__('shop.coupon.used_up'));
        }

        if (
            $coupon->per_customer_limit !== null
            && (clone $usages)->where('user_id', $user->id)->count() >= $coupon->per_customer_limit
        ) {
            $this->fail(__('shop.coupon.already_used'));
        }

        // The discount, in whole cents
        if ($coupon->type === 'percent') {
            $discountCents = (int) round($subtotalCents * (float) $coupon->value / 100);

            if ($coupon->max_discount !== null) {
                $discountCents = min($discountCents, (int) round((float) $coupon->max_discount * 100));
            }
        } else {
            $discountCents = (int) round((float) $coupon->value * 100);
        }

        // A discount can never be larger than the goods
        $discountCents = min($discountCents, $subtotalCents);

        if ($discountCents <= 0) {
            $this->fail(__('shop.coupon.no_discount'));
        }

        return ['coupon' => $coupon, 'discount_cents' => $discountCents];
    }

    // Records that an order used the coupon
    public function redeem(Coupon $coupon, User $user, Order $order, int $discountCents): void
    {
        CouponUsage::create([
            'coupon_id' => $coupon->id,
            'user_id' => $user->id,
            'order_id' => $order->id,
            'discount_amount' => $discountCents / 100,
        ]);
    }

    /**
     * LOCK ORDER: locks the order's coupon row, BEFORE any product row.
     * Checkout locks the coupon row first and the products after it. Code that gives a coupon
     * use back (cancel, unpaid return, refund) calls this before it puts stock back, so both
     * lock in the same order: they can wait for each other, but never deadlock. A checkout
     * with this coupon also waits until the use is given back, so it counts the freed use.
     */
    public function lockFor(Order $order): void
    {
        if ($order->coupon_id !== null) {
            Coupon::whereKey($order->coupon_id)->lockForUpdate()->first();
        }
    }

    // A cancelled order gives its coupon use back (safe to call more than once)
    public function release(Order $order): void
    {
        // An order without a coupon has no use to give back. Skipping the UPDATE matters:
        // an UPDATE that finds no row locks the index GAP where every new order's coupon use
        // goes, so checkouts with a coupon would wait for this transaction (or deadlock).
        // Checkout always saves coupon_id together with the coupon use row.
        if ($order->coupon_id === null) {
            return;
        }

        CouponUsage::where('order_id', $order->id)
            ->whereNull('released_at')
            ->update(['released_at' => now()]);
    }

    // Stops coupon guessing:
    // - 429 when this customer, or this IP address, already tried too many unknown codes;
    // - a code that does not exist at all is counted, then refused (422).
    // Must run OUTSIDE a database transaction: a rollback would also undo the count,
    // because the rate limiter keeps its counts in the database cache.
    public function guardAgainstGuessing(User $user, string $code): void
    {
        $keys = ['coupon-guess:user:'.$user->id, 'coupon-guess:ip:'.request()->ip()];

        foreach ($keys as $key) {
            if (RateLimiter::tooManyAttempts($key, self::MAX_UNKNOWN_CODES)) {
                throw new ThrottleRequestsException(
                    __('shop.coupon.too_many'),
                    headers: ['Retry-After' => RateLimiter::availableIn($key)],
                );
            }
        }

        // Only codes that do not exist count. An expired or used-up code is a real code
        // with its own message (and a retried checkout must still find its order).
        if (! Coupon::where('code', self::normalize($code))->exists()) {
            foreach ($keys as $key) {
                RateLimiter::hit($key, self::UNKNOWN_CODES_SECONDS);
            }
            $this->fail(__('shop.coupon.invalid'));
        }
    }

    private function fail(string $message): never
    {
        throw ValidationException::withMessages(['coupon_code' => [$message]]);
    }
}
