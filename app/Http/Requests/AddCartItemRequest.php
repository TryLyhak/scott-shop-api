<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class AddCartItemRequest extends FormRequest
{
    // Any signed-in customer may add to their own cart
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'product_id' => ['required', 'integer', 'exists:products,id'],
            // Optional: adding without a quantity means 1
            'quantity'   => ['nullable', 'integer', 'min:1', 'max:20'],
        ];
    }
}
