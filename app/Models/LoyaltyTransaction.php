<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

// One change to a points balance. Rows are only added, never edited.
class LoyaltyTransaction extends Model
{
    public const TYPES = ['earned', 'redeemed', 'refunded', 'reversed', 'expired', 'adjusted'];

    // Only created_at: a transaction row never changes
    public const UPDATED_AT = null;

    protected $fillable = [
        'account_id',
        'type',
        'points',
        'balance_after',
        'order_id',
        'note',
        'created_by',
        'expires_at',
    ];

    protected function casts(): array
    {
        return [
            'points' => 'integer',
            'balance_after' => 'integer',
            'expires_at' => 'datetime',
        ];
    }

    public function account(): BelongsTo
    {
        return $this->belongsTo(LoyaltyAccount::class, 'account_id');
    }

    public function order(): BelongsTo
    {
        return $this->belongsTo(Order::class);
    }

    // The staff member who made a manual adjustment
    public function createdBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }
}
