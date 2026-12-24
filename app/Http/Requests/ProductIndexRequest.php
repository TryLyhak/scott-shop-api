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

    // The old single ?brand=Nova becomes a list of one, so both forms follow the same rules.
    // ?in_stock=true / false are read like 1 / 0.
    protected function prepareForValidation(): void
    {
        if (is_string($this->input('brand'))) {
            $this->merge(['brand' => [$this->input('brand')]]);
        }

        $inStock = $this->input('in_stock');
        if (is_string($inStock) && in_array(strtolower($inStock), ['true', 'false'], true)) {
            $this->merge(['in_stock' => strtolower($inStock) === 'true' ? '1' : '0']);
        }
    }

    public function rules(): array
    {
        return [
            'search' => ['nullable', 'string', 'max:100'],
            'category' => ['nullable', 'string', 'max:255'],  // category slug
            // One or more brands: ?brand[]=Nova&brand[]=Lite (the old ?brand=Nova still works)
            'brand' => ['nullable', 'array', 'max:20'],
            'brand.*' => ['required', 'string', 'max:255', 'distinct:ignore_case'],
            // ?in_stock=1 shows only products that can be bought now
            'in_stock' => ['nullable', 'boolean'],
            'min_price' => ['nullable', 'numeric', 'min:0'],
            'max_price' => ['nullable', 'numeric', 'min:0'],
            'sort' => ['nullable', 'in:newest,price_asc,price_desc'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:50'],
        ];
    }
}
