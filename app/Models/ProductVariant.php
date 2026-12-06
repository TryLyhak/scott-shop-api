<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;

// One buyable version of a product, e.g. "T-shirt, Size M, Red"
class ProductVariant extends Model
{
    // Columns we are allowed to fill with create() / update()
    protected $fillable = [
        'product_id',
        'sku',
        'price',
        'sale_price',
        'stock_quantity',
        'is_active',
    ];

    protected function casts(): array
    {
        return [
            'price' => 'decimal:2',
            'sale_price' => 'decimal:2',
            'stock_quantity' => 'integer',
            'is_active' => 'boolean',
        ];
    }

    // The product this variant belongs to
    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class);
    }

    // The attribute values that make up this variant (one per attribute)
    public function values(): BelongsToMany
    {
        return $this->belongsToMany(AttributeValue::class, 'product_variant_values', 'variant_id', 'attribute_value_id')
            ->orderBy('attribute_values.attribute_id');
    }

    // The normal price of this variant: its own price, or the product price when it has none
    protected function effectivePrice(): Attribute
    {
        return Attribute::get(fn () => (float) ($this->price ?? $this->product->price));
    }

    // True when the variant has a sale price below its normal price
    protected function onSale(): Attribute
    {
        return Attribute::get(fn () => $this->sale_price !== null && (float) $this->sale_price < $this->effective_price);
    }

    // The price the customer pays right now for this variant
    protected function currentPrice(): Attribute
    {
        return Attribute::get(fn () => $this->on_sale ? (float) $this->sale_price : $this->effective_price);
    }
}
