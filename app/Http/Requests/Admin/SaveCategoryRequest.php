<?php

namespace App\Http\Requests\Admin;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

class SaveCategoryRequest extends FormRequest
{
    // The permission check already happens in the route middleware
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        // The category being edited (null when creating a new one)
        $category = $this->route('category');

        return [
            // When editing, only the fields that are sent are checked
            'name'        => [$category ? 'sometimes' : 'required', 'required', 'string', 'max:255'],
            'name_km'     => ['sometimes', 'nullable', 'string', 'max:255'],
            // Empty on creation means "build it from the name". A sent slug on editing cannot be empty.
            'slug'        => $category
                ? ['sometimes', 'required', 'string', 'max:255', 'alpha_dash', Rule::unique('categories', 'slug')->ignore($category)]
                : ['nullable', 'string', 'max:255', 'alpha_dash', Rule::unique('categories', 'slug')],
            'description' => ['sometimes', 'nullable', 'string', 'max:2000'],
            // The parent must be an existing top-level category (two levels only)
            'parent_id'   => ['sometimes', 'nullable', 'integer', Rule::exists('categories', 'id')->whereNull('parent_id')],
            'sort_order'  => ['sometimes', 'integer', 'min:0', 'max:100000'],
            'is_active'   => ['sometimes', 'boolean'],
        ];
    }

    public function messages(): array
    {
        return [
            'parent_id.exists' => 'The parent must be an existing top-level category.',
        ];
    }

    // Extra checks that need to look at the category being edited
    public function withValidator(Validator $validator): void
    {
        $validator->after(function (Validator $validator) {
            $category = $this->route('category');
            $parentId = $this->input('parent_id');

            if (! $category || $parentId === null) {
                return;
            }

            if ((int) $parentId === $category->id) {
                $validator->errors()->add('parent_id', 'A category cannot be its own parent.');
            } elseif ($category->children()->exists()) {
                $validator->errors()->add('parent_id', 'This category has sub-categories, so it cannot become a sub-category itself.');
            }
        });
    }
}
