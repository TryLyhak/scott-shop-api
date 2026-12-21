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

    // A short name for staff, e.g. "M / Black" (the values in attribute order)
    public function label(): string
    {
        return $this->values->pluck('value')->implode(' / ');
    }

    // The same label with the Khmer values, e.g. "ក្រហម / M" (a value without Khmer stays English)
    public function khmerLabel(): string
    {
        return $this->values->map(fn (AttributeValue $value) => $value->value_km ?: $value->value)->implode(' / ');
    }

    // THE VARIANT PRICE RULE
    // - No own price: the variant follows the product, its price AND its sale price.
    // - Own price: the variant uses its own price and its own (optional) sale price.

    // The normal price of this variant: its own price, or the product price when it has none
    protected function effectivePrice(): Attribute
    {
        return Attribute::get(fn () => (float) ($this->price ?? $this->product->price));
    }

    // The sale price that applies to this variant right now (null when it is not on sale)
    protected function activeSalePrice(): Attribute
    {
        return Attribute::get(function () {
            $salePrice = $this->price === null ? $this->product->sale_price : $this->sale_price;

            return $salePrice !== null && (float) $salePrice < $this->effective_price ? (float) $salePrice : null;
        });
    }

    // True when the variant is cheaper than its normal price
    protected function onSale(): Attribute
    {
        return Attribute::get(fn () => $this->active_sale_price !== null);
    }

    // The price the customer pays right now for this variant (without a flash sale)
    protected function currentPrice(): Attribute
    {
        return Attribute::get(fn () => $this->active_sale_price ?? $this->effective_price);
    }
}
