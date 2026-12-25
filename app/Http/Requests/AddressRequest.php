<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class AddressRequest extends FormRequest
{
    // Any signed-in customer may manage their own addresses
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        // When creating, the main fields are required. When editing (PATCH), only the ones sent are checked.
        $required = $this->isMethod('post') ? 'required' : 'sometimes';

        return [
            'label' => [$required, 'string', 'max:50'],
            'recipient_name' => [$required, 'string', 'max:255'],
            // Digits, spaces, dashes and an optional leading +, e.g. "+855 12 345 678"
            'phone' => [$required, 'string', 'regex:/^\+?[0-9 \-]{8,20}$/'],
            'province' => [$required, Rule::in(config('shop.provinces'))],
            'district' => ['sometimes', 'nullable', 'string', 'max:255'],
            'address_line' => [$required, 'string', 'max:255'], // the database column holds 255
            'is_default' => ['sometimes', 'boolean'],
        ];
    }

    public function messages(): array
    {
        return [
            'phone.regex' => __('validation.custom.phone.regex'), // English or Khmer, from lang/*/validation.php
        ];
    }
}
