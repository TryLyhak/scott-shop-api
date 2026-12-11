<?php

namespace App\Http\Requests\Auth;

use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class UpdateProfileRequest extends FormRequest
{
    /**
     * Determine if the user is authorized to make this request.
     */
    public function authorize(): bool
    {
        return true;
    }

    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        $userId = $this->user()->getAuthIdentifier();

        return [
            'name' => ['required', 'string', 'max:255'],
            'email' => [
                'required',
                'string',
                'email',
                'max:255',
                Rule::unique('users', 'email')->ignore($userId),
            ],
            'phone' => ['nullable', 'string', 'regex:/^\+?[0-9 \-]{8,20}$/'],
            // Interface language. Optional: leaving it out keeps the saved one.
            'language' => ['sometimes', 'in:en,km'],
        ];
    }

    public function messages(): array
    {
        return [
            'phone.regex' => __('validation.custom.phone.regex'), // English or Khmer, from lang/*/validation.php
        ];
    }
}
