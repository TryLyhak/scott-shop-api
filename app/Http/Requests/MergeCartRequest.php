<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class MergeCartRequest extends FormRequest
{
    // Any signed-in customer may merge into their own cart
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            // The visitor's browser cart, at most 50 lines
            'items'              => ['required', 'array', 'min:1', 'max:50'],
            'items.*.product_id' => ['required', 'integer', 'min:1'],
            'items.*.variant_id' => ['nullable', 'integer', 'min:1'],
            // The browser may hold any number: the service caps it at the stock and at 20
            'items.*.quantity'   => ['required', 'integer', 'min:1', 'max:1000'],
        ];
    }
}
