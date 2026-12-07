<?php

namespace App\Models;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Str;

class Coupon extends Model
{
    protected $fillable = [
        'code',
        'description',
        'type',
        'value',
        'min_subtotal',
        'max_discount',
        'starts_at',
        'expires_at',
        'usage_limit',
        'per_customer_limit',
        'is_active',
    ];

    protected function casts(): array
    {
        return [
            'value'              => 'decimal:2',
            'min_subtotal'       => 'decimal:2',
            'max_discount'       => 'decimal:2',
            'starts_at'          => 'datetime',
            'expires_at'         => 'datetime',
            'usage_limit'        => 'integer',
            'per_customer_limit' => 'integer',
            'is_active'          => 'boolean',
        ];
    }

    // The code is always saved in uppercase without spaces around it
    protected function code(): Attribute
    {
        return Attribute::set(fn(string $value) => Str::upper(trim($value)));
    }

    public function usages(): HasMany
    {
        return $this->hasMany(CouponUsage::class);
    }
}
