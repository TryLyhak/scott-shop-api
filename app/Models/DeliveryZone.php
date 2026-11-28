<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class DeliveryZone extends Model
{
    protected $fillable = [
        'name',
        'name_km',
        'fee',
        'free_delivery_min',
        'is_active',
        'sort_order',
    ];

    protected function casts(): array
    {
        return [
            'fee'               => 'decimal:2',
            'free_delivery_min' => 'decimal:2',
            'is_active'         => 'boolean',
        ];
    }

    // The provinces that belong to this zone
    public function provinces(): HasMany
    {
        return $this->hasMany(DeliveryZoneProvince::class);
    }
}
