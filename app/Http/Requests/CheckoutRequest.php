<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class CheckoutRequest extends FormRequest
{
    // Any signed-in customer may check out their own cart
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'address_id'      => ['required', 'integer'],
            // Only Cash on Delivery for now. KHQR, ABA and ACLEDA are added in a later step.
            'payment_method'  => ['required', Rule::in(['cod'])],
            'customer_note'   => ['nullable', 'string', 'max:500'],
            // A unique value made by the checkout page, so a repeated request creates no second order
            'idempotency_key' => ['required', 'string', 'min:16', 'max:64', 'regex:/^[A-Za-z0-9_\-]+$/'],
        ];
    }

    public function messages(): array
    {
        return [
            'payment_method.in' => 'Only Cash on Delivery is available right now.',
        ];
    }
}
