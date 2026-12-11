<?php

namespace App\Http\Requests\Auth;

use Illuminate\Foundation\Http\FormRequest;

// POST /auth/forgot-password: only an email address
class ForgotPasswordRequest extends FormRequest
{
    // Anyone may ask (the answer never says whether the account exists)
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'email' => ['required', 'string', 'email', 'max:255'],
        ];
    }
}
