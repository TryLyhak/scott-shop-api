<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class AuditLog extends Model
{
    // The database fills created_at by itself, and there is no updated_at column
    public $timestamps = false;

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
            'metadata'   => 'array',
            'created_at' => 'datetime',
        ];
    }

    // An audit entry is append-only: it can never be changed or deleted through the application
    protected static function booted(): void
    {
        static::updating(fn() => false);
        static::deleting(fn() => false);
    }

    // The staff member who did it
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
