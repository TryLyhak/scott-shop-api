<?php

namespace App\Http\Requests\Admin;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class UpdateStaffRequest extends FormRequest
{
    // The permission check already happens in the route middleware
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        // The staff member being edited, so their own email does not count as "already taken"
        $staffId = $this->route('staff');

        return [
            // Only the fields that are sent are checked and changed
            'name'      => ['sometimes', 'required', 'string', 'max:255'],
            'email'     => ['sometimes', 'required', 'email', 'max:255', Rule::unique('users', 'email')->ignore($staffId)],
            'phone'     => ['sometimes', 'nullable', 'string', 'max:20'],
            'roles'     => ['sometimes', 'required', 'array', 'min:1'],
            'roles.*'   => [
                'distinct',
                Rule::exists('roles', 'name')->where(fn($query) => $query->where('name', '!=', 'customer')),
            ],
            'is_active' => ['sometimes', 'required', 'boolean'],
        ];
    }
}
