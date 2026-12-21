<?php

namespace App\Http\Resources;

use App\Models\PromotionalBanner;
use Illuminate\Http\Request;

/**
 * A banner for the admin list: the shop fields plus order, switch, dates (UTC) and state.
 *
 * @mixin PromotionalBanner
 */
class AdminBannerResource extends BannerResource
{
    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        return parent::toArray($request) + [
            'sort_order' => $this->sort_order,
            'is_active' => $this->is_active,
            'starts_at' => $this->starts_at?->toIso8601String(),
            'ends_at' => $this->ends_at?->toIso8601String(),
            'state' => $this->state(), // off, scheduled, live or ended
            'created_at' => $this->created_at?->toIso8601String(),
            'updated_at' => $this->updated_at?->toIso8601String(),
        ];
    }
}
