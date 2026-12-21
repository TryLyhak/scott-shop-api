<?php

namespace App\Http\Resources;

use App\Models\PromotionalBanner;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * A banner as the shop's carousel needs it (no dates, no staff details).
 *
 * @mixin PromotionalBanner
 */
class BannerResource extends JsonResource
{
    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'title' => $this->title,
            'title_km' => $this->title_km,
            'subtitle' => $this->subtitle,
            'subtitle_km' => $this->subtitle_km,
            'button_text' => $this->button_text,
            'button_text_km' => $this->button_text_km,
            'link_url' => $this->link_url,
            'image_url' => asset('storage/'.$this->image_path),
        ];
    }
}
