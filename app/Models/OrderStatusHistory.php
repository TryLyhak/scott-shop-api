<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class OrderStatusHistory extends Model
{
    // Laravel fills created_at (in UTC). There is no updated_at column.
    public const UPDATED_AT = null;

    /**
     * Notes the system writes on the timeline, sent to the apps as a key so they can show them
     * in the reader's language. Any other note was written by a staff member and is sent as written.
     *
     * @var array<string, string>
     */
    public const SYSTEM_NOTES = [
        'Order placed' => 'placed',
        'Cancelled by the customer' => 'cancelled_by_customer',
        'Payment window expired' => 'expired',
        'Cancelled by staff' => 'cancelled_by_staff',
    ];

    protected $fillable = ['order_id', 'from_status', 'to_status', 'note', 'changed_by'];

    // The key of a note the system wrote (e.g. "placed"), or null for a staff note or no note
    public function noteKey(): ?string
    {
        return self::SYSTEM_NOTES[$this->note] ?? null;
    }

    protected function casts(): array
    {
        return [
            'created_at' => 'datetime',
        ];
    }

    public function order(): BelongsTo
    {
        return $this->belongsTo(Order::class);
    }

    // The staff member who made the change, if any
    public function changedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'changed_by');
    }
}
