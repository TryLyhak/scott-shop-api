<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

// One product in a signed-in customer's compare list (see ComparisonService)
class ProductComparison extends Model
{
    public const UPDATED_AT = null; // only the time it was added

    public const MAX_ITEMS = 4;

    protected $fillable = ['user_id', 'product_id'];

    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class);
    }
}
