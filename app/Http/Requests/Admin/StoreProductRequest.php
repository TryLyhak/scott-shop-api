<?php

namespace App\Http\Requests\Admin;

use Illuminate\Foundation\Http\FormRequest;

class StoreProductRequest extends FormRequest
{
    // The permission check already happens in the route middleware
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'category_id'         => ['required', 'integer', 'exists:categories,id'],
            'name'                => ['required', 'string', 'max:255'],
            'name_km'             => ['nullable', 'string', 'max:255'],
            // Optional: if empty, the controller builds it from the name
            'slug'                => ['nullable', 'string', 'max:255', 'alpha_dash', 'unique:products,slug'],
            'description'         => ['nullable', 'string'],
            'description_km'      => ['nullable', 'string'],
            'brand'               => ['nullable', 'string', 'max:255'],
            'price'               => ['required', 'numeric', 'min:0', 'max:99999999.99'],
            // A sale price must be lower than the normal price
            'sale_price'          => ['nullable', 'numeric', 'min:0', 'lt:price'],
            'sku'                 => ['nullable', 'string', 'max:255', 'unique:products,sku'],
            'stock_quantity'      => ['nullable', 'integer', 'min:0'],
            'low_stock_threshold' => ['nullable', 'integer', 'min:0'],
            'is_featured'         => ['nullable', 'boolean'],
            'status'              => ['nullable', 'in:draft,active,archived'],
        ];
    }
}
