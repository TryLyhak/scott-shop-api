<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One change of stock (the stock history). Rows are only added, never changed,
 * so there is no updated_at.
 */
class StockMovement extends Model
{
    public const UPDATED_AT = null;

    protected $fillable = [
        'product_id',
        'variant_id',
        'variant_label',
        'change',
        'quantity_before',
        'quantity_after',
        'reason',
        'note',
        'order_id',
        'user_id',
    ];

    protected function casts(): array
    {
        return [
            'change' => 'integer',
            'quantity_before' => 'integer',
            'quantity_after' => 'integer',
        ];
    }

    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class);
    }

    public function variant(): BelongsTo
    {
        return $this->belongsTo(ProductVariant::class, 'variant_id');
    }

    public function order(): BelongsTo
    {
        return $this->belongsTo(Order::class);
    }

    /** The staff member who made the change (null for changes made by an order) */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
