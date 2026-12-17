<?php

namespace App\Http\Requests\Admin;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

// Checks the fields of one variant. The rules that compare it with the product's
// other variants (same attributes, no duplicate combination) live in ProductVariantService.
class SaveProductVariantRequest extends FormRequest
{
    // The permission check already happens in the route middleware
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        // The variant being edited (null when creating a new one)
        $variant = $this->route('variant');
        $creating = $variant === null;

        return [
            'sku' => [
                $creating ? 'required' : 'sometimes',
                'required',
                'string',
                'max:255',
                Rule::unique('product_variants', 'sku')->ignore($variant),
            ],
            // Empty price = the variant uses the product price
            'price' => ['sometimes', 'nullable', 'numeric', 'min:0', 'max:99999999.99'],
            'sale_price' => ['sometimes', 'nullable', 'numeric', 'min:0', 'max:99999999.99'],
            // Stock is set once, when the option is created. After that it changes only
            // through "Adjust stock" (with a reason), so every change is in the stock history.
            'stock_quantity' => $creating
                ? ['sometimes', 'required', 'integer', 'min:0', 'max:1000000']
                : ['prohibited'],
            'is_active' => ['sometimes', 'required', 'boolean'],
            // The combination, e.g. [id of "M", id of "Red"]
            'attribute_value_ids' => [$creating ? 'required' : 'sometimes', 'required', 'array', 'min:1', 'max:5'],
            'attribute_value_ids.*' => ['integer', 'distinct', 'exists:attribute_values,id'],
        ];
    }

    public function messages(): array
    {
        return [
            'attribute_value_ids.*.exists' => 'One of the chosen attribute values does not exist.',
            'attribute_value_ids.*.distinct' => 'The same attribute value was chosen twice.',
            'stock_quantity.prohibited' => __('shop.stock.read_only'),
        ];
    }
}
