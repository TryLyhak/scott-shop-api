<?php

namespace App\Http\Requests\Admin;

use Illuminate\Foundation\Http\FormRequest;

class StoreProductImagesRequest extends FormRequest
{
    // The permission check already happens in the route middleware
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            // Between 1 and 10 files per upload
            'images'     => ['required', 'array', 'min:1', 'max:10'],
            // Each file must really be a JPG, PNG or WebP picture, up to 4 MB (4096 KB)
            'images.*'   => ['required', 'file', 'image', 'mimes:jpg,jpeg,png,webp', 'max:4096'],
            // Optional text for accessibility, applied to every uploaded image
            'alt_text'   => ['nullable', 'string', 'max:255'],
        ];
    }
}
