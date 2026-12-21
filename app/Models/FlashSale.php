<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

// A flash sale campaign: a discount on some products between two dates
class FlashSale extends Model
{
    protected $fillable = [
        'name',
        'name_km',
        'description',
        'starts_at',
        'ends_at',
        'is_active',
    ];

    protected function casts(): array
    {
        return [
            'starts_at' => 'datetime',
            'ends_at' => 'datetime',
            'is_active' => 'boolean',
        ];
    }

    // The products of this campaign, with their discount
    public function items(): HasMany
    {
        return $this->hasMany(FlashSaleProduct::class)->orderBy('id');
    }

    // The order lines that were bought at this campaign's price
    public function orderItems(): HasMany
    {
        return $this->hasMany(OrderItem::class);
    }

    // FlashSale::live(): the campaigns running right now.
    // The server compares the times on every request, so no cron job is needed.
    public function scopeLive(Builder $query): Builder
    {
        $now = now();

        return $query->where('is_active', true)
            ->where('starts_at', '<=', $now)
            ->where('ends_at', '>', $now);
    }

    // One word for the admin screen: inactive, scheduled, live or ended
    protected function status(): Attribute
    {
        return Attribute::get(fn () => match (true) {
            ! $this->is_active => 'inactive',
            $this->starts_at->isFuture() => 'scheduled',
            $this->ends_at->isPast() => 'ended',
            default => 'live',
        });
    }
}
