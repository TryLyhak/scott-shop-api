<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

class Product extends Model
{
    // Columns we are allowed to fill with create() / update()
    protected $fillable = [
        'category_id',
        'name',
        'name_km',
        'slug',
        'description',
        'description_km',
        'brand',
        'price',
        'sale_price',
        'sku',
        'stock_quantity',
        'low_stock_threshold',
        'has_variants',
        'is_featured',
        'status',
    ];

    protected function casts(): array
    {
        return [
            'price' => 'decimal:2',  // always 2 decimals, e.g. "19.90"
            'sale_price' => 'decimal:2',
            'has_variants' => 'boolean',
            'is_featured' => 'boolean',
        ];
    }

    // The category this product belongs to
    // The name in the language of this request: name_km for Khmer when it is filled in, otherwise the English name
    public function displayName(): string
    {
        return app()->getLocale() === 'km' && filled($this->name_km) ? $this->name_km : $this->name;
    }

    public function category(): BelongsTo
    {
        return $this->belongsTo(Category::class);
    }

    // Shortcut: Product::active()->get() returns only products visible in the shop
    public function scopeActive(Builder $query): Builder
    {
        return $query->where('status', 'active');
    }

    // The price the customer pays right now: the sale price if there is a valid one
    protected function currentPrice(): Attribute
    {
        return Attribute::get(function () {
            $onSale = $this->sale_price !== null && (float) $this->sale_price < (float) $this->price;

            return (float) ($onSale ? $this->sale_price : $this->price);
        });
    }

    // All images of this product, in gallery order
    public function images(): HasMany
    {
        return $this->hasMany(ProductImage::class)->orderBy('sort_order');
    }

    // This product's line in the flash sale that is running right now (null when there is none).
    // A product can only be in one live sale at a time, so there is at most one.
    // Eager-load it with ->with('liveFlashSaleItem.flashSale') to avoid one query per product.
    public function liveFlashSaleItem(): HasOne
    {
        return $this->hasOne(FlashSaleProduct::class)
            ->whereHas('flashSale', fn (Builder $sale) => $sale->live());
    }

    // The buyable versions of this product (only used when has_variants is true)
    public function variants(): HasMany
    {
        return $this->hasMany(ProductVariant::class)->orderBy('id');
    }
}
