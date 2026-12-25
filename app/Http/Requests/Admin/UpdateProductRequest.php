<?php

namespace App\Http\Requests\Admin;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

class UpdateProductRequest extends FormRequest
{
    // The permission check already happens in the route middleware
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        // The product being edited, so its own slug/SKU don't count as "already taken"
        $product = $this->route('product');

        return [
            // "sometimes" = only checked when the field is actually sent (partial update)
            'category_id' => ['sometimes', 'required', 'integer', 'exists:categories,id'],
            'name' => ['sometimes', 'required', 'string', 'max:255'],
            'name_km' => ['sometimes', 'nullable', 'string', 'max:255'],
            'slug' => [
                'sometimes',
                'required',
                'string',
                'max:255',
                'alpha_dash',
                Rule::unique('products', 'slug')->ignore($product),
            ],
            'description' => ['sometimes', 'nullable', 'string'],
            'description_km' => ['sometimes', 'nullable', 'string'],
            'brand' => ['sometimes', 'nullable', 'string', 'max:255'],
            'price' => ['sometimes', 'required', 'numeric', 'min:0', 'max:99999999.99'],
            'sale_price' => ['sometimes', 'nullable', 'numeric', 'min:0'],
            'sku' => [
                'sometimes',
                'nullable',
                'string',
                'max:255',
                Rule::unique('products', 'sku')->ignore($product),
            ],
            // Stock is set when the product is created. After that it changes only through
            // "Adjust stock" (with a reason), so every change is in the stock history.
            'stock_quantity' => ['prohibited'],
            'low_stock_threshold' => ['sometimes', 'required', 'integer', 'min:0', 'max:1000000'],
            'is_featured' => ['sometimes', 'required', 'boolean'],
            // true = price and stock live on the variants
            'has_variants' => ['sometimes', 'required', 'boolean'],
            'status' => ['sometimes', 'required', 'in:draft,active,archived'],
        ];
    }

    public function messages(): array
    {
        return [
            'stock_quantity.prohibited' => __('shop.stock.read_only'),
        ];
    }

    // Extra check: the final sale price must be lower than the final normal price
    public function withValidator(Validator $validator): void
    {
        $validator->after(function (Validator $validator) {
            $product = $this->route('product');

            // Use the value from the request if sent, otherwise the saved value
            $price = $this->has('price') ? $this->input('price') : $product->price;
            $salePrice = $this->has('sale_price') ? $this->input('sale_price') : $product->sale_price;

            if ($salePrice !== null && $price !== null && (float) $salePrice >= (float) $price) {
                $validator->errors()->add('sale_price', 'The sale price must be lower than the price.');
            }

            // A product cannot go back to a simple product while it still has variants
            if ($this->has('has_variants') && ! $this->boolean('has_variants') && $product->variants()->exists()) {
                $validator->errors()->add('has_variants', 'Delete the variants of this product first.');
            }
        });
    }
}
