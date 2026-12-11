<?php

namespace App\Http\Requests\Auth;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rules\Password;

// PATCH /auth/password: a signed-in user changes their own password
class ChangePasswordRequest extends FormRequest
{
    // The route already needs a valid token
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            // Proves it is really the account owner (not someone at an unlocked computer)
            'current_password' => ['required', 'string', 'current_password:sanctum'],
            // The same rule as register, and it must be a NEW password
            'password' => ['required', 'confirmed', 'different:current_password', Password::defaults()],
        ];
    }

    public function messages(): array
    {
        return [
            'current_password.current_password' => __('shop.password.current_wrong'),
            'password.different' => __('shop.password.same_as_current'),
        ];
    }
}
