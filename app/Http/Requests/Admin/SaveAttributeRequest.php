<?php

namespace App\Http\Requests\Admin;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class SaveAttributeRequest extends FormRequest
{
    // The permission check already happens in the route middleware
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        // The attribute being edited (null when creating a new one)
        $attribute = $this->route('attribute');

        return [
            // When editing, only the fields that are sent are checked
            'name' => [$attribute ? 'sometimes' : 'required', 'required', 'string', 'max:100'],
            'name_km' => ['sometimes', 'nullable', 'string', 'max:100'],
            // Empty on creation means "build it from the name". A sent slug on editing cannot be empty.
            'slug' => $attribute
                ? ['sometimes', 'required', 'string', 'max:100', 'alpha_dash', Rule::unique('attributes', 'slug')->ignore($attribute)]
                : ['nullable', 'string', 'max:100', 'alpha_dash', Rule::unique('attributes', 'slug')],
        ];
    }
}
