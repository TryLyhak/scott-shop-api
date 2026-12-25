<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class AuditLog extends Model
{
    // Laravel fills created_at (in UTC). There is no updated_at column.
    public const UPDATED_AT = null;

    // The areas the audit page can filter by, and the action prefixes of each one
    public const AREAS = [
        // Attributes (Size, Color...) and their values belong to the product setup
        'product' => ['product.', 'product_variant.', 'product_image.', 'attribute.', 'attribute_value.'],
        'category' => ['category.'],
        'order' => ['order.'],
        'payment' => ['payment.'],
        'coupon' => ['coupon.'],
        'flash_sale' => ['flash_sale.'],
        'loyalty' => ['loyalty.'],
        'customer' => ['customer.'],
        'staff' => ['staff.'],
        'review' => ['review.'],
        'chat' => ['chat.'],
        'delivery_zone' => ['delivery_zone.'],
        'stock' => ['stock.'],
        'report' => ['report.'],
        'banner' => ['banner.'],
        'system' => ['system.'],
    ];

    protected $fillable = [
        'user_id',
        'action',
        'subject_type',
        'subject_id',
        'description',
        'metadata',
        'ip_address',
    ];

    protected function casts(): array
    {
        return [
            'metadata' => 'array',
            'created_at' => 'datetime',
        ];
    }

    // An audit entry is append-only: it can never be changed or deleted through the application
    protected static function booted(): void
    {
        static::updating(fn () => false);
        static::deleting(fn () => false);
    }

    // The staff member who did it
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
