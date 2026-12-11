<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Payment extends Model
{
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
    ];

    protected function casts(): array
    {
        return [
            'amount' => 'decimal:2',
            'paid_at' => 'datetime',
            'is_sandbox' => 'boolean',
            'checked_at' => 'datetime',
        ];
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

    // Every conversation with the payment provider about this payment
    public function events(): HasMany
    {
        return $this->hasMany(PaymentEvent::class);
    }
}
