<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class UpdateCartItemRequest extends FormRequest
{
    // Any signed-in customer may change their own cart
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            // The new quantity (it replaces the old one). To remove an item, use DELETE.
            'quantity' => ['required', 'integer', 'min:1', 'max:20'],
        ];
    }
}
