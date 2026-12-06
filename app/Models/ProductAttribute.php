<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

// An option type such as Size, Color or Storage.
// Named ProductAttribute so it never clashes with Laravel's own Attribute class.
class ProductAttribute extends Model
{
    protected $table = 'attributes';

    // Columns we are allowed to fill with create() / update()
    protected $fillable = [
        'name',
        'name_km',
        'slug',
    ];

    // The values of this attribute, in the order they were added
    public function values(): HasMany
    {
        return $this->hasMany(AttributeValue::class, 'attribute_id')->orderBy('id');
    }
}
