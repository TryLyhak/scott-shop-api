<?php

namespace App\Http\Requests\Admin;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class SaveAttributeValueRequest extends FormRequest
{
    // The permission check already happens in the route middleware
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        $attribute = $this->route('attribute');
        // The value being edited (null when creating a new one)
        $value = $this->route('value');

        return [
            // The same value cannot exist twice within one attribute
            'value' => [
                $value ? 'sometimes' : 'required',
                'required',
                'string',
                'max:100',
                Rule::unique('attribute_values', 'value')
                    ->where('attribute_id', $attribute->id)
                    ->ignore($value),
            ],
            'value_km' => ['sometimes', 'nullable', 'string', 'max:100'],
        ];
    }
}
