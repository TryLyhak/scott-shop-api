<?php

namespace App\Http\Requests\Admin;

use Illuminate\Foundation\Http\FormRequest;

// POST /admin/banners/{banner}/image: a new picture for a banner (the old file is deleted)
class BannerImageRequest extends FormRequest
{
    public const MIN_WIDTH = 1200;

    // One wide picture: jpg, png or webp, at most 4 MB, at least 1200 px wide
    // (and not gigantic, so a huge picture cannot slow the server down)
    public const IMAGE_RULES = [
        'required', 'file', 'image', 'mimes:jpg,jpeg,png,webp', 'max:4096',
        'dimensions:min_width='.self::MIN_WIDTH.',max_width=6000,max_height=6000',
    ];

    public function authorize(): bool
    {
        return true; // promotions.manage is checked by the route
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return ['image' => self::IMAGE_RULES];
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return ['image.dimensions' => __('shop.banner.image_too_small', ['width' => self::MIN_WIDTH])];
    }
}
