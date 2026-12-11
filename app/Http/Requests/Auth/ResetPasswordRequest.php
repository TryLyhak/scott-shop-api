<?php

namespace App\Http\Requests\Auth;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rules\Password;

// POST /auth/reset-password: the token and email from the link, plus the new password
class ResetPasswordRequest extends FormRequest
{
    // Anyone with a valid link may reset (the token is the proof)
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'token' => ['required', 'string', 'max:255'],
            'email' => ['required', 'string', 'email', 'max:255'],
            // The same rule as register: 8+ characters, a letter and a number
            'password' => ['required', 'confirmed', Password::defaults()],
        ];
    }
}
