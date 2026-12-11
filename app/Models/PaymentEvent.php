<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

// One conversation with the payment provider (see the payment_events migration)
class PaymentEvent extends Model
{
    protected $fillable = ['payment_id', 'type', 'result', 'http_status', 'data'];

    protected function casts(): array
    {
        return [
            'data' => 'array',
        ];
    }

    public function payment(): BelongsTo
    {
        return $this->belongsTo(Payment::class);
    }
}
