<?php

namespace App\Http\Requests\Admin;

use App\Http\Requests\StorableDate;
use App\Models\PromotionalBanner;
use App\Services\BannerService;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Validator;

/**
 * POST /admin/banners (a new banner: the fields AND the picture, sent as a form with a file)
 * PATCH /admin/banners/{banner} (any fields; the picture is changed with POST .../image)
 */
class SaveBannerRequest extends FormRequest
{
    /**
     * A shop page only: it starts with ONE "/" ("//evil.com" and "/\evil.com" would open
     * another site), then plain visible characters (no spaces, no hidden characters).
     */
    public const LINK_PATTERN = '/^\/(?![\/\\\\])[\x21-\x7E]*\z/';

    // The permission check already happens in the route middleware (promotions.manage)
    public function authorize(): bool
    {
        return true;
    }

    private function creating(): bool
    {
        return $this->isMethod('post');
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            // Optional: a banner can be only a picture
            'title' => ['nullable', 'string', 'max:120'],
            'title_km' => ['nullable', 'string', 'max:120'],
            'subtitle' => ['nullable', 'string', 'max:255'],
            'subtitle_km' => ['nullable', 'string', 'max:255'],
            'button_text' => ['nullable', 'string', 'max:40'],
            'button_text_km' => ['nullable', 'string', 'max:40'],
            'link_url' => ['nullable', 'string', 'max:255', 'regex:'.self::LINK_PATTERN],
            'is_active' => ['sometimes', 'boolean'],
            // Phnom Penh time as typed in the form, e.g. 2026-12-20T09:00 (saved in UTC)
            'starts_at' => ['nullable', 'date_format:Y-m-d\TH:i', new StorableDate],
            'ends_at' => ['nullable', 'date_format:Y-m-d\TH:i', new StorableDate],
            // Only when creating: one wide picture
            'image' => $this->creating() ? BannerImageRequest::IMAGE_RULES : ['prohibited'],
        ];
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return [
            'link_url.regex' => __('shop.banner.link_invalid'),
            'image.dimensions' => __('shop.banner.image_too_small', ['width' => BannerImageRequest::MIN_WIDTH]),
            'image.prohibited' => __('shop.banner.image_separately'),
        ];
    }

    // Rules that look at two fields together (also with the values already saved)
    public function after(): array
    {
        return [
            function (Validator $validator) {
                if ($validator->errors()->isNotEmpty()) {
                    return;
                }
                /** @var PromotionalBanner|null $banner */
                $banner = $this->route('banner');
                $value = fn (string $field) => $this->exists($field) ? $this->input($field) : $banner?->{$field};

                // A button needs a page to open
                $buttonText = $this->exists('button_text') ? $this->input('button_text') : $banner?->button_text;
                if ($buttonText && ! $value('link_url')) {
                    $validator->errors()->add('link_url', __('shop.banner.button_needs_link'));
                }

                // The end must be after the start (both in UTC, the saved ones included)
                $startsAt = $this->exists('starts_at') ? BannerService::toUtc($this->input('starts_at')) : $banner?->starts_at;
                $endsAt = $this->exists('ends_at') ? BannerService::toUtc($this->input('ends_at')) : $banner?->ends_at;
                if ($startsAt && $endsAt && $endsAt->lte($startsAt)) {
                    $validator->errors()->add('ends_at', __('shop.banner.ends_before_start'));
                }
            },
        ];
    }
}
