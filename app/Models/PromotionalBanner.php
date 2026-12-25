<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

// A banner of the home page carousel (see BannerService for the rules)
class PromotionalBanner extends Model
{
    // The most banners that may be switched on at the same time (ended ones do not count)
    public const MAX_ACTIVE = 5;

    protected $fillable = [
        'title', 'title_km', 'subtitle', 'subtitle_km', 'button_text', 'button_text_km',
        'link_url', 'image_path', 'sort_order', 'is_active', 'starts_at', 'ends_at', 'created_by',
    ];

    protected function casts(): array
    {
        return [
            'is_active' => 'boolean',
            'sort_order' => 'integer',
            'starts_at' => 'datetime',
            'ends_at' => 'datetime',
        ];
    }

    /** How the audit log names this banner: its title, or "#5" when it has no title */
    public function displayName(): string
    {
        return $this->title ?? "#{$this->id}";
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    // What the shop shows now: switched on, started (or no start) and not ended (or no end)
    public function scopeShowingNow(Builder $query): Builder
    {
        $now = now();

        return $query->where('is_active', true)
            ->where(fn (Builder $start) => $start->whereNull('starts_at')->orWhere('starts_at', '<=', $now))
            ->where(fn (Builder $end) => $end->whereNull('ends_at')->orWhere('ends_at', '>', $now))
            ->orderBy('sort_order')
            ->orderBy('id');
    }

    // Counted in the limit of 5: switched on and not ended yet (scheduled ones count too)
    public function scopeCountsAsActive(Builder $query): Builder
    {
        return $query->where('is_active', true)
            ->where(fn (Builder $end) => $end->whereNull('ends_at')->orWhere('ends_at', '>', now()));
    }

    // off, scheduled, live or ended: for the admin list
    public function state(): string
    {
        return match (true) {
            ! $this->is_active => 'off',
            $this->ends_at !== null && $this->ends_at->lte(now()) => 'ended',
            $this->starts_at !== null && $this->starts_at->gt(now()) => 'scheduled',
            default => 'live',
        };
    }
}
