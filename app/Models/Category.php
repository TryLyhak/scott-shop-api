<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Category extends Model
{
    // Columns we are allowed to fill with create() / update()
    protected $fillable = [
        'parent_id',
        'name',
        'name_km',
        'slug',
        'description',
        'image',
        'sort_order',
        'is_active',
    ];

    protected function casts(): array
    {
        return [
            'is_active' => 'boolean',
        ];
    }

    // Categories the shop shows: switched on, and (for a sub-category) the parent is switched on too
    public function scopeVisible(Builder $query): Builder
    {
        return $query->where('categories.is_active', true)
            ->where(fn (Builder $visible) => $visible
                ->whereNull('categories.parent_id')
                ->orWhereHas('parent', fn (Builder $parent) => $parent->where('is_active', true)));
    }

    // The same rule for one category already loaded
    public function isVisible(): bool
    {
        return $this->is_active && ($this->parent_id === null || $this->parent?->is_active === true);
    }

    // The category above this one (null for a top-level category)
    public function parent(): BelongsTo
    {
        return $this->belongsTo(Category::class, 'parent_id');
    }

    // The categories directly below this one, in display order
    public function children(): HasMany
    {
        return $this->hasMany(Category::class, 'parent_id')->orderBy('sort_order');
    }

    // The products in this category
    public function products(): HasMany
    {
        return $this->hasMany(Product::class);
    }
}
