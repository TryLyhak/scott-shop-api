<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class CartItem extends Model
{
    protected $fillable = ['cart_id', 'product_id', 'variant_id', 'quantity'];

    // The cart this item sits in
    public function cart(): BelongsTo
    {
        return $this->belongsTo(Cart::class);
    }

    // The product, so the cart can read its current price and stock
    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class);
    }

    // The chosen variant (null for products without variants)
    public function variant(): BelongsTo
    {
        return $this->belongsTo(ProductVariant::class, 'variant_id');
    }
}
