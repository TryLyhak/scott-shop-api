<?php

namespace App\Http\Requests\Admin;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Password;

class StoreStaffRequest extends FormRequest
{
    // The permission check already happens in the route middleware
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'name'     => ['required', 'string', 'max:255'],
            'email'    => ['required', 'email', 'max:255', 'unique:users,email'],
            'phone'    => ['nullable', 'string', 'max:20'],
            // Stronger than a customer's: at least 10 characters, with letters and numbers
            'password' => ['required', 'string', Password::min(10)->letters()->numbers()],
            'roles'    => ['required', 'array', 'min:1'],
            // Only the staff roles. The customer role can never be given here.
            'roles.*'  => [
                'distinct',
                Rule::exists('roles', 'name')->where(fn($query) => $query->where('name', '!=', 'customer')),
            ],
        ];
    }
}
