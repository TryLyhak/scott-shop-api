<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

class Payment extends Model
{
    // refund_pending: a refund was approved, but staff still have to send it in the PayWay portal
    public const STATUSES = ['pending', 'processing', 'paid', 'failed', 'cancelled', 'refund_pending', 'refunded'];

    // Who handled an online payment: the pretend bank, or ABA PayWay (cash on delivery has none)
    public const GATEWAYS = ['simulated', 'payway'];

    /**
     * Why the provider said "paid" but we did not accept it automatically:
     *  - paid_after_cancel: the money came after the order was cancelled;
     *  - wrong_currency:    another currency (or none);
     *  - no_amount:         the provider did not say how much;
     *  - amount_mismatch:   a different amount;
     *  - not_accepted:      any other refusal (e.g. a bank reference already used).
     */
    public const FLAG_REASONS = ['paid_after_cancel', 'wrong_currency', 'no_amount', 'amount_mismatch', 'not_accepted'];

    // How staff closed a flag: nothing else to do, refunded, or confirmed as paid by hand
    public const REVIEW_ACTIONS = ['reviewed', 'refunded', 'confirmed'];

    protected $fillable = [
        'order_id',
        'method',
        'status',
        'amount',
        'currency',
        'provider_reference',
        'paid_at',
        'confirmed_by',
        'note',
        'merchant_reference',
        'is_sandbox',
        'qr_payload',
        'gateway',
        'payment_option',
        'deeplink',
        'provider_status',
        'checked_at',
        'flag_reason',
        'flagged_at',
        'received_amount',
        'received_currency',
        'received_reference',
        'reviewed_at',
        'reviewed_by',
        'review_action',
        'review_note',
    ];

    protected function casts(): array
    {
        return [
            'amount' => 'decimal:2',
            'paid_at' => 'datetime',
            'is_sandbox' => 'boolean',
            'checked_at' => 'datetime',
            'flagged_at' => 'datetime',
            'received_amount' => 'decimal:2',
            'reviewed_at' => 'datetime',
        ];
    }

    // Flagged and still waiting for a staff decision
    public function hasOpenFlag(): bool
    {
        return $this->flagged_at !== null && $this->reviewed_at === null;
    }

    /** @param  Builder<Payment>  $query */
    public function scopeWithOpenFlag(Builder $query): void
    {
        $query->whereNotNull('flagged_at')->whereNull('reviewed_at');
    }

    public function order(): BelongsTo
    {
        return $this->belongsTo(Order::class);
    }

    // The staff member who recorded this payment, if any
    public function confirmedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'confirmed_by');
    }

    // The staff member who closed the flag, if any
    public function reviewedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'reviewed_by');
    }

    // The refund of this payment, if any (never more than one)
    public function refund(): HasOne
    {
        return $this->hasOne(Refund::class);
    }

    // Every conversation with the payment provider about this payment
    public function events(): HasMany
    {
        return $this->hasMany(PaymentEvent::class);
    }
}
