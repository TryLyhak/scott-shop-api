<?php

namespace App\Services;

use App\Models\Coupon;
use App\Models\CouponUsage;
use App\Models\Order;
use App\Models\User;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class CouponService
{
    // "welcome10 " and "WELCOME10" are the same code
    public static function normalize(string $code): string
    {
        return Str::upper(trim($code));
    }

    // Checks a code against the cart and works out the discount (in cents).
    // Throws a 422 error with a clear message for every problem.
    // $lock = true (used at checkout) locks the coupon row, so two checkouts at the same
    // moment cannot both take the last allowed use.
    public function evaluate(User $user, string $code, int $subtotalCents, bool $lock = false): array
    {
        $query = Coupon::where('code', self::normalize($code));
        if ($lock) {
            $query->lockForUpdate();
        }
        $coupon = $query->first();

        if (! $coupon || ! $coupon->is_active) {
            $this->fail('This coupon code is not valid.');
        }

        if ($coupon->starts_at && $coupon->starts_at->isFuture()) {
            $this->fail('This coupon is not active yet.');
        }

        if ($coupon->expires_at && $coupon->expires_at->isPast()) {
            $this->fail('This coupon has expired.');
        }

        if ($coupon->min_subtotal !== null) {
            $minCents = (int) round((float) $coupon->min_subtotal * 100);

            if ($subtotalCents < $minCents) {
                $this->fail('Spend at least $' . number_format($minCents / 100, 2) . ' to use this coupon.');
            }
        }

        // Only uses that still stand count (a cancelled order releases its use)
        $usages = $coupon->usages()->whereNull('released_at');

        if ($coupon->usage_limit !== null && (clone $usages)->count() >= $coupon->usage_limit) {
            $this->fail('This coupon has been fully used.');
        }

        if (
            $coupon->per_customer_limit !== null
            && (clone $usages)->where('user_id', $user->id)->count() >= $coupon->per_customer_limit
        ) {
            $this->fail('You have already used this coupon.');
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
            $this->fail('This coupon gives no discount on your cart.');
        }

        return ['coupon' => $coupon, 'discount_cents' => $discountCents];
    }

    // Records that an order used the coupon
    public function redeem(Coupon $coupon, User $user, Order $order, int $discountCents): void
    {
        CouponUsage::create([
            'coupon_id'       => $coupon->id,
            'user_id'         => $user->id,
            'order_id'        => $order->id,
            'discount_amount' => $discountCents / 100,
        ]);
    }

    // A cancelled order gives its coupon use back (safe to call more than once)
    public function release(Order $order): void
    {
        CouponUsage::where('order_id', $order->id)
            ->whereNull('released_at')
            ->update(['released_at' => now()]);
    }

    private function fail(string $message): never
    {
        throw ValidationException::withMessages(['coupon_code' => [$message]]);
    }
}
