<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

// A customer's question: "May I send this order back?"
class ReturnRequest extends Model
{
    // Why the customer wants to send it back
    public const REASONS = ['damaged', 'wrong_item', 'not_as_described', 'changed_mind'];

    protected $fillable = [
        'order_id',
        'reason',
        'note',
        'status',
        'staff_message',
        'decided_by',
        'decided_at',
    ];

    protected function casts(): array
    {
        return [
            'decided_at' => 'datetime',
        ];
    }

    public function order(): BelongsTo
    {
        return $this->belongsTo(Order::class);
    }

    // The staff member who approved or refused it
    public function decidedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'decided_by');
    }
}
