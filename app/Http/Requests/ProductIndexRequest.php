<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class ProductIndexRequest extends FormRequest
{
    // The product list is public
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'search'    => ['nullable', 'string', 'max:100'],
            'category'  => ['nullable', 'string', 'max:255'],  // category slug
            'brand'     => ['nullable', 'string', 'max:255'],
            'min_price' => ['nullable', 'numeric', 'min:0'],
            'max_price' => ['nullable', 'numeric', 'min:0'],
            'sort'      => ['nullable', 'in:newest,price_asc,price_desc'],
            'per_page'  => ['nullable', 'integer', 'min:1', 'max:50'],
        ];
    }
}
