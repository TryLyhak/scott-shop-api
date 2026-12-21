<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

// One specification row of a product, e.g. "Battery" = "10 hours"
class ProductSpec extends Model
{
    // The most rows one product may have
    public const MAX_PER_PRODUCT = 30;

    protected $fillable = ['name', 'name_km', 'value', 'value_km', 'sort_order'];

    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class);
    }
}
