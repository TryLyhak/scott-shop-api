<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ProductImage extends Model
{
    protected $fillable = ['product_id', 'path', 'alt_text', 'is_main', 'sort_order'];

    protected function casts(): array
    {
        return [
            'is_main' => 'boolean',
        ];
    }

    // The product this image belongs to
    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class);
    }
}
