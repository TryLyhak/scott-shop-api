<?php

namespace App\Http\Requests\Admin;

use Illuminate\Foundation\Http\FormRequest;

class UpdateDeliveryZoneRequest extends FormRequest
{
    // The permission check already happens in the route middleware
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'name_km'           => ['sometimes', 'nullable', 'string', 'max:255'],
            'fee'               => ['sometimes', 'required', 'numeric', 'min:0', 'max:9999'],
            // null means "delivery is never free in this zone"
            'free_delivery_min' => ['sometimes', 'nullable', 'numeric', 'min:0', 'max:99999999'],
            'is_active'         => ['sometimes', 'required', 'boolean'],
        ];
    }
}
