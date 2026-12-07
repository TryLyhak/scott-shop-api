<?php

namespace App\Http\Requests\Admin;

use Illuminate\Foundation\Http\FormRequest;

// A manual change to a customer's points: +50 adds, -50 removes. A reason is required.
class AdjustLoyaltyRequest extends FormRequest
{
    // The permission:loyalty.adjust middleware on the route does the checking
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'points' => ['required', 'integer', 'not_in:0', 'between:-1000000,1000000'],
            'note' => ['required', 'string', 'min:3', 'max:255'],
        ];
    }

    public function messages(): array
    {
        return [
            'points.not_in' => 'Enter a number of points to add (+) or remove (-).',
            'note.required' => 'Please write the reason for this change.',
        ];
    }
}
