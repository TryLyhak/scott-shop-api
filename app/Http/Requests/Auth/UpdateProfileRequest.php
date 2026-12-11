<?php

namespace App\Http\Requests\Auth;

use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Str;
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
            // A new email needs the current password: someone using a stolen token (an open
            // laptop) must not be able to move the account to their own email address.
            'current_password' => [
                Rule::requiredIf(fn () => $this->changesEmail()),
                'nullable',
                'string',
                'current_password:sanctum',
            ],
        ];
    }

    // "Dara@Mail.com " and "dara@mail.com" are the same address
    public function changesEmail(): bool
    {
        return Str::lower(trim((string) $this->input('email'))) !== Str::lower((string) $this->user()->email);
    }

    public function messages(): array
    {
        return [
            'current_password.required' => __('shop.auth.current_password_required'),
            'phone.regex' => __('validation.custom.phone.regex'), // English or Khmer, from lang/*/validation.php
        ];
    }
}
