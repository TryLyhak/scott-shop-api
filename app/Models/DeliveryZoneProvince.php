<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class DeliveryZoneProvince extends Model
{
    // This table has no created_at / updated_at columns
    public $timestamps = false;

    protected $fillable = ['delivery_zone_id', 'province'];

    // The zone this province belongs to
    public function zone(): BelongsTo
    {
        return $this->belongsTo(DeliveryZone::class, 'delivery_zone_id');
    }
}
