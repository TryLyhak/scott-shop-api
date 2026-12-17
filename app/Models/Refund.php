<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

// A full refund of one payment (see the refunds migration)
class Refund extends Model
{
    public const CHANNELS = ['simulated', 'cash', 'payway_manual'];

    public const STATUSES = ['completed', 'awaiting_manual'];

    protected $fillable = [
        'payment_id',
        'order_id',
        'amount',
        'currency',
        'channel',
        'status',
        'reason',
        'restocked',
        'created_by',
        'completed_by',
        'completed_at',
        'portal_reference',
        'completion_note',
    ];

    protected function casts(): array
    {
        return [
            'amount' => 'decimal:2',
            'restocked' => 'boolean',
            'completed_at' => 'datetime',
        ];
    }

    public function payment(): BelongsTo
    {
        return $this->belongsTo(Payment::class);
    }

    public function order(): BelongsTo
    {
        return $this->belongsTo(Order::class);
    }

    // The staff member who started the refund
    public function createdBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    // The staff member who confirmed the money was returned
    public function completedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'completed_by');
    }
}
