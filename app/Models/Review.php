<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class Review extends Model
{
    // The allowed values, kept in one place
    public const STATUSES = ['pending', 'approved', 'hidden'];

    protected $fillable = [
        'product_id',
        'user_id',
        'rating',
        'title',
        'comment',
        'status',
    ];

    protected function casts(): array
    {
        return [
            'rating' => 'integer',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class);
    }

    // Review::approved()->get() returns only the reviews the public may see
    public function scopeApproved(Builder $query): Builder
    {
        return $query->where('status', 'approved');
    }

    // Review::pending()->get() returns the reviews that wait for a staff decision
    public function scopePending(Builder $query): Builder
    {
        return $query->where('status', 'pending');
    }
}

