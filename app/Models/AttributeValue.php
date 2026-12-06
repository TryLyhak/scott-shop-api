<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;

// One value of an attribute, e.g. "M" for Size or "Red" for Color
class AttributeValue extends Model
{
    // Columns we are allowed to fill with create() / update()
    protected $fillable = [
        'attribute_id',
        'value',
        'value_km',
    ];

    // The attribute this value belongs to
    public function attribute(): BelongsTo
    {
        return $this->belongsTo(ProductAttribute::class, 'attribute_id');
    }

    // The variants that use this value
    public function variants(): BelongsToMany
    {
        return $this->belongsToMany(ProductVariant::class, 'product_variant_values', 'attribute_value_id', 'variant_id');
    }
}
