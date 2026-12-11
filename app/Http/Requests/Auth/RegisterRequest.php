<?php

namespace App\Http\Requests\Auth;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rules\Password;

class RegisterRequest extends FormRequest
{
    // Anyone may try to register, so always allow
    public function authorize(): bool
    {
        return true;
    }

    // The rules every registration request must pass
    public function rules(): array
    {
        return [
            'name' => ['required', 'string', 'max:255'],
            'email' => ['required', 'email', 'max:255', 'unique:users,email'],
            'phone' => ['nullable', 'string', 'max:20'],
            'language' => ['nullable', 'in:en,km'],
            // "confirmed" expects a matching "password_confirmation" field
            'password' => ['required', 'confirmed', Password::defaults()], // at least 8, with a letter and a number (AppServiceProvider)
        ];
    }
}
