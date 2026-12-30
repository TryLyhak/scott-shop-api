<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Support\Str;

class Order extends Model
{
    // The allowed values, kept in one place
    public const STATUSES = [
        'pending',
        'confirmed',
        'processing',
        'ready_to_ship',
        'shipped',
        'delivered',
        'cancelled',
        'returned',
    ];

    public const PAYMENT_STATUSES = [
        'pending',
        'processing',
        'paid',
        'failed',
        'cancelled',
        'refund_pending', // a refund was approved; staff still have to send the money by hand (PayWay)
        'refunded',
    ];

    public const PAYMENT_METHODS = ['cod', 'khqr', 'aba', 'acleda'];

    protected $fillable = [
        'order_number',
        'user_id',
        'status',
        'payment_method',
        'payment_status',
        'payment_expires_at',
        'subtotal',
        'delivery_fee',
        'discount_total',
        'coupon_id',
        'coupon_code',
        'loyalty_points_used',
        'loyalty_discount',
        'total',
        'shipping_name',
        'shipping_phone',
        'shipping_province',
        'shipping_district',
        'shipping_address_line',
        'delivery_zone',
        'customer_note',
        'idempotency_key',
    ];

    protected function casts(): array
    {
        return [
            'subtotal' => 'decimal:2',
            'delivery_fee' => 'decimal:2',
            'discount_total' => 'decimal:2',
            'total' => 'decimal:2',
            'loyalty_points_used' => 'integer',
            'loyalty_discount' => 'decimal:2',
            'payment_expires_at' => 'datetime',
        ];
    }

    // A unique, readable number such as SS-20261128-K7M2QX.
    // The date is the shop's local date (Phnom Penh), so an order at 6 AM gets today's date.
    public static function generateNumber(): string
    {
        $localDate = now(config('shop.timezone'))->format('Ymd');

        do {
            $number = 'SS-'.$localDate.'-'.Str::upper(Str::random(6));
        } while (static::where('order_number', $number)->exists());

        return $number;
    }

    /**
     * Orders that wait for the staff:
     *  - new ones they can start on now: still "pending", and Cash on Delivery or already paid.
     *    An unpaid online order is left out: it waits for the customer (see OrderService::changeStatus);
     *  - delivered ones the customer asks to return, until somebody answers.
     *
     * @param  Builder<Order>  $query
     */
    public function scopeNeedsAttention(Builder $query): void
    {
        // The "or" stays inside its own brackets, so it can be combined with other filters
        $query->where(fn (Builder $any) => $any
            ->where(fn (Builder $new) => $new->where('status', 'pending')->where(fn (Builder $either) => $either
                ->where('payment_method', 'cod')
                ->orWhere('payment_status', 'paid')))
            ->orWhere(fn (Builder $return) => $return->withOpenReturn('requested')));
    }

    /**
     * Orders the customer still has, with a return request that is "requested" or "approved".
     *
     * @param  Builder<Order>  $query
     */
    public function scopeWithOpenReturn(Builder $query, string $status): void
    {
        $query->where('status', 'delivered')
            ->whereHas('returnRequest', fn (Builder $request) => $request->where('status', $status));
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function items(): HasMany
    {
        return $this->hasMany(OrderItem::class);
    }

    // The status changes, oldest first
    public function statusHistories(): HasMany
    {
        return $this->hasMany(OrderStatusHistory::class)->orderBy('id');
    }

    public function payments(): HasMany
    {
        return $this->hasMany(Payment::class);
    }

    // The refunds of this order's payments
    public function refunds(): HasMany
    {
        return $this->hasMany(Refund::class);
    }

    // The customer's question to send this order back (at most one)
    public function returnRequest(): HasOne
    {
        return $this->hasOne(ReturnRequest::class);
    }

    // The points rows of this order (earned, redeemed, refunded, reversed)
    public function loyaltyTransactions(): HasMany
    {
        return $this->hasMany(LoyaltyTransaction::class);
    }
}
