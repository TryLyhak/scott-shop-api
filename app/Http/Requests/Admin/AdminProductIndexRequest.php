<?php

namespace App\Http\Requests\Admin;

use Illuminate\Foundation\Http\FormRequest;

class AdminProductIndexRequest extends FormRequest
{
    // The permission check already happens in the route middleware
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'search'      => ['nullable', 'string', 'max:100'],
            'status'      => ['nullable', 'in:draft,active,archived'],
            'category_id' => ['nullable', 'integer', 'exists:categories,id'],
            'low_stock'   => ['nullable', 'boolean'],  // 1 = only products at or below their threshold
            'sort'        => ['nullable', 'in:newest,oldest,name,stock_asc'],
            'per_page'    => ['nullable', 'integer', 'min:1', 'max:100'],
        ];
    }
}
